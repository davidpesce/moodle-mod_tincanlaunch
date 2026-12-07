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
 * Privacy provider for mod_tincanlaunch.
 *
 * @package    mod_tincanlaunch
 * @copyright  2024 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_tincanlaunch\privacy;

use core_privacy\local\metadata\collection;

/**
 * Privacy provider for mod_tincanlaunch.
 *
 * The plugin stores no personal data in Moodle: what it records about a learner goes to the external
 * Learning Record Store (LRS), which is declared here. Requests to export or delete that data are for
 * the LRS's operator. The activity's "launched" events are in Moodle's logs, which core's log stores
 * export and delete.
 *
 * @package    mod_tincanlaunch
 * @copyright  2024 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements \core_privacy\local\metadata\provider {
    /**
     * Returns metadata about the user data stored and/or transmitted by this plugin.
     *
     * @param collection $collection The initialised collection to add items to.
     * @return collection A listing of user data stored or transmitted through this system.
     */
    public static function get_metadata(collection $collection): collection {
        // Data sent to the external LRS.
        $collection->add_external_location_link(
            'lrs',
            [
                'actor_name' => 'privacy:metadata:lrs:actor_name',
                'actor_email' => 'privacy:metadata:lrs:actor_email',
                'actor_account_name' => 'privacy:metadata:lrs:actor_account_name',
                'registration' => 'privacy:metadata:lrs:registration',
                'statements' => 'privacy:metadata:lrs:statements',
                'agent_profile' => 'privacy:metadata:lrs:agent_profile',
            ],
            'privacy:metadata:lrs'
        );

        // The tincanlaunch_lrs table stores per-instance LRS configuration (not per-user data).

        return $collection;
    }
}
