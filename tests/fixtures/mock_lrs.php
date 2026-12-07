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

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use mod_tincanlaunch\local\lrs\client;
use Psr\Http\Message\RequestInterface;

/**
 * A mock LRS for unit tests: Guzzle's mock handler in place of the network, recording each request.
 *
 * Call start_mock_lrs() before the code under test builds its client, and stop_mock_lrs() in tearDown().
 *
 * @package    mod_tincanlaunch
 * @copyright  2026 David Pesce <david.pesce@exputo.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait mock_lrs {
    /** @var MockHandler The LRS. */
    private $lrs;

    /** @var array[] Each request the LRS received, with its request options. */
    private $requests = [];

    /**
     * Route every LRS client to the mock LRS.
     *
     * @return void
     */
    private function start_mock_lrs(): void {
        $this->lrs = new MockHandler();
        $this->requests = [];
        client::set_test_handler(function (RequestInterface $request, array $options) {
            $this->requests[] = ['request' => $request, 'options' => $options];
            return ($this->lrs)($request, $options);
        });
    }

    /**
     * Put the network back.
     *
     * @return void
     */
    private function stop_mock_lrs(): void {
        client::set_test_handler(null);
    }

    /**
     * Queue the LRS's next answer.
     *
     * @param int $status HTTP status.
     * @param mixed $body The body: a string, or a value to send as JSON.
     * @param array $headers Response headers.
     * @return void
     */
    private function answer(int $status, $body = '', array $headers = []): void {
        if (!is_string($body)) {
            $body = json_encode($body, JSON_UNESCAPED_SLASHES);
            $headers += ['Content-Type' => 'application/json'];
        }
        $this->lrs->append(new Response($status, $headers, $body));
    }

    /**
     * Queue an exception in place of the LRS's next answer, such as a refused connection.
     *
     * @param \Throwable $e The exception.
     * @return void
     */
    private function fail_with(\Throwable $e): void {
        $this->lrs->append($e);
    }

    /**
     * A request the LRS received.
     *
     * @param int $i Index, in the order received.
     * @return RequestInterface
     */
    private function request(int $i): RequestInterface {
        return $this->requests[$i]['request'];
    }

    /**
     * The query parameters of a request the LRS received.
     *
     * @param int $i Index, in the order received.
     * @return array
     */
    private function query(int $i): array {
        parse_str($this->request($i)->getUri()->getQuery(), $query);
        return $query;
    }

    /**
     * The JSON body of a request the LRS received, decoded.
     *
     * @param int $i Index, in the order received.
     * @return mixed
     */
    private function body(int $i) {
        return json_decode((string) $this->request($i)->getBody(), true);
    }
}
