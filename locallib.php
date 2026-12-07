<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Internal library of functions for module tincanlaunch
 *
 * All the tincanlaunch specific functions, needed to implement the module
 * logic, should go here. Never include this file from your lib.php!
 *
 * @package    mod_tincanlaunch
 * @copyright  2013 Andrew Downes
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_tincanlaunch\local\lrs\client;
use mod_tincanlaunch\local\lrs\response;

defined('MOODLE_INTERNAL') || die();
require_once("$CFG->dirroot/mod/tincanlaunch/lib.php");

/**
 * Send a statement that the activity was launched.
 *
 * @param string $registrationid The Tin Can Registration UUID associated with the launch.
 * @param object $tincanlaunch The tincanlaunch instance record.
 * @param object $course The course record.
 * @return response The LRS response.
 */
function tincan_launched_statement($registrationid, $tincanlaunch = null, $course = null) {
    global $CFG;

    // Support legacy callers that rely on globals.
    if ($tincanlaunch === null) {
        global $tincanlaunch;
    }
    if ($course === null) {
        global $course;
    }

    $parentdefinition = [];
    if (isset($course->summary) && $course->summary !== "") {
        $parentdefinition["description"] = [
            "en-US" => $course->summary,
        ];
    }

    if (isset($course->fullname) && $course->fullname !== "") {
        $parentdefinition["name"] = [
            "en-US" => $course->fullname,
        ];
    }

    $parent = [
        "id" => $CFG->wwwroot . '/course/view.php?id=' . $course->id,
        "objectType" => "Activity",
    ];
    // An empty definition is left out: the xAPI needs it to be an object, and [] would be sent as an array.
    if (!empty($parentdefinition)) {
        $parent["definition"] = $parentdefinition;
    }

    $statement = [
        'id' => \core\uuid::generate(),
        'actor' => tincanlaunch_getactor($tincanlaunch->id),
        'verb' => [
            'id' => 'http://adlnet.gov/expapi/verbs/launched',
            'display' => [
                'en-US' => 'launched',
            ],
        ],

        'object' => [
            'id' => $tincanlaunch->tincanactivityid,
            'objectType' => "Activity",
        ],

        "context" => [
            "registration" => $registrationid,
            "contextActivities" => [
                "parent" => [$parent],
                "grouping" => [
                    [
                        "id" => $CFG->wwwroot,
                        "objectType" => "Activity",
                    ],
                ],
                "category" => [
                    [
                        "id" => "https://moodle.org",
                        "objectType" => "Activity",
                        "definition" => [
                            "type" => "http://id.tincanapi.com/activitytype/source",
                        ],
                    ],
                ],
            ],
            "language" => tincanlaunch_get_moodle_language(),
        ],
        "timestamp" => date(DATE_ATOM),
    ];

    return client::for_instance($tincanlaunch->id)->save_statement($statement);
}

/**
 * Builds a Tin Can launch link for the current module and a given registration.
 *
 * @param string $registrationuuid The Tin Can Registration UUID associated with the launch.
 * @param object $tincanlaunch The tincanlaunch instance record. If null, uses global.
 * @return string Launch link including querystring.
 */
