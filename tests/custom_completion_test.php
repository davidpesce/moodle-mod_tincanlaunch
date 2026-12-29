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
 * Unit tests for mod_tincanlaunch custom completion.
 *
 * @package    mod_tincanlaunch
 * @copyright  2024 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_tincanlaunch;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/tincanlaunch/lib.php');

use mod_tincanlaunch\completion\custom_completion;

/**
 * Unit tests for mod_tincanlaunch custom completion rules.
 *
 * @package    mod_tincanlaunch
 * @copyright  2024 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \mod_tincanlaunch\completion\custom_completion
 */
final class custom_completion_test extends \advanced_testcase {
    /**
     * Test get_defined_custom_rules returns the expected rules.
     */
    public function test_get_defined_custom_rules(): void {
        $rules = custom_completion::get_defined_custom_rules();

        $this->assertIsArray($rules);
        $this->assertCount(2, $rules);
        $this->assertContains('tincancompletionverb', $rules);
        $this->assertContains('tincancompletioexpiry', $rules);
    }

    /**
     * Test get_sort_order returns completionview and custom rules.
     */
    public function test_get_sort_order(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('tincanlaunch', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'tincanverbid' => 'http://adlnet.gov/expapi/verbs/completed',
            'tincanexpiry' => 30,
        ]);

        $cm = get_coursemodule_from_instance('tincanlaunch', $instance->id);
        $cminfo = \cm_info::create($cm);

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $customcompletion = new custom_completion($cminfo, $student->id);
        $sortorder = $customcompletion->get_sort_order();

        $this->assertIsArray($sortorder);
        $this->assertContains('completionview', $sortorder);
        $this->assertContains('tincancompletionverb', $sortorder);
        $this->assertContains('tincancompletioexpiry', $sortorder);
    }

    /**
     * Test get_custom_rule_descriptions returns descriptions for both rules.
     */
    public function test_get_custom_rule_descriptions(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('tincanlaunch', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'tincanverbid' => 'http://adlnet.gov/expapi/verbs/completed',
            'tincanexpiry' => 30,
        ]);

        $cm = get_coursemodule_from_instance('tincanlaunch', $instance->id);
        $cminfo = \cm_info::create($cm);

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $customcompletion = new custom_completion($cminfo, $student->id);
        $descriptions = $customcompletion->get_custom_rule_descriptions();

        $this->assertIsArray($descriptions);
        $this->assertArrayHasKey('tincancompletionverb', $descriptions);
        $this->assertArrayHasKey('tincancompletioexpiry', $descriptions);
        // The verb description should contain the verb name extracted from the URI.
        $this->assertStringContainsString('Completed', $descriptions['tincancompletionverb']);
        // The expiry description should contain the number of days.
        $this->assertStringContainsString('30', $descriptions['tincancompletioexpiry']);
    }

    /**
     * Test manual_completion_always_shown returns true.
     */
    public function test_manual_completion_always_shown(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('tincanlaunch', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'tincanverbid' => 'http://adlnet.gov/expapi/verbs/completed',
        ]);

        $cm = get_coursemodule_from_instance('tincanlaunch', $instance->id);
        $cminfo = \cm_info::create($cm);

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $customcompletion = new custom_completion($cminfo, $student->id);
        $this->assertTrue($customcompletion->manual_completion_always_shown());
    }

    /**
     * An expiry without a verb is ignored, so viewing the activity completes it.
     */
    public function test_expiry_without_verb_is_ignored(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('tincanlaunch', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => COMPLETION_VIEW_REQUIRED,
            'tincanverbid' => '',
            'tincanexpiry' => 365,
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);

        $this->assertSame([], (new custom_completion($cm, $student->id))->get_available_custom_rules());

        $completion = new \completion_info($course);
        $completion->set_module_viewed($cm, $student->id);

        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
    }

    /**
     * An expiry with a verb remains an active completion rule.
     */
    public function test_expiry_with_verb_is_available(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('tincanlaunch', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'tincanverbid' => 'http://adlnet.gov/expapi/verbs/completed',
            'tincanexpiry' => 30,
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);

        $this->assertSame(
            ['tincancompletionverb', 'tincancompletioexpiry'],
            (new custom_completion($cm, $student->id))->get_available_custom_rules()
        );
    }

    /**
     * The form does not accept an expiry without a verb as the only completion condition.
     */
    public function test_form_requires_verb_for_expiry(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/tincanlaunch/mod_form.php');

        $form = (new \ReflectionClass(\mod_tincanlaunch_mod_form::class))->newInstanceWithoutConstructor();
        $data = [
            'completionverbenabled' => 0,
            'completionexpiryenabled' => 1,
            'tincanexpiry' => 365,
        ];
        $this->assertFalse($form->completion_rule_enabled($data));

        $data['completionverbenabled'] = 1;
        $data['tincanverbid'] = 'http://adlnet.gov/expapi/verbs/completed';
        $this->assertTrue($form->completion_rule_enabled($data));
    }

    /**
     * Without a verb the form unticks, does not validate and does not store the expiry.
     *
     * @dataProvider form_expiry_provider
     * @param string $verb Verb stored for and submitted with the activity.
     * @param bool $used Whether the expiry is expected to be used.
     */
    public function test_form_uses_expiry_only_with_verb(string $verb, bool $used): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/tincanlaunch/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->create_module('tincanlaunch', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => COMPLETION_VIEW_REQUIRED,
            'tincanverbid' => $verb,
            'tincanexpiry' => 30,
        ]);
        $cm = get_coursemodule_from_instance('tincanlaunch', $instance->id, 0, false, MUST_EXIST);
        [$cm, , , $data, $section] = get_moduleinfo_data($cm, $course);
        // The form reads the course from the page.
        $PAGE->set_course($course);
        $form = new \mod_tincanlaunch_mod_form($data, $section->section, $cm, $course);

        $defaults = (array) $data;
        $form->data_preprocessing($defaults);
        $this->assertSame($used, !empty($defaults['completionexpiryenabled']));

        $submitted = [
            'completionunlocked' => 1,
            'availabilityconditionsjson' => '',
            'completionverbenabled' => (int) ($verb !== ''),
            'tincanverbid' => $verb,
            'completionexpiryenabled' => 1,
            'tincanexpiry' => 0,
        ] + (array) $data;
        $this->assertSame($used, array_key_exists('completionexpirygroup', $form->validation($submitted, [])));

        $saved = (object) (['tincanexpiry' => 30] + $submitted);
        $form->data_postprocessing($saved);
        $this->assertEquals($used ? 30 : '', $saved->tincanexpiry);
    }

    /**
     * Data provider for test_form_uses_expiry_only_with_verb.
     *
     * @return array
     */
    public static function form_expiry_provider(): array {
        return [
            'without verb' => ['', false],
            'with verb' => ['http://adlnet.gov/expapi/verbs/completed', true],
        ];
    }
}
