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

namespace mod_tincanlaunch;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/tincanlaunch/lib.php');
require_once($CFG->dirroot . '/mod/tincanlaunch/locallib.php');
require_once($CFG->dirroot . '/mod/tincanlaunch/tests/fixtures/mock_lrs.php');

/**
 * Unit tests for the plugin's LRS requests, against a mock LRS.
 *
 * @package    mod_tincanlaunch
 * @copyright  2026 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::tincanlaunch_get_global_parameters_and_save_agentprofile
 * @covers ::tincanlaunch_get_global_parameters_and_get_state
 * @covers ::tincanlaunch_get_global_parameters_and_save_state
 * @covers ::tincan_launched_statement
 * @covers ::tincanlaunch_get_launch_url
 * @covers ::tincanlaunch_get_creds_watershed
 * @covers ::tincanlaunch_get_creds_learninglocker
 * @covers ::tincanlaunch_get_statements
 * @covers ::tincanlaunch_get_statements_batch
 */
final class locallib_test extends \advanced_testcase {
    use mock_lrs;

    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The learner. */
    private $user;

    /** @var \stdClass The tincanlaunch instance. */
    private $tincanlaunch;

    /**
     * A course with an activity on the site's LRS, a learner, and the mock LRS.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        tincanlaunch_reset_settings_cache();

        set_config('tincanlaunchlrsendpoint', 'https://lrs.example.com/xapi/', 'tincanlaunch');
        set_config('tincanlaunchlrsauthentication', 1, 'tincanlaunch');
        set_config('tincanlaunchlrslogin', 'key', 'tincanlaunch');
        set_config('tincanlaunchlrspass', 'secret', 'tincanlaunch');
        set_config('tincanlaunchlrsduration', 9000, 'tincanlaunch');
        set_config('tincanlaunchcustomacchp', '', 'tincanlaunch');
        set_config('tincanlaunchuseactoremail', 1, 'tincanlaunch');

        $this->course = $this->getDataGenerator()->create_course(['fullname' => 'Safety 101', 'summary' => 'About safety']);
        $this->user = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'ann@example.com']);
        $this->tincanlaunch = $this->getDataGenerator()->create_module('tincanlaunch', [
            'course' => $this->course->id,
            'tincanactivityid' => 'https://example.com/activity/1',
            'tincanlaunchurl' => 'https://content.example.com/index.html',
        ]);
        $this->setUser($this->user);
        $this->start_mock_lrs();
    }

    /**
     * Put the network back.
     */
    protected function tearDown(): void {
        $this->stop_mock_lrs();
        tincanlaunch_reset_settings_cache();
        parent::tearDown();
    }

    /**
     * The learner's agent, as sent to the LRS.
     *
     * @return array
     */
    private function agent(): array {
        return ['objectType' => 'Agent', 'name' => fullname($this->user), 'mbox' => 'mailto:ann@example.com'];
    }

    /**
     * A new agent profile is created with If-None-Match: *, even when the LRS's 404 has an ETag (#256).
     */
    public function test_save_agentprofile_new(): void {
        $this->answer(404, '', ['ETag' => '"5ba93c9db0cff93f52b521d7420e43f6eda2784f"']);
        $this->answer(204);

        $response = tincanlaunch_get_global_parameters_and_save_agentprofile(
            'CMI5LearnerPreferences',
            ['languagePreference' => 'en'],
            $this->tincanlaunch
        );

        $this->assertSame(204, $response->status);
        $this->assertSame('GET', $this->request(0)->getMethod());
        $this->assertSame('PUT', $this->request(1)->getMethod());
        $this->assertSame('/xapi/agents/profile', $this->request(1)->getUri()->getPath());
        $this->assertSame('CMI5LearnerPreferences', $this->query(1)['profileId']);
        $this->assertSame($this->agent(), json_decode($this->query(1)['agent'], true));
        $this->assertSame('*', $this->request(1)->getHeaderLine('If-None-Match'));
        $this->assertFalse($this->request(1)->hasHeader('If-Match'));
        $this->assertSame(['languagePreference' => 'en'], $this->body(1));
    }

    /**
     * An existing agent profile is replaced with If-Match its ETag.
     */
    public function test_save_agentprofile_existing(): void {
        $this->answer(200, ['languagePreference' => 'fr'], ['ETag' => '"abc"']);
        $this->answer(204);

        tincanlaunch_get_global_parameters_and_save_agentprofile(
            'CMI5LearnerPreferences',
            ['languagePreference' => 'en'],
            $this->tincanlaunch
        );

        $this->assertSame('"abc"', $this->request(1)->getHeaderLine('If-Match'));
        $this->assertFalse($this->request(1)->hasHeader('If-None-Match'));
    }

