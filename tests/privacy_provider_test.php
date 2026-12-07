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
 * Unit tests for mod_tincanlaunch privacy provider.
 *
 * @package    mod_tincanlaunch
 * @copyright  2024 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_tincanlaunch;

use core_privacy\local\metadata\collection;
use core_privacy\tests\provider_testcase;
use mod_tincanlaunch\privacy\provider;

/**
 * Unit tests for mod_tincanlaunch privacy provider.
 *
 * @package    mod_tincanlaunch
 * @copyright  2024 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \mod_tincanlaunch\privacy\provider
 */
final class privacy_provider_test extends provider_testcase {
    /**
     * Test get_metadata returns expected external location.
     */
    public function test_get_metadata(): void {
        $collection = new collection('mod_tincanlaunch');
        $collection = provider::get_metadata($collection);

        $items = $collection->get_collection();
        $this->assertNotEmpty($items);

        // Find the external location link.
        $found = false;
        foreach ($items as $item) {
            if ($item instanceof \core_privacy\local\metadata\types\external_location) {
                $found = true;
                $privacyfields = $item->get_privacy_fields();
                $this->assertArrayHasKey('actor_name', $privacyfields);
                $this->assertArrayHasKey('actor_email', $privacyfields);
                $this->assertArrayHasKey('actor_account_name', $privacyfields);
                $this->assertArrayHasKey('registration', $privacyfields);
                $this->assertArrayHasKey('statements', $privacyfields);
                $this->assertArrayHasKey('agent_profile', $privacyfields);
            }
        }
        $this->assertTrue($found, 'External location metadata should be present');
    }

    /**
     * The plugin stores no personal data in Moodle, so it handles no export or deletion requests itself.
     */
    public function test_metadata_only(): void {
        $this->assertFalse(is_subclass_of(provider::class, \core_privacy\local\request\core_user_data_provider::class));
        $this->assertFalse(is_subclass_of(provider::class, \core_privacy\local\request\core_userlist_provider::class));
    }
}
