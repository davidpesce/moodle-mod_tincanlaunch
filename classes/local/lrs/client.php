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

use GuzzleHttp\Exception\TransferException;
use Psr\Http\Message\ResponseInterface;

/**
 * A client for the parts of the xAPI the plugin uses: statements, state and agent profiles.
 *
 * Requests go through Moodle's HTTP client (\core\http_client), so the site's proxy settings apply.
 *
 * @package    mod_tincanlaunch
 * @copyright  2026 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class client {
    /** @var int The most pages of a statement query that are fetched. */
    const MAX_STATEMENT_PAGES = 50;

    /** @var callable|null Guzzle handler that replaces the network in unit tests. */
    private static $testhandler = null;

    /** @var string The LRS endpoint, ending in "/". */
    private $endpoint;

    /** @var string The Authorization header for xAPI requests. */
    private $authorization;

    /** @var string The xAPI version sent in X-Experience-API-Version. */
    private $version;

    /** @var \core\http_client The HTTP client. */
    private $http;

    /**
     * Constructor.
     *
     * Moodle's blocked hosts and allowed ports (curlsecurityblockedhosts, curlsecurityallowedport)
     * apply only when $checksecurity is set. An LRS often runs on an internal network or on a port
     * such as 8080, which the default lists block, so the endpoint an administrator sets is trusted,
     * as for core's own admin-configured backends. An endpoint a teacher sets on an activity is not.
     *
     * @param string $endpoint The LRS endpoint.
     * @param string $key The LRS key (Basic auth user name).
     * @param string $secret The LRS secret (Basic auth password).
     * @param string $version The xAPI version.
     * @param bool $checksecurity Apply Moodle's blocked hosts and allowed ports.
     */
    public function __construct(
        string $endpoint,
        string $key,
        string $secret,
        string $version = '1.0.0',
        bool $checksecurity = false
    ) {
        $this->endpoint = rtrim(trim($endpoint), '/') . '/';
        $this->authorization = 'Basic ' . base64_encode($key . ':' . $secret);
        $this->version = $version;
        $this->http = new \core\http_client(self::get_client_settings($checksecurity));
    }

    /**
     * The client for an activity's LRS, from the global settings or the activity's own.
     *
     * @param int $instanceid The tincanlaunch instance id.
     * @return self
     */
    public static function for_instance(int $instanceid): self {
        $settings = tincanlaunch_settings($instanceid);
        return new self(
            $settings['tincanlaunchlrsendpoint'],
            $settings['tincanlaunchlrslogin'],
            $settings['tincanlaunchlrspass'],
            $settings['tincanlaunchlrsversion'],
            !empty($settings['tincanlaunchoverride'])
        );
    }

    /**
     * Replace the network with a Guzzle handler, such as a MockHandler, for unit tests.
     *
     * @param callable|null $handler The handler, or null to use the network again.
     * @return void
     */
    public static function set_test_handler(?callable $handler): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('The LRS test handler can only be set in unit tests.');
        }
        self::$testhandler = $handler;
    }

    /**
     * The \core\http_client settings.
     *
     * @param bool $checksecurity Apply Moodle's blocked hosts and allowed ports.
     * @return array
     */
    private static function get_client_settings(bool $checksecurity): array {
        $settings = [
            'ignoresecurity' => !$checksecurity,
            // Without limits, an unresponsive LRS holds up the launch page or the completion task.
            'connect_timeout' => 10,
            'timeout' => 30,
            // The status is checked by the caller, so an error response is not an exception.
            'http_errors' => false,
            // A redirect means the endpoint is wrong. Guzzle would also turn a PUT or POST into a
            // GET on a 301 or 302, and the LRS would answer the GET with a success.
            'allow_redirects' => false,
        ];
        if (self::$testhandler !== null) {
            $settings['mock'] = self::$testhandler;
        }
        return $settings;
    }

    /**
     * The proxy for a request, from the site's proxy settings.
     *
     * \core\http_client sets up the proxy too, but through Moodle 5.3 it gets two things wrong:
     * - It builds the URL of a proxy that needs a user name and password without ":" and "@"
     *   (MDL-88125), so authenticated proxies fail.
     * - It hands "Proxy bypass hosts" to Guzzle, which matches only exact host names and domain
     *   suffixes, not the IP ranges and *.domain patterns Moodle documents for the setting.
     *
     * So the proxy is set for each request here: the site's proxy, or an empty string (which turns
     * the proxy off) when the host is on the bypass list, as is_proxybypass() decides for \curl.
     *
     * @param string $url The request URL.
     * @return string|null The proxy URL, '' for no proxy, or null when the site has no proxy.
     */
    private static function get_proxy(string $url): ?string {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        if (empty($CFG->proxyhost)) {
            return null;
        }
        if (is_proxybypass($url)) {
            return '';
        }

        $scheme = (($CFG->proxytype ?? '') === 'SOCKS5') ? 'socks5://' : 'http://';
        // As \curl does, credentials are used when both are set.
        $credentials = '';
        if (!empty($CFG->proxyuser) && !empty($CFG->proxypassword)) {
            $credentials = rawurlencode($CFG->proxyuser) . ':' . rawurlencode($CFG->proxypassword) . '@';
        }
        $port = empty($CFG->proxyport) ? '' : ':' . $CFG->proxyport;
        return $scheme . $credentials . $CFG->proxyhost . $port;
    }

    /**
     * Send a request to any URL, with the client's proxy, timeouts and security settings.
     *
     * For the non-xAPI credential services some LRSs offer (Learning Locker, Watershed): no xAPI
     * headers are added, so the caller sets its own Authorization.
     *
     * @param string $method HTTP method.
     * @param string $url The full URL.
     * @param array $options Guzzle request options (headers, body, query).
     * @return response The response, or one with status 0 if the request failed.
     */
    public function request(string $method, string $url, array $options = []): response {
        $proxy = self::get_proxy($url);
        if ($proxy !== null) {
            $options['proxy'] = $proxy;
        }
        try {
            return self::to_response($this->http->request($method, $url, $options));
        } catch (TransferException $e) {
            // A refused connection, a timeout, a rejected certificate or a blocked host: no response.
            $context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];
            return new response(0, $context['error'] ?? $e->getMessage());
        }
    }

    /**
     * Send an xAPI request to the LRS.
     *
     * @param string $method HTTP method.
     * @param string $resource The resource, relative to the endpoint (such as "activities/state").
     * @param array $params Query parameters. Arrays are sent as JSON, booleans as "true" or "false".
     * @param string|null $body Request body (JSON), if any.
     * @param array $headers Extra request headers.
     * @return response
     */
    private function xapi_request(
        string $method,
        string $resource,
        array $params = [],
        ?string $body = null,
        array $headers = []
    ): response {
        $url = $this->endpoint . $resource;
        $query = self::build_query($params);
        if ($query !== '') {
            $url .= '?' . $query;
        }
        return $this->send_xapi($method, $url, $body, $headers);
    }

    /**
     * Send an xAPI request to a full URL, with the xAPI headers.
     *
     * @param string $method HTTP method.
     * @param string $url The full URL.
     * @param string|null $body Request body (JSON), if any.
     * @param array $headers Extra request headers.
     * @return response
     */
    private function send_xapi(string $method, string $url, ?string $body = null, array $headers = []): response {
        $headers['Authorization'] = $this->authorization;
        $headers['X-Experience-API-Version'] = $this->version;
        $options = [];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $options['body'] = $body;
        }
        $options['headers'] = $headers;
        return $this->request($method, $url, $options);
    }

    /**
     * Encode query parameters as the xAPI expects them.
     *
     * @param array $params Parameters. Arrays are sent as JSON, booleans as "true" or "false".
     * @return string
     */
    private static function build_query(array $params): string {
        foreach ($params as $name => $value) {
            if (is_array($value)) {
                $params[$name] = self::encode($value);
            } else if (is_bool($value)) {
                $params[$name] = $value ? 'true' : 'false';
            }
        }
        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Encode a value as JSON, without escaping slashes (IRIs read better, and some LRSs compare them as sent).
     *
     * @param mixed $value The value.
     * @return string
     */
    public static function encode($value): string {
        return json_encode($value, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Turn a PSR-7 response into a response.
     *
     * @param ResponseInterface $psr The response.
     * @return response
     */
    private static function to_response(ResponseInterface $psr): response {
        $headers = [];
        foreach ($psr->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = $values[0] ?? '';
        }
        return new response($psr->getStatusCode(), (string) $psr->getBody(), $headers);
    }

    /**
     * Store a statement.
     *
     * A statement with an id is sent with PUT, so the LRS answers 204 and keeps the id; one without
     * is sent with POST.
     *
     * @param array $statement The statement.
     * @return response
     */
    public function save_statement(array $statement): response {
        if (!empty($statement['id'])) {
            return $this->xapi_request('PUT', 'statements', ['statementId' => $statement['id']], self::encode($statement));
        }
        return $this->xapi_request('POST', 'statements', [], self::encode($statement));
    }

    /**
     * Query statements, following the LRS's "more" links to the last page.
     *
     * @param array $params Statement query parameters (agent, verb, activity, related_activities, format, since).
     * @return response The last page's response, with every page's statements in $content when successful.
     */
    public function get_statements(array $params): response {
        $response = $this->xapi_request('GET', 'statements', $params);
        $statements = [];
        $pages = 0;
        while (true) {
            if (!$response->is_success()) {
                return $response;
            }
            $page = $response->json();
            if (!is_array($page) || !isset($page['statements']) || !is_array($page['statements'])) {
                return new response(0, 'The LRS did not return a statement result.');
            }
            foreach ($page['statements'] as $statement) {
                $statements[] = $statement;
            }
            if (empty($page['more'])) {
                break;
            }
            if (++$pages >= self::MAX_STATEMENT_PAGES) {
                debugging('The LRS returned more than ' . self::MAX_STATEMENT_PAGES
                    . ' pages of statements; the rest were not fetched.', DEBUG_DEVELOPER);
                break;
            }
            $next = is_string($page['more']) ? $this->resolve_more($page['more']) : null;
            if ($next === null) {
                // The LRS credentials go with every request: they are only sent back to the LRS.
                return new response(0, 'The LRS returned a "more" link to another host.');
            }
            $response = $this->send_xapi('GET', $next);
        }
        $response->content = $statements;
        return $response;
    }

    /**
     * The URL of a "more" link, which the xAPI gives relative to the LRS's host.
     *
     * @param string $more The more link.
     * @return string|null The URL, or null if it points anywhere but the LRS's own scheme, host and port.
     */
    private function resolve_more(string $more): ?string {
        $origin = self::origin($this->endpoint);
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $more)) {
            // An absolute link: only to the endpoint's own origin. A relative one cannot leave it.
            return ($origin !== null && self::origin($more) === $origin) ? $more : null;
        }
        if ($origin === null) {
            return null;
        }
        return $origin . '/' . ltrim($more, '/');
    }

    /**
     * The scheme, host and port of an http(s) URL, normalised for comparison.
     *
     * @param string $url The URL.
     * @return string|null "scheme://host:port", or null if it is not an http(s) URL with a host.
     */
    private static function origin(string $url): ?string {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }

    /**
     * Get a state document.
     *
     * @param string $activityid The activity IRI.
     * @param array $agent The agent.
     * @param string $stateid The state id.
     * @return response The document in $body when the status is 200; 404 if there is none.
     */
    public function get_state(string $activityid, array $agent, string $stateid): response {
        return $this->xapi_request('GET', 'activities/state', [
            'activityId' => trim($activityid),
            'agent' => $agent,
            'stateId' => $stateid,
        ]);
    }

    /**
     * Store a state document.
     *
     * @param string $activityid The activity IRI.
     * @param array $agent The agent.
     * @param string $stateid The state id.
     * @param string $content The document (JSON).
     * @param string|null $etag The ETag of the document being replaced, sent as If-Match; null for none.
     * @return response
     */
    public function save_state(
        string $activityid,
        array $agent,
        string $stateid,
        string $content,
        ?string $etag = null
    ): response {
        $headers = ($etag === null) ? [] : ['If-Match' => $etag];
        return $this->xapi_request('PUT', 'activities/state', [
            'activityId' => trim($activityid),
            'agent' => $agent,
            'stateId' => $stateid,
        ], $content, $headers);
    }

    /**
     * Get an agent profile document.
     *
     * @param array $agent The agent.
     * @param string $profileid The profile id.
     * @return response The document in $body when the status is 200; 404 if there is none.
     */
    public function get_agent_profile(array $agent, string $profileid): response {
        return $this->xapi_request('GET', 'agents/profile', ['agent' => $agent, 'profileId' => $profileid]);
    }

    /**
     * Store an agent profile document.
     *
     * The xAPI requires a precondition when writing a profile: If-Match with the ETag of the
     * document being replaced, or If-None-Match: * to create one.
     *
     * @param array $agent The agent.
     * @param string $profileid The profile id.
     * @param string $content The document (JSON).
     * @param string|null $etag The ETag of the document being replaced; null to create it.
     * @return response
     */
    public function save_agent_profile(array $agent, string $profileid, string $content, ?string $etag = null): response {
        $headers = ($etag === null) ? ['If-None-Match' => '*'] : ['If-Match' => $etag];
        return $this->xapi_request(
            'PUT',
            'agents/profile',
            ['agent' => $agent, 'profileId' => $profileid],
            $content,
            $headers
        );
    }
}