    /**
     * The registrations state round trip launch.php makes: read, then write back with the read's ETag.
     */
    public function test_state_round_trip(): void {
        $this->answer(404, '', ['ETag' => '"5ba93c9d"']);
        $this->answer(204);
        $key = tincanlaunch_get_registration_key();

        $read = tincanlaunch_get_global_parameters_and_get_state($key, $this->tincanlaunch);
        $this->assertSame(404, $read->status);
        tincanlaunch_get_global_parameters_and_save_state(
            ['r1' => ['created' => 'now']],
            $key,
            $read->get_etag(),
            $this->tincanlaunch
        );

        $this->assertSame('/xapi/activities/state', $this->request(1)->getUri()->getPath());
        $this->assertSame('https://example.com/activity/1', $this->query(1)['activityId']);
        $this->assertSame($key, $this->query(1)['stateId']);
        $this->assertFalse($this->request(1)->hasHeader('If-Match'));
        $this->assertSame(['r1' => ['created' => 'now']], $this->body(1));
    }

    /**
     * The launched statement is PUT under a new id, about the activity, in the course.
     */
    public function test_launched_statement(): void {
        global $CFG;
        $this->answer(204);

        $response = tincan_launched_statement('22222222-2222-4222-8222-222222222222', $this->tincanlaunch, $this->course);

        $this->assertSame(204, $response->status);
        $statement = $this->body(0);
        $this->assertSame('PUT', $this->request(0)->getMethod());
        $this->assertSame($statement['id'], $this->query(0)['statementId']);
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
        $this->assertMatchesRegularExpression($uuid, $statement['id']);
        $this->assertSame($this->agent(), $statement['actor']);
        $this->assertSame('http://adlnet.gov/expapi/verbs/launched', $statement['verb']['id']);
        $this->assertSame(['id' => 'https://example.com/activity/1', 'objectType' => 'Activity'], $statement['object']);
        $this->assertSame('22222222-2222-4222-8222-222222222222', $statement['context']['registration']);
        $this->assertSame([
            'id' => $CFG->wwwroot . '/course/view.php?id=' . $this->course->id,
            'objectType' => 'Activity',
            'definition' => ['description' => ['en-US' => 'About safety'], 'name' => ['en-US' => 'Safety 101']],
        ], $statement['context']['contextActivities']['parent'][0]);
        $this->assertSame($CFG->wwwroot, $statement['context']['contextActivities']['grouping'][0]['id']);
        $this->assertNotEmpty($statement['timestamp']);
    }