function tincanlaunch_get_launch_url($registrationuuid, $tincanlaunch = null) {
    // Support legacy callers that rely on globals.
    if ($tincanlaunch === null) {
        global $tincanlaunch;
    }

    $tincanlaunchsettings = tincanlaunch_settings($tincanlaunch->id);
    $expiry = new DateTime('NOW');
    $xapiduration = $tincanlaunchsettings['tincanlaunchlrsduration'];
    $expiry->add(new DateInterval('PT' . $xapiduration . 'M'));

    $url = trim($tincanlaunchsettings['tincanlaunchlrsendpoint']);

    // Call the function to get the credentials from the LRS.
    $basiclogin = trim($tincanlaunchsettings['tincanlaunchlrslogin']);
    $basicpass = trim($tincanlaunchsettings['tincanlaunchlrspass']);

    switch ($tincanlaunchsettings['tincanlaunchlrsauthentication']) {
            // Learning Locker 1.
        case "0":
            $creds = tincanlaunch_get_creds_learninglocker(
                $tincanlaunchsettings['tincanlaunchlrslogin'],
                $tincanlaunchsettings['tincanlaunchlrspass'],
                $url,
                $expiry,
                $registrationuuid,
                $tincanlaunch,
                client::for_instance($tincanlaunch->id)
            );
            if (empty($creds['contents']['key']) || empty($creds['contents']['secret'])) {
                throw new moodle_exception(
                    'tincanlaunch_notavailable',
                    'tincanlaunch',
                    '',
                    null,
                    'Learning Locker did not issue credentials. Status: ' . $creds['metadata']
                );
            }
            $basicauth = base64_encode($creds['contents']['key'] . ':' . $creds['contents']['secret']);
            break;

            // Watershed.
        case "2":
            $creds = tincanlaunch_get_creds_watershed(
                $basiclogin,
                $basicpass,
                $url,
                $xapiduration * 60,
                client::for_instance($tincanlaunch->id)
            );
            $basicauth = base64_encode($creds["key"] . ":" . $creds["secret"]);
            break;

        default:
            $basicauth = base64_encode($basiclogin . ":" . $basicpass);
            break;
    }

    // Build the URL to be returned.
    $queryseparator = parse_url($tincanlaunch->tincanlaunchurl, PHP_URL_QUERY) !== null ? '&' : '?';
    $rtnstring = $tincanlaunch->tincanlaunchurl . $queryseparator . http_build_query(
        [
            "endpoint" => $url,
            "auth" => "Basic " . $basicauth,
            "actor" => tincanlaunch_myjson_encode(tincanlaunch_getactor($tincanlaunch->id)),
            "registration" => $registrationuuid,
            "activity_id" => $tincanlaunch->tincanactivityid,
        ],
        '',
        '&',
        PHP_QUERY_RFC3986
    );

    return $rtnstring;
}

/**
 * Used with Learning Locker integration to fetch credentials from the LRS.
 * This process is not part of the xAPI specification or the Tin Can launch spec.
 *
 * @param string $basiclogin login/key for the LRS
 * @param string $basicpass pass/secret for the LRS
 * @param string $url LRS endpoint URL
 * @param DateTime $expiry expiry date for the credentials
 * @param string $registrationuuid registration UUID for the launch
 * @param object $tincanlaunch The tincanlaunch instance record. If null, uses global.
 * @param client|null $client The client to send the request with. If null, the activity's.
 * @return array The credentials in 'contents' (null on failure), and the HTTP status in 'metadata'.
 */
