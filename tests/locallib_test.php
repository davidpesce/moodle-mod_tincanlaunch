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

/**
 * Unit tests for the LRS document helpers in mod_tincanlaunch locallib.php.
 *
 * @package    mod_tincanlaunch
 * @copyright  2026 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::tincanlaunch_get_document_etag
 * @covers ::tincanlaunch_get_global_parameters_and_save_agentprofile
 */
final class locallib_test extends \advanced_testcase {
    /** @var string The ETag Yet Analytics SQL LRS sends with a 404 for a missing document. */
    private const ETAG_ON_404 = '"5ba93c9db0cff93f52b521d7420e43f6eda2784f"';

    /**
     * Build the response TinCanPHP returns from a document GET.
     *
     * TinCanPHP retrieves documents with ignore404, so a 404 comes back as a success with an empty
     * document, carrying whatever ETag header the LRS sent.
     *
     * @param int $status HTTP status of the GET.
     * @param string|null $etag ETag header the LRS sent, if any.
     * @return \TinCan\LRSResponse
     */
    private static function document_response(int $status, ?string $etag): \TinCan\LRSResponse {
        $doc = new \TinCan\AgentProfile(['id' => 'CMI5LearnerPreferences']);
        if ($etag !== null) {
            $doc->setEtag($etag);
        }
        $success = ($status >= 200 && $status < 300) || $status === 404;
        return new \TinCan\LRSResponse($success, $doc, ['status' => $status]);
    }

    /**
     * Data provider for test_get_document_etag.
     *
     * @return array
     */
    public static function get_document_etag_provider(): array {
        return [
            'Existing document' => [200, '"abc123"', '"abc123"'],
            'Missing document, LRS sends an ETag (SQL LRS)' => [404, self::ETAG_ON_404, null],
            'Missing document, no ETag' => [404, null, null],
            'Existing document without an ETag' => [200, null, null],
            'Server error' => [500, '"abc123"', null],
        ];
    }

    /**
     * Only an existing document's ETag is returned for use in If-Match.
     *
     * @dataProvider get_document_etag_provider
     * @param int $status HTTP status of the GET.
     * @param string|null $etag ETag header the LRS sent.
     * @param string|null $expected Expected result.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('get_document_etag_provider')]
    public function test_get_document_etag(int $status, ?string $etag, ?string $expected): void {
        $this->assertSame($expected, tincanlaunch_get_document_etag(self::document_response($status, $etag)));
    }

    /**
     * A response whose content is not a document has no ETag.
     */
    public function test_get_document_etag_without_document(): void {
        $this->assertNull(tincanlaunch_get_document_etag(new \TinCan\LRSResponse(false, 'Error', ['status' => 500])));
    }

    /**
     * Data provider for test_save_agentprofile_etag.
     *
     * @return array
     */
    public static function save_agentprofile_etag_provider(): array {
        return [
            'New profile, LRS sends an ETag with the 404 (#256)' => [404, self::ETAG_ON_404, null],
            'New profile, no ETag with the 404' => [404, null, null],
            'Existing profile is updated with its ETag' => [200, '"abc123"', '"abc123"'],
        ];
    }

    /**
     * Saving an agent profile only sends If-Match for a profile that exists.
     *
     * Without an etag option TinCanPHP sends If-None-Match: *, which creates the profile.
     *
     * @dataProvider save_agentprofile_etag_provider
     * @param int $status HTTP status of the GET for the existing profile.
     * @param string|null $etag ETag header the LRS sent with it.
     * @param string|null $expected ETag expected in the save options, or null for none.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('save_agentprofile_etag_provider')]
    public function test_save_agentprofile_etag(int $status, ?string $etag, ?string $expected): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $tincanlaunch = $this->getDataGenerator()->create_module('tincanlaunch', ['course' => $course->id]);
        $this->setUser($user);

        $savedoptions = null;
        $lrs = $this->getMockBuilder(\TinCan\RemoteLRS::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['retrieveAgentProfile', 'saveAgentProfile'])
            ->getMock();
        $lrs->expects($this->once())
            ->method('retrieveAgentProfile')
            ->willReturn(self::document_response($status, $etag));
        $lrs->expects($this->once())
            ->method('saveAgentProfile')
            ->willReturnCallback(function ($agent, $id, $content, $options = []) use (&$savedoptions) {
                $savedoptions = $options;
                return new \TinCan\LRSResponse(true, '', ['status' => 204]);
            });

        $response = tincanlaunch_get_global_parameters_and_save_agentprofile(
            'CMI5LearnerPreferences',
            ['languagePreference' => 'en'],
            $tincanlaunch,
            $lrs
        );

        $this->assertSame(204, $response->httpResponse['status']);
        $this->assertSame('application/json', $savedoptions['contentType']);
        if ($expected === null) {
            $this->assertArrayNotHasKey('etag', $savedoptions);
        } else {
            $this->assertSame($expected, $savedoptions['etag']);
        }
    }
}
