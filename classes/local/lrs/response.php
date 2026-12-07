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

/**
 * A response from the LRS, or from a request that never reached it.
 *
 * @package    mod_tincanlaunch
 * @copyright  2026 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class response {
    /** @var int HTTP status, or 0 when the request failed before a response (refused connection, timeout, TLS). */
    public $status;

    /** @var string Response body, or the transport error when $status is 0. */
    public $body;

    /** @var mixed Decoded payload: the statements of a statement query, otherwise null. */
    public $content;

    /** @var array Response headers, keyed by lower-case name, first value only. */
    private $headers;

    /**
     * Constructor.
     *
     * @param int $status HTTP status, or 0 for a transport failure.
     * @param string $body Response body, or the transport error.
     * @param array $headers Response headers, keyed by lower-case name.
     * @param mixed $content Decoded payload, if any.
     */
    public function __construct(int $status, string $body = '', array $headers = [], $content = null) {
        $this->status = $status;
        $this->body = $body;
        $this->headers = $headers;
        $this->content = $content;
    }

    /**
     * Did the LRS answer with a 2xx status?
     *
     * @return bool
     */
    public function is_success(): bool {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * A response header.
     *
     * @param string $name Header name, in any case.
     * @return string|null The first value, or null if the header was not sent.
     */
    public function get_header(string $name): ?string {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * The ETag of a document the LRS returned, for use in a following If-Match header.
     *
     * Only a document the LRS actually returned (HTTP 200) has an ETag worth sending back. Some
     * LRSs (Yet Analytics SQL LRS among them) send an ETag with a 404 too, and an If-Match on a
     * document that does not exist fails with 412 Precondition Failed (#256).
     *
     * @return string|null The ETag, or null if there is no document.
     */
    public function get_etag(): ?string {
        if ($this->status !== 200) {
            return null;
        }
        $etag = $this->get_header('etag');
        return ($etag === null || $etag === '') ? null : $etag;
    }

    /**
     * The body decoded as JSON.
     *
     * @param bool $associative Decode objects as arrays (true) or stdClass (false).
     * @return mixed The decoded value, or null if the body is not JSON.
     */
    public function json(bool $associative = true) {
        return json_decode($this->body, $associative);
    }
}