function tincanlaunch_get_creds_learninglocker(
    $basiclogin,
    $basicpass,
    $url,
    $expiry,
    $registrationuuid,
    $tincanlaunch = null,
    ?client $client = null
) {
    // Support legacy callers that rely on globals.
    if ($tincanlaunch === null) {
        global $tincanlaunch;
    }

    $actor = tincanlaunch_getactor($tincanlaunch->id);
    $data = [
        'scope' => ['all'],
        'expiry' => $expiry->format(DATE_ATOM),
        'historical' => false,
        'actors' => [
            "objectType" => 'Person',
            "name" => [$actor['name']],
        ],
        // Learning Locker 1 has always been sent an empty object here.
        'auth' => new stdClass(),
        'activity' => [
            $tincanlaunch->tincanactivityid,
        ],
        'registration' => $registrationuuid,
    ];

    foreach (['mbox', 'mbox_sha1sum', 'openid', 'account'] as $ifi) {
        if (isset($actor[$ifi])) {
            $data['actors'][$ifi] = [$actor[$ifi]];
            break;
        }
    }

    $client = $client ?? client::for_instance($tincanlaunch->id);
    $response = $client->request('POST', trim($url) . 'Basic/request', [
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode(trim($basiclogin) . ':' . trim($basicpass)),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, */*; q=0.01',
        ],
        'body' => tincanlaunch_myjson_encode($data),
    ]);

    return [
        'contents' => ($response->status === 200) ? $response->json() : null,
        'metadata' => $response->status,
    ];
}

/**
 * By default, PHP escapes slashes when encoding into JSON. This cause problems for Tin Can,
 * so this function unescapes the slashes after encoding.
 *
 * @param object $obj object or array encode to JSON
 * @return string JSON encoded object or array
 */
function tincanlaunch_myjson_encode($obj) {
    return str_replace('\\/', '/', json_encode($obj));
}

/**
 * Save data to the state. Note: registration is not used as this is a general bucket of data
 * against the activity/learner.
 *
 * @param string $data data to store as document
 * @param string $key id to store the document against
 * @param string $etag etag associated with the document last time it was fetched (may be null if document is new)
 * @param object $tincanlaunch The tincanlaunch instance record. If null, uses global.
 * @return response The LRS response.
 */
function tincanlaunch_get_global_parameters_and_save_state($data, $key, $etag, $tincanlaunch = null) {
    // Support legacy callers that rely on globals.
    if ($tincanlaunch === null) {
        global $tincanlaunch;
    }

    return client::for_instance($tincanlaunch->id)->save_state(
        $tincanlaunch->tincanactivityid,
        tincanlaunch_getactor($tincanlaunch->id),
        $key,
        tincanlaunch_myjson_encode($data),
        $etag
    );
}

/**
 * Save data to the agent profile.
 * Note: registration is not used as this is a general bucket of data against the activity/learner.
 * Note: fetches a new etag before storing. Will ALWAYS overwrite existing contents of the document.
 *
 * @param string $key id to store the document against
 * @param string $data data to store as document
 * @param object $tincanlaunch The tincanlaunch instance record. If null, uses global.
 * @return response The LRS response.
 */
function tincanlaunch_get_global_parameters_and_save_agentprofile($key, $data, $tincanlaunch = null) {
    // Support legacy callers that rely on globals.
    if ($tincanlaunch === null) {
        global $tincanlaunch;
    }

    $client = client::for_instance($tincanlaunch->id);
    $agent = tincanlaunch_getactor($tincanlaunch->id);

    // Replace the profile if it exists (If-Match its ETag), otherwise create it (If-None-Match: *).
    $etag = $client->get_agent_profile($agent, $key)->get_etag();
    return $client->save_agent_profile($agent, $key, tincanlaunch_myjson_encode($data), $etag);
}

/**
 * Get data from the state. Note: registration is not used as this is a general bucket of data
 * against the activity/learner.
 *
 * @param string $key id to store the document against
 * @param object $tincanlaunch The tincanlaunch instance record. If null, uses global.
 * @return response The LRS response: the document in $body when the status is 200, 404 if there is none.
 */
function tincanlaunch_get_global_parameters_and_get_state($key, $tincanlaunch = null) {
    // Support legacy callers that rely on globals.
    if ($tincanlaunch === null) {
        global $tincanlaunch;
    }

    return client::for_instance($tincanlaunch->id)->get_state(
        $tincanlaunch->tincanactivityid,
        tincanlaunch_getactor($tincanlaunch->id),
        $key
    );
}


/**
 * Get the current language of the current user and return it as an RFC 5646 language tag
 *
 * @return string RFC 5646 language tag
 */
function tincanlaunch_get_moodle_language() {
    $lang = current_language();
    $langarr = explode('_', $lang);
    if (count($langarr) >= 2) {
        return $langarr[0] . '-' . strtoupper($langarr[1]);
    } else {
        return $lang;
    }
}


/**
 * Used with Watershed integration to fetch credentials from the LRS.
 * This process is not part of the xAPI specification or the Tin Can launch spec.
 *
 * @param string $login login for Watershed
 * @param string $pass pass for Watershed
 * @param string $endpoint LRS endpoint URL
 * @param int $expiry number of seconds the credentials are required for
 * @param client|null $client The client to send the request with. If null, one for the endpoint.
 * @return array The key and secret.
 */
function tincanlaunch_get_creds_watershed($login, $pass, $endpoint, $expiry, ?client $client = null) {

    // Process input parameters.
    $auth = 'Basic ' . base64_encode($login . ':' . $pass);

    $explodedendpoint = explode('/', $endpoint);
    $wsserver = $explodedendpoint[0] . '//' . $explodedendpoint[2];
    $orgid = $explodedendpoint[5];

    // Create a session.
    $client = $client ?? new client($endpoint, $login, $pass);
    $sessionresponse = $client->request(
        'POST',
        $wsserver . "/api/organizations/" . $orgid . "/activity-providers/self/sessions",
        [
            'headers' => [
                'Authorization' => $auth,
                'Content-Type' => 'application/json',
            ],
            'body' => json_encode([
                "expireSeconds" => $expiry,
                "scope" => "xapi:all",
            ]),
        ]
    );

    $content = $sessionresponse->json(false);
    if ($sessionresponse->status === 200 && isset($content->key, $content->secret)) {
        return [
            "key" => $content->key,
            "secret" => $content->secret,
        ];
    } else {
        // The LRS's answer goes in the debug information, which only developers see.
        throw new moodle_exception(
            'apCreationFailed',
            'tincanlaunch',
            '',
            null,
            'Status: ' . $sessionresponse->status . '. Response: ' . ($content->message ?? $sessionresponse->body)
        );
    }
}

/**
 * Is this a registration id the plugin could have issued (a UUID)?
 *
 * Registration ids come back from the LRS state document and the launch URL, and both can be written by
 * anyone holding the LRS credentials, so nothing else is trusted as one.
 *
 * @param mixed $registrationid The value to check.
 * @return bool
 */
function tincanlaunch_is_registration_id($registrationid): bool {
    return is_string($registrationid)
        && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $registrationid) === 1;
}

/**
 * The registrations in a state document, ready to display.
 *
 * Entries whose key is not a registration id are skipped, and dates that cannot be read are shown as '-'.
 * The values are plain text: escape them on output.
 *
 * @param mixed $registrationdata The decoded registration state document, keyed by registration id.
 * @param bool $single Return only the first (most recently launched) registration.
 * @return array[] Each with 'registration', 'created' and 'lastlaunched'.
 */
function tincanlaunch_registration_rows($registrationdata, bool $single = false): array {
    if (!is_array($registrationdata)) {
        return [];
    }
    $formatdate = function ($value): string {
        if (!is_string($value) || $value === '') {
            return '-';
        }
        try {
            return (new \DateTime($value))->format('D, d M Y H:i:s');
        } catch (\Exception $e) {
            return '-';
        }
    };
    $rows = [];
    foreach ($registrationdata as $registrationid => $item) {
        if (!tincanlaunch_is_registration_id($registrationid) || !is_array($item)) {
            continue;
        }
        $rows[] = [
            'registration' => strtolower($registrationid),
            'created' => $formatdate($item['created'] ?? null),
            'lastlaunched' => $formatdate($item['lastlaunched'] ?? null),
        ];
        if ($single) {
            break;
        }
    }
    return $rows;
}

/**
 * May the current user launch activities?
 *
 * Guests may not. Every guest is the same Moodle user, so they would share one xAPI actor, one set of
 * registrations and one bookmark state, and a launch hands the LRS credentials to the browser.
 *
 * @return bool
 */
function tincanlaunch_can_launch(): bool {
    return isloggedin() && !isguestuser();
}
