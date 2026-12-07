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
require_once($CFG->dirroot . '/mod/tincanlaunch/locallib.php');

/**
 * Unit tests for who may launch an activity.
 *
 * @package    mod_tincanlaunch
 * @copyright  2026 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::tincanlaunch_can_launch
 */
final class launch_access_test extends \advanced_testcase {
    /**
     * A logged-in user may launch; the guest user and a visitor who is not logged in may not.
     */
    public function test_can_launch(): void {
        $this->resetAfterTest();

        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertTrue(tincanlaunch_can_launch());

        $this->setAdminUser();
        $this->assertTrue(tincanlaunch_can_launch());

        $this->setGuestUser();
        $this->assertFalse(tincanlaunch_can_launch());

        $this->setUser(null);
        $this->assertFalse(tincanlaunch_can_launch());
    }
}
