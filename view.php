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
 * Displays an instance of tincanlaunch.
 *
 * @package mod_tincanlaunch
 * @copyright  2013 Andrew Downes
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_tincanlaunch;

// phpcs:ignore moodle.Files.RequireLogin.Missing -- require_login() is called in header.php.
require_once(__DIR__ . '/../../config.php');
require('header.php'); // Includes lib.php, locallib.php, params, and require_login().

// Trigger module viewed event.
$event = \mod_tincanlaunch\event\course_module_viewed::create([
    'objectid' => $tincanlaunch->id,
    'context' => $context,
]);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('tincanlaunch', $tincanlaunch);
$event->add_record_snapshot('course_modules', $cm);
$event->trigger();

// Print the page header.
$PAGE->set_url('/mod/tincanlaunch/view.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($tincanlaunch->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
echo $OUTPUT->header();

if ($tincanlaunch->intro) {
    // Conditions to show the intro can change to look for own settings.
    echo $OUTPUT->box(
        format_module_intro('tincanlaunch', $tincanlaunch, $cm->id),
        'generalbox mod_introbox',
        'tincanlaunchintro'
    );
}

// Guests see the activity but cannot launch it, and nothing is asked of the LRS for them.
if (!tincanlaunch_can_launch()) {
    echo $OUTPUT->notification(get_string('guestnolaunch', 'tincanlaunch'), \core\output\notification::NOTIFY_INFO, false);
    echo $OUTPUT->single_button(get_login_url(), get_string('login'));
    echo $OUTPUT->footer();
    exit;
}

$getregistrationdatafromlrsstate = tincanlaunch_get_global_parameters_and_get_state(
    tincanlaunch_get_registration_key()
);

$statuscode = $getregistrationdatafromlrsstate->status;

// Generate a registration id for any new attempt.
$newregistrationid = \core\uuid::generate();

// Evaluate the LRS status code.
if ($statuscode != 200 && $statuscode != 404) {
    // Some error other than 404.
    debugging("Error attempting to get registration data from State API. Status: " . $statuscode, DEBUG_DEVELOPER);
    throw new \moodle_exception('tincanlaunch_notavailable', 'tincanlaunch');
}

// The registrations on the LRS: none when it has no state document yet (404).
$single = $tincanlaunch->tincanmultipleregs == 0;
$registrations = $statuscode == 200
    ? tincanlaunch_registration_rows($getregistrationdatafromlrsstate->json(), $single)
    : [];

$newattemptlink = \html_writer::div(
    \html_writer::tag('a', get_string('tincanlaunch_attempt', 'tincanlaunch'), [
        'class' => 'btn btn-primary',
        'id' => 'tincanlaunch_newattemptlink-' . $newregistrationid,
    ]),
    '',
    ['id' => 'tincanlaunch_newattempt']
);

if ($tincanlaunch->tincansimplelaunchnav == 1) {
    // Simplified navigation: relaunch the most recent registration, or start one.
    $simplifiedregid = $registrations ? $registrations[0]['registration'] : $newregistrationid;
    echo \html_writer::div(
        \html_writer::tag('a', '', ['id' => 'tincanlaunch_simplifiedlink-' . $simplifiedregid]),
        '',
        ['id' => 'tincanlaunch_simplified']
    );
} else if ($registrations) {
    // Classic launch navigation.
    $table = new \html_table();
    $table->id = 'tincanlaunch_attempttable';
    $table->caption = get_string('modulenameplural', 'tincanlaunch');
    $table->head = [
        get_string('tincanlaunchviewfirstlaunched', 'tincanlaunch'),
        get_string('tincanlaunchviewlastlaunched', 'tincanlaunch'),
        get_string('tincanlaunchviewlaunchlinkheader', 'tincanlaunch'),
    ];
    // The table does not escape cell text, and the dates come from the LRS.
    foreach ($registrations as $registration) {
        $table->data[] = [
            s($registration['created']),
            s($registration['lastlaunched']),
            \html_writer::tag('a', get_string('tincanlaunchviewlaunchlink', 'tincanlaunch'), [
                'id' => 'tincanrelaunch_attempt-' . $registration['registration'],
            ]),
        ];
    }
    echo \html_writer::table($table);

    // Multiple registrations - display the new registration attempt link.
    if (!$single) {
        echo $newattemptlink;
    }
} else {
    echo $newattemptlink;
}

// Add status placeholder.
echo \html_writer::div('', '', ['id' => 'tincanlaunch_status']);

// New AMD module.
$courseid = $tincanlaunch->course;
$PAGE->requires->js_call_amd('mod_tincanlaunch/launch', 'init', [$courseid]);

echo $OUTPUT->footer();
