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
 * Unit tests for reading registrations back from the LRS state document.
 *
 * The state document can be written by anyone with the LRS credentials, which in "None" mode every
 * learner's browser receives, so nothing in it is trusted.
 *
 * @package    mod_tincanlaunch
 * @copyright  2026 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::tincanlaunch_is_registration_id
 * @covers ::tincanlaunch_registration_rows
 */
final class registration_test extends \basic_testcase {
    /**
     * Data provider for test_is_registration_id.
     *
     * @return array
     */
    public static function registration_id_provider(): array {
        return [
            'UUID' => ['0b8c3a4e-6f2d-4c1a-9e7b-2d5f8a1c3e4b', true],
            'Upper case UUID' => ['0B8C3A4E-6F2D-4C1A-9E7B-2D5F8A1C3E4B', true],
            'Markup' => ["x'><img src=x onerror=alert(1)>", false],
            'UUID with markup after it' => ["0b8c3a4e-6f2d-4c1a-9e7b-2d5f8a1c3e4b'><b>", false],
            'UUID with a newline after it' => ["0b8c3a4e-6f2d-4c1a-9e7b-2d5f8a1c3e4b\n", false],
            'No hyphens' => ['0b8c3a4e6f2d4c1a9e7b2d5f8a1c3e4b', false],
            'Empty' => ['', false],
            'Integer key' => [0, false],
        ];
    }

    /**
     * Only a UUID is a registration id.
     *
     * @dataProvider registration_id_provider
     * @param mixed $value The value.
     * @param bool $expected Is it a registration id?
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('registration_id_provider')]
    public function test_is_registration_id($value, bool $expected): void {
        $this->assertSame($expected, tincanlaunch_is_registration_id($value));
    }

    /**
     * Registrations whose key is not a UUID are dropped, and dates that cannot be read show as '-'.
     */
    public function test_registration_rows(): void {
        $state = [
            '0b8c3a4e-6f2d-4c1a-9e7b-2d5f8a1c3e4b' => [
                'created' => '2026-12-01T10:00:00+00:00',
                'lastlaunched' => '2026-12-02T11:30:00+00:00',
            ],
            "x'><img src=x onerror=alert(1)>" => [
                'created' => '2026-12-01T10:00:00+00:00',
                'lastlaunched' => '2026-12-01T10:00:00+00:00',
            ],
            'D4C1A9E7-2D5F-4A1C-8E4B-0B8C3A4E6F2D' => [
                'created' => '<script>alert(1)</script>',
                'lastlaunched' => ['not', 'a', 'date'],
            ],
            '1a2b3c4d-1a2b-4c3d-8e9f-1a2b3c4d5e6f' => 'not a registration',
        ];

        $this->assertSame([
            [
                'registration' => '0b8c3a4e-6f2d-4c1a-9e7b-2d5f8a1c3e4b',
                'created' => 'Tue, 01 Dec 2026 10:00:00',
                'lastlaunched' => 'Wed, 02 Dec 2026 11:30:00',
            ],
            [
                'registration' => 'd4c1a9e7-2d5f-4a1c-8e4b-0b8c3a4e6f2d',
                'created' => '-',
                'lastlaunched' => '-',
            ],
        ], tincanlaunch_registration_rows($state));
    }

    /**
     * A single-registration activity shows only the first valid registration, the most recently launched.
     */
    public function test_registration_rows_single(): void {
        $launched = fn(string $date): array => ['created' => $date, 'lastlaunched' => $date];
        $state = [
            'not-a-uuid' => $launched('2026-12-03T00:00:00Z'),
            '0b8c3a4e-6f2d-4c1a-9e7b-2d5f8a1c3e4b' => $launched('2026-12-02T00:00:00Z'),
            '1a2b3c4d-1a2b-4c3d-8e9f-1a2b3c4d5e6f' => $launched('2026-12-01T00:00:00Z'),
        ];

        $rows = tincanlaunch_registration_rows($state, true);
        $this->assertSame(['0b8c3a4e-6f2d-4c1a-9e7b-2d5f8a1c3e4b'], array_column($rows, 'registration'));
    }

    /**
     * A state document that is not an object of registrations has none.
     */
    public function test_registration_rows_not_a_document(): void {
        $this->assertSame([], tincanlaunch_registration_rows(null));
        $this->assertSame([], tincanlaunch_registration_rows('<b>'));
        $this->assertSame([], tincanlaunch_registration_rows([]));
    }
}
