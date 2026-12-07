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

namespace mod_tincanlaunch\local\lrs;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/tincanlaunch/lib.php');
require_once($CFG->dirroot . '/mod/tincanlaunch/tests/fixtures/mock_lrs.php');

/**
 * Unit tests for the LRS client.
 *
 * @package    mod_tincanlaunch
 * @copyright  2026 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \mod_tincanlaunch\local\lrs\client
 * @covers \mod_tincanlaunch\local\lrs\response
 */
final class client_test extends \advanced_testcase {
    use \mod_tincanlaunch\mock_lrs;

    /** @var array The agent used in requests. */
    private const AGENT = ['objectType' => 'Agent', 'name' => 'Ann', 'mbox' => 'mailto:ann@example.com'];

    /**
     * Route the client to the mock LRS.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->start_mock_lrs();
    }

    /**
     * Put the network back.
     */
    protected function tearDown(): void {
        $this->stop_mock_lrs();
        parent::tearDown();
    }

    /**
     * A client for the mock LRS.
     *
     * @param string $endpoint The endpoint.
     * @return client
     */
    private function client(string $endpoint = 'https://lrs.example.com/xapi/'): client {
        return new client($endpoint, 'key', 'secret', '1.0.0');
    }

    /**
     * Every xAPI request carries Basic auth and the xAPI version, and the endpoint gets its "/".
     */
    public function test_xapi_headers(): void {
        $this->answer(404);
        $this->client('https://lrs.example.com/xapi')->get_state('https://example.com/a', self::AGENT, 's');

        $request = $this->request(0);
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://lrs.example.com/xapi/activities/state', (string) $request->getUri()->withQuery(''));
        $this->assertSame('Basic ' . base64_encode('key:secret'), $request->getHeaderLine('Authorization'));
        $this->assertSame('1.0.0', $request->getHeaderLine('X-Experience-API-Version'));
        $this->assertSame([
            'activityId' => 'https://example.com/a',
            'agent' => json_encode(self::AGENT, JSON_UNESCAPED_SLASHES),
            'stateId' => 's',
        ], $this->query(0));
    }

    /**
     * A statement with an id is PUT under its id; one without is POSTed.
     */
    public function test_save_statement(): void {
        $this->answer(204);
        $this->answer(200, ['11111111-1111-4111-8111-111111111111']);
        $client = $this->client();

        $statement = ['id' => '22222222-2222-4222-8222-222222222222', 'actor' => self::AGENT,
            'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/launched'], 'object' => ['id' => 'https://example.com/a']];
        $this->assertSame(204, $client->save_statement($statement)->status);
        unset($statement['id']);
        $this->assertSame(200, $client->save_statement($statement)->status);

