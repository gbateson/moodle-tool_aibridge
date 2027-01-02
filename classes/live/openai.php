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

namespace tool_aibridge\live;

use tool_aibridge\caller;
use tool_aibridge\models;
use tool_aibridge\provider;
use tool_aibridge\request_exception;

/**
 * Live conversations with OpenAI's GPT-Live, by WebRTC.
 * See https://developers.openai.com/api/docs/guides/live-conversations.
 *
 * @package    tool_aibridge
 * @copyright  2027 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class openai extends service {
    /** How long to wait for the second connection to a conversation, in seconds. */
    const TIMEOUT = 10;

    #[\Override]
    public function find_sessionid(array $reply): string {
        $sessionid = caller::extract_by_path($reply, 'session,id');
        return is_string($sessionid) ? $sessionid : '';
    }

    #[\Override]
    public function close(provider $provider, string $sessionid): bool {
        // OpenAI's documentation only says that this request ends telephone calls, but it ends other
        // conversations too (January 2027). In case that changes, there is also a second way.
        $url = rtrim((string) $provider->get_record()->url, '/') . '/' . rawurlencode($sessionid) . '/hangup';
        try {
            caller::post($url, '', $provider->get_apikey(), '{}');
            return true;
        } catch (request_exception $e) {
            if (in_array($e->httpcode, [404, 410])) {
                return true; // It has ended already.
            }
        }
        return $this->send($provider, $sessionid, ['type' => 'session.close'], 'session.closed');
    }

    #[\Override]
    public function instruct(provider $provider, string $sessionid, string $instruction): bool {
        return $this->send($provider, $sessionid, [
            'type' => 'session.instructions.append',
            'event_id' => 'aibridge_' . random_string(10),
            'delegation_id' => null,
            'content' => $instruction,
        ], 'session.instructions.appended');
    }

    #[\Override]
    public function test(provider $provider): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $curl->setHeader(['Authorization: Bearer ' . $provider->get_apikey()]);
        $reply = json_decode((string) $curl->get(
            models::OPENAI_MODELS_URL . rawurlencode((string) $provider->get_record()->model),
            [],
            ['CURLOPT_CONNECTTIMEOUT' => caller::CONNECT_TIMEOUT, 'CURLOPT_TIMEOUT' => 30]
        ), true);
        if (empty($reply['id'])) {
            $error = $reply['error']['message'] ?? (string) $curl->error;
            throw new request_exception(
                caller::hide_key($error, $provider->get_apikey()),
                (int) ($curl->get_info()['http_code'] ?? 0)
            );
        }
    }

    /**
     * Send an event to a conversation through a second connection to it (a "sideband" WebSocket), which is closed
     * straight afterwards. This connection does not use the site's proxy, if it has one.
     *
     * @param provider $provider
     * @param string $sessionid
     * @param array $event
     * @param string $answer the type of event that says that this one was accepted.
     * @return bool true if it was accepted.
     */
    protected function send(provider $provider, string $sessionid, array $event, string $answer): bool {
        $host = $provider->get_host();
        $path = rtrim((string) parse_url((string) $provider->get_record()->url, PHP_URL_PATH), '/');
        $socket = @stream_socket_client("ssl://$host:443", $errno, $error, self::TIMEOUT);
        if (!$socket) {
            return false;
        }
        stream_set_timeout($socket, self::TIMEOUT);
        fwrite($socket, implode("\r\n", [
            "GET $path/" . rawurlencode($sessionid) . '/attach HTTP/1.1',
            "Host: $host",
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Version: 13',
            'Sec-WebSocket-Key: ' . base64_encode(random_bytes(16)),
            'Authorization: Bearer ' . $provider->get_apikey(),
        ]) . "\r\n\r\n");
        $accepted = false;
        if (strpos((string) fgets($socket), ' 101 ') !== false) {
            while (trim((string) fgets($socket)) !== '') {
                continue; // Skip the headers.
            }
            fwrite($socket, self::make_frame(json_encode($event)));
            // Wait for the answer, among the other events.
            $received = '';
            $until = time() + self::TIMEOUT;
            while (!$accepted && time() < $until && !feof($socket)) {
                $received = substr($received, -strlen($answer)) . fread($socket, 8192);
                $accepted = (strpos($received, $answer) !== false);
            }
        }
        fclose($socket);
        return $accepted;
    }

    /**
     * Put a message in a WebSocket text frame. What clients send must be masked.
     *
     * @param string $message
     * @return string
     */
    public static function make_frame(string $message): string {
        $length = strlen($message);
        if ($length < 126) {
            $header = chr(0x80 | $length);
        } else if ($length < 65536) {
            $header = chr(0x80 | 126) . pack('n', $length);
        } else {
            $header = chr(0x80 | 127) . pack('J', $length);
        }
        $mask = random_bytes(4);
        return "\x81" . $header . $mask . ($message ^ str_pad('', $length, $mask));
    }
}