    /**
     * The launch URL hands the content the endpoint, Basic auth, the learner's agent and the registration.
     */
    public function test_launch_url(): void {
        $url = tincanlaunch_get_launch_url('22222222-2222-4222-8222-222222222222', $this->tincanlaunch);

        $this->assertStringStartsWith('https://content.example.com/index.html?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('https://lrs.example.com/xapi/', $query['endpoint']);
        $this->assertSame('Basic ' . base64_encode('key:secret'), $query['auth']);
        $this->assertSame($this->agent(), json_decode($query['actor'], true));
        $this->assertStringStartsWith('{"objectType":"Agent","name":', $query['actor']);
        $this->assertSame('22222222-2222-4222-8222-222222222222', $query['registration']);
        $this->assertSame('https://example.com/activity/1', $query['activity_id']);
        $this->assertCount(0, $this->requests);
    }

    /**
     * Watershed credentials come from a session on the organization's activity provider.
     */
    public function test_creds_watershed(): void {
        $this->answer(200, ['key' => 'wskey', 'secret' => 'wssecret']);

        $creds = tincanlaunch_get_creds_watershed('login', 'pass', 'https://watershed.example.com/api/organizations/42/lrs/', 600);

        $this->assertSame(['key' => 'wskey', 'secret' => 'wssecret'], $creds);
        $this->assertSame(
            'https://watershed.example.com/api/organizations/42/activity-providers/self/sessions',
            (string) $this->request(0)->getUri()
        );
        $this->assertSame('POST', $this->request(0)->getMethod());
        $this->assertSame('Basic ' . base64_encode('login:pass'), $this->request(0)->getHeaderLine('Authorization'));
        $this->assertSame(['expireSeconds' => 600, 'scope' => 'xapi:all'], $this->body(0));

        // A failure shows a language string; the LRS's answer is only in the debug information.
        $this->answer(401, ['message' => 'Bad credentials']);
        try {
            tincanlaunch_get_creds_watershed('login', 'wrong', 'https://watershed.example.com/api/organizations/42/lrs/', 600);
            $this->fail('Expected an exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('apCreationFailed', $e->errorcode);
            $this->assertStringStartsWith(get_string('apCreationFailed', 'tincanlaunch'), $e->getMessage());
            $this->assertStringContainsString('Status: 401. Response: Bad credentials', $e->debuginfo);
        }
    }

    /**
     * A launch fails clearly when Learning Locker issues no credentials, rather than launching with empty ones.
     */
    public function test_launch_url_learninglocker_failure(): void {
        set_config('tincanlaunchlrsauthentication', 0, 'tincanlaunch');
        tincanlaunch_reset_settings_cache();
        $this->answer(401, 'Unauthorized');

        try {
            tincanlaunch_get_launch_url('22222222-2222-4222-8222-222222222222', $this->tincanlaunch);
            $this->fail('Expected an exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('tincanlaunch_notavailable', $e->errorcode);
            $this->assertStringContainsString('Status: 401', $e->debuginfo);
        }
    }

    /**
     * Learning Locker credentials are requested for the learner, the activity and the registration.
     */
    public function test_creds_learninglocker(): void {
        $this->answer(200, ['key' => 'llkey', 'secret' => 'llsecret']);

        $creds = tincanlaunch_get_creds_learninglocker(
            'key',
            'secret',
            'https://ll.example.com/data/xAPI/',
            new \DateTime('2030-01-01T00:00:00+00:00'),
            '22222222-2222-4222-8222-222222222222',
            $this->tincanlaunch
        );

        $this->assertSame(['key' => 'llkey', 'secret' => 'llsecret'], $creds['contents']);
        $this->assertSame('https://ll.example.com/data/xAPI/Basic/request', (string) $this->request(0)->getUri());
        $body = $this->body(0);
        $this->assertSame(
            ['objectType' => 'Person', 'name' => [fullname($this->user)], 'mbox' => ['mailto:ann@example.com']],
            $body['actors']
        );
        $this->assertSame(['https://example.com/activity/1'], $body['activity']);
        $this->assertStringContainsString('"auth":{}', (string) $this->request(0)->getBody());
        $this->assertSame('2030-01-01T00:00:00+00:00', $body['expiry']);
    }

    /**
     * A learner's statement query asks for their statements about the activity itself, every page.
     */
    public function test_get_statements(): void {
        $this->answer(200, ['statements' => [['id' => 's1']], 'more' => '/xapi/statements?more=p2']);
        $this->answer(200, ['statements' => [['id' => 's2']], 'more' => '']);

        $response = tincanlaunch_get_statements(
            'https://lrs.example.com/xapi/',
            'key',
            'secret',
            '1.0.0',
            'https://example.com/activity/1',
            $this->agent(),
            'http://adlnet.gov/expapi/verbs/completed',
            '2026-01-01T00:00:00+00:00'
        );

        $this->assertTrue($response->is_success());
        $this->assertSame(['s1', 's2'], array_column($response->content, 'id'));
        $query = $this->query(0);
        $this->assertSame('https://example.com/activity/1', $query['activity']);
        $this->assertSame('http://adlnet.gov/expapi/verbs/completed', $query['verb']);
        $this->assertSame($this->agent(), json_decode($query['agent'], true));
        $this->assertSame('false', $query['related_activities']);
        $this->assertSame('ids', $query['format']);
        $this->assertSame('2026-01-01T00:00:00+00:00', $query['since']);
    }

    /**
     * The batch query asks for every learner's statements, in canonical format.
     */
    public function test_get_statements_batch(): void {
        $this->answer(200, ['statements' => [], 'more' => '']);

        $response = tincanlaunch_get_statements_batch(
            'https://lrs.example.com/xapi/',
            'key',
            'secret',
            '1.0.0',
            'https://example.com/activity/1',
            'http://adlnet.gov/expapi/verbs/completed'
        );

        $this->assertSame([], $response->content);
        $query = $this->query(0);
        $this->assertArrayNotHasKey('agent', $query);
        $this->assertArrayNotHasKey('since', $query);
        $this->assertSame('canonical', $query['format']);
        $this->assertSame('false', $query['related_activities']);
    }
}