        $this->assertSame('PUT', $this->request(0)->getMethod());
        $this->assertSame(['statementId' => '22222222-2222-4222-8222-222222222222'], $this->query(0));
        $this->assertSame('application/json', $this->request(0)->getHeaderLine('Content-Type'));
        $this->assertSame('22222222-2222-4222-8222-222222222222', $this->body(0)['id']);
        $this->assertStringContainsString('"https://example.com/a"', (string) $this->request(0)->getBody());
        $this->assertSame('POST', $this->request(1)->getMethod());
        $this->assertSame([], $this->query(1));
    }

    /**
     * A statement query follows "more" links, relative or absolute, and returns every page's statements.
     */
    public function test_get_statements_pages(): void {
        $this->answer(200, ['statements' => [['id' => 's1']], 'more' => '/xapi/statements?more=p2']);
        $this->answer(200, ['statements' => [['id' => 's2'], ['id' => 's3']],
            'more' => 'https://lrs.example.com:8443/xapi/statements?more=p3']);
        $this->answer(200, ['statements' => [], 'more' => '']);

        $response = $this->client('https://lrs.example.com:8443/xapi/')->get_statements([
            'agent' => self::AGENT,
            'verb' => 'http://adlnet.gov/expapi/verbs/completed',
            'related_activities' => false,
        ]);

        $this->assertTrue($response->is_success());
        $this->assertSame(['s1', 's2', 's3'], array_column($response->content, 'id'));
        $this->assertSame('false', $this->query(0)['related_activities']);
        $this->assertSame('http://adlnet.gov/expapi/verbs/completed', $this->query(0)['verb']);
        $this->assertSame(self::AGENT, json_decode($this->query(0)['agent'], true));
        $this->assertSame('https://lrs.example.com:8443/xapi/statements?more=p2', (string) $this->request(1)->getUri());
        $this->assertSame('https://lrs.example.com:8443/xapi/statements?more=p3', (string) $this->request(2)->getUri());
        $this->assertSame('1.0.0', $this->request(1)->getHeaderLine('X-Experience-API-Version'));
    }

    /**
     * A failed page fails the whole query, and so does a 200 that is not a statement result.
     */
    public function test_get_statements_failure(): void {
        $this->answer(200, ['statements' => [['id' => 's1']], 'more' => '/xapi/statements?more=p2']);
        $this->answer(503, 'Unavailable');
        $response = $this->client()->get_statements([]);
        $this->assertFalse($response->is_success());
        $this->assertSame(503, $response->status);
        $this->assertNull($response->content);

        $this->answer(200, '<html>Login</html>');
        $response = $this->client()->get_statements([]);
        $this->assertFalse($response->is_success());
        $this->assertSame(0, $response->status);
    }

    /**
     * Data provider for test_get_statements_more_elsewhere.
     *
     * @return array
     */
    public static function more_elsewhere_provider(): array {
        return [
            'Another host' => ['https://attacker.example.net/xapi/statements?more=p2'],
            'Another port' => ['https://lrs.example.com:9443/xapi/statements?more=p2'],
            'Plain http' => ['http://lrs.example.com:8443/xapi/statements?more=p2'],
            'User info' => ['https://user@lrs.example.com:8443/xapi/statements?more=p2'],
            'Another scheme' => ['file:///etc/passwd'],
        ];
    }

    /**
     * A "more" link anywhere but the LRS is not followed: the request would carry the LRS credentials.
     *
     * @dataProvider more_elsewhere_provider
     * @param string $more The more link.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('more_elsewhere_provider')]
    public function test_get_statements_more_elsewhere(string $more): void {
        $this->answer(200, ['statements' => [['id' => 's1']], 'more' => $more]);
        $response = $this->client('https://lrs.example.com:8443/xapi/')->get_statements([]);
        $this->assertFalse($response->is_success());
        $this->assertSame(0, $response->status);
        $this->assertCount(1, $this->requests);
    }

    /**
     * The default port of the scheme is the same origin as no port.
     */
    public function test_get_statements_more_default_port(): void {
        $this->answer(200, ['statements' => [['id' => 's1']], 'more' => 'HTTPS://LRS.example.com:443/xapi/statements?more=p2']);
        $this->answer(200, ['statements' => [['id' => 's2']]]);
        $response = $this->client('https://lrs.example.com/xapi/')->get_statements([]);
        $this->assertTrue($response->is_success());
        $this->assertSame(['s1', 's2'], array_column($response->content, 'id'));
    }

    /**
     * A statement query stops after MAX_STATEMENT_PAGES pages, keeping what it fetched.
     */
    public function test_get_statements_page_cap(): void {
        for ($i = 1; $i <= client::MAX_STATEMENT_PAGES + 1; $i++) {
            $this->answer(200, ['statements' => [['id' => 's' . $i]], 'more' => '/xapi/statements?more=p' . ($i + 1)]);
        }
        $response = $this->client()->get_statements([]);
        $this->assertDebuggingCalled();
        $this->assertTrue($response->is_success());
        $this->assertCount(client::MAX_STATEMENT_PAGES, $response->content);
        $this->assertCount(client::MAX_STATEMENT_PAGES, $this->requests);
    }

    /**
     * Data provider for test_get_etag.
     *
     * @return array
     */
    public static function get_etag_provider(): array {
        return [
            'Existing document' => [200, '"abc"', '"abc"'],
            'Missing document, LRS sends an ETag (SQL LRS, #256)' => [404, '"5ba93c9d"', null],
            'Missing document, no ETag' => [404, null, null],
            'Existing document without an ETag' => [200, null, null],
            'Server error' => [500, '"abc"', null],
        ];
    }

    /**
     * Only a document the LRS returned has an ETag.
     *
     * @dataProvider get_etag_provider
     * @param int $status HTTP status of the GET.
     * @param string|null $etag ETag header the LRS sent.
     * @param string|null $expected The expected ETag.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('get_etag_provider')]
    public function test_get_etag(int $status, ?string $etag, ?string $expected): void {
        $this->answer($status, '', $etag === null ? [] : ['ETag' => $etag]);
        $this->assertSame($expected, $this->client()->get_agent_profile(self::AGENT, 'p')->get_etag());
    }

    /**
     * A state document is written with If-Match only when replacing a known version.
     */
    public function test_save_state_precondition(): void {
        $this->answer(204);
        $this->answer(204);
        $client = $this->client();
        $client->save_state('https://example.com/a', self::AGENT, 's', '{"a":1}');
        $client->save_state('https://example.com/a', self::AGENT, 's', '{"a":2}', '"abc"');

        $this->assertSame('PUT', $this->request(0)->getMethod());
        $this->assertFalse($this->request(0)->hasHeader('If-Match'));
        $this->assertFalse($this->request(0)->hasHeader('If-None-Match'));
        $this->assertSame(['a' => 1], $this->body(0));
        $this->assertSame('"abc"', $this->request(1)->getHeaderLine('If-Match'));
    }

    /**
     * An agent profile is created with If-None-Match: * and replaced with If-Match.
     */
    public function test_save_agent_profile_precondition(): void {
        $this->answer(204);
        $this->answer(204);
        $client = $this->client();
        $client->save_agent_profile(self::AGENT, 'p', '{}');
        $client->save_agent_profile(self::AGENT, 'p', '{}', '"abc"');

        $this->assertSame('/xapi/agents/profile', $this->request(0)->getUri()->getPath());
        $this->assertSame('*', $this->request(0)->getHeaderLine('If-None-Match'));
        $this->assertFalse($this->request(0)->hasHeader('If-Match'));
        $this->assertSame('"abc"', $this->request(1)->getHeaderLine('If-Match'));
        $this->assertFalse($this->request(1)->hasHeader('If-None-Match'));
    }

    /**
     * A request that gets no response comes back with status 0 and the error, not an exception.
     */
    public function test_transport_failure(): void {
        $this->fail_with(new \GuzzleHttp\Exception\ConnectException(
            'Connection refused',
            new \GuzzleHttp\Psr7\Request('GET', 'https://lrs.example.com/xapi/activities/state')
        ));
        $response = $this->client()->get_state('https://example.com/a', self::AGENT, 's');
        $this->assertSame(0, $response->status);
        $this->assertFalse($response->is_success());
        $this->assertNull($response->get_etag());
        $this->assertStringContainsString('Connection refused', $response->body);
    }

    /**
     * A redirect is reported, not followed.
     */
    public function test_redirect_not_followed(): void {
        $this->answer(302, '', ['Location' => 'https://elsewhere.example.com/']);
        $response = $this->client()->save_statement(['id' => 'x']);
        $this->assertSame(302, $response->status);
        $this->assertCount(1, $this->requests);
    }

    /**
     * request() sends only the caller's headers, for non-xAPI credential services.
     */
    public function test_request_without_xapi_headers(): void {
        $this->answer(200, ['key' => 'k']);
        $response = $this->client()->request('POST', 'https://watershed.example.com/api/sessions', [
            'headers' => ['Authorization' => 'Basic d2w6d3A='],
            'body' => '{}',
        ]);
        $this->assertSame(['key' => 'k'], $response->json());
        $this->assertSame('Basic d2w6d3A=', $this->request(0)->getHeaderLine('Authorization'));
        $this->assertFalse($this->request(0)->hasHeader('X-Experience-API-Version'));
    }

    /**
     * The site's proxy is used, except for hosts on the bypass list.
     */
    public function test_proxy(): void {
        global $CFG;
        $CFG->proxyhost = 'proxy.example.com';
        $CFG->proxyport = '3128';
        $CFG->proxyuser = 'user';
        $CFG->proxypassword = 'p@ss';
        // Moodle splits the list on commas without trimming, as is_proxybypass() does for \curl.
        $CFG->proxybypass = 'localhost,127.0.0.1,internal.example.com';

        $this->answer(404);
        $this->answer(404);
        $this->client()->get_state('https://example.com/a', self::AGENT, 's');
        $this->client('https://internal.example.com/xapi/')->get_state('https://example.com/a', self::AGENT, 's');

        $this->assertSame('http://user:p%40ss@proxy.example.com:3128', $this->requests[0]['options']['proxy']);
        $this->assertSame('', $this->requests[1]['options']['proxy']);
    }

    /**
     * Moodle's blocked hosts apply to an activity's own LRS, not to the site's.
     */
    public function test_security_check(): void {
        set_config('curlsecurityblockedhosts', 'lrs.internal.example.com');

        $this->answer(404);
        $sitelrs = new client('https://lrs.internal.example.com/xapi/', 'key', 'secret', '1.0.0', false);
        $this->assertSame(404, $sitelrs->get_state('https://example.com/a', self::AGENT, 's')->status);

        $activitylrs = new client('https://lrs.internal.example.com/xapi/', 'key', 'secret', '1.0.0', true);
        $response = $activitylrs->get_state('https://example.com/a', self::AGENT, 's');
        // Core reports the blocked URL through debugging() on some branches.
        $this->resetDebugging();
        $this->assertSame(0, $response->status);
        $this->assertCount(1, $this->requests);
    }

    /**
     * An activity's client checks Moodle's blocked hosts only when the activity has its own LRS.
     */
    public function test_for_instance_security(): void {
        $course = $this->getDataGenerator()->create_course();
        set_config('tincanlaunchlrsendpoint', 'https://lrs.example.com/endpoint/', 'tincanlaunch');
        set_config('tincanlaunchlrslogin', 'key', 'tincanlaunch');
        set_config('tincanlaunchlrspass', 'secret', 'tincanlaunch');
        $global = $this->getDataGenerator()->create_module('tincanlaunch', ['course' => $course->id]);
        set_config('curlsecurityblockedhosts', 'lrs.example.com');

        tincanlaunch_reset_settings_cache();
        $this->answer(404);
        $this->assertSame(404, client::for_instance($global->id)->get_agent_profile(self::AGENT, 'p')->status);

        tincanlaunch_reset_settings_cache();
        $own = $this->getDataGenerator()->create_module('tincanlaunch', [
            'course' => $course->id,
            'overridedefaults' => 1,
            'tincanlaunchlrsendpoint' => 'https://lrs.example.com/endpoint/',
            'tincanlaunchlrsauthentication' => 1,
            'tincanlaunchlrslogin' => 'k',
            'tincanlaunchlrspass' => 's',
            'tincanlaunchlrsduration' => 9000,
        ]);
        tincanlaunch_reset_settings_cache();
        $this->assertSame(0, client::for_instance($own->id)->get_agent_profile(self::AGENT, 'p')->status);
        $this->resetDebugging();
        $this->assertCount(1, $this->requests);
    }
}
