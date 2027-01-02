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

namespace tool_aibridge\action;

use tool_aibridge\caller;
use tool_aibridge\live\service;
use tool_aibridge\provider;
use tool_aibridge\response;

/**
 * Open a live conversation, in which the user talks with the AI.
 *
 * Request template tokens: {{INSTRUCTIONS}}, {{GREETING}}, {{OFFER}}, {{VOICE}}, and any token set with set_token().
 * The provider's return path leads to what the browser needs to connect to the conversation.
 *
 * This action is not sent with manager::process(), but with \tool_aibridge\live\conversation::open(), which
 * limits how long users talk.
 *
 * @package    tool_aibridge
 * @copyright  2027 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class open_live extends base {
    /** @var string what the AI should do in the conversation. */
    protected $instructions;

    /** @var string how the AI should begin. */
    protected $greeting;

    /** @var string how the browser can be reached, e.g. a WebRTC offer (SDP). */
    protected $offer;

    /** @var string the voice, or '' for the provider's default. */
    protected $voice;

    /** @var bool whether time has been reserved for the conversation. */
    protected $reserved = false;

    /** @var string the service's id for the conversation, once it is open. */
    protected $sessionid = '';

    /**
     * Create the action.
     *
     * @param int $contextid where the request is made.
     * @param int $userid who makes the request.
     * @param string $instructions what the AI should do in the conversation.
     * @param string $greeting how the AI should begin.
     * @param string $offer how the browser can be reached, e.g. a WebRTC offer (SDP).
     * @param string $voice the voice, or '' for the provider's default.
     */
    public function __construct(
        int $contextid,
        int $userid,
        string $instructions,
        string $greeting,
        string $offer,
        string $voice = ''
    ) {
        parent::__construct($contextid, $userid);
        $this->instructions = trim($instructions);
        $this->greeting = trim($greeting);
        $this->offer = $offer;
        $this->voice = trim($voice);
    }

    /**
     * Say that time has been reserved for the conversation.
     */
    public function set_reserved(): void {
        $this->reserved = true;
    }

    /**
     * Get the service's id for the conversation, once it is open. The browser does not need it.
     *
     * @return string
     */
    public function get_sessionid(): string {
        return $this->sessionid;
    }

    #[\Override]
    public function get_capabilities(): array {
        return [provider::CAPABILITY_LIVE];
    }

    #[\Override]
    public function validate(): void {
        if (!$this->reserved) {
            throw new \coding_exception('Live conversations are opened with \tool_aibridge\live\conversation::open()');
        }
        if ($this->instructions === '' || trim($this->offer) === '') {
            throw new \moodle_exception('errorliveempty', 'tool_aibridge');
        }
    }

    #[\Override]
    public function get_tokens(provider $provider): array {
        if (!service::create($provider)) {
            // The bridge could not end the conversation, so do not open it.
            throw new \moodle_exception('errorliveservice', 'tool_aibridge', '', $provider->get_host());
        }
        $tokens = array_merge($this->tokens, [
            'INSTRUCTIONS' => $this->instructions,
            'GREETING' => $this->greeting,
            'OFFER' => $this->offer,
        ]);
        if ($this->voice !== '') {
            $tokens['VOICE'] = $this->voice;
        }
        return $tokens;
    }

    #[\Override]
    public function parse_reply(string $reply, array $info, provider $provider): response {
        $record = $provider->get_record();
        $decoded = json_decode($reply, true);
        if (!is_array($decoded)) {
            throw new \moodle_exception('errorreplynotjson', 'tool_aibridge', '', $record->name);
        }
        $service = service::create($provider);
        $this->sessionid = $service->find_sessionid($decoded);
        $answer = caller::extract_by_path($decoded, $record->returnpath);
        if ($this->sessionid === '' || !is_string($answer) || $answer === '') {
            throw new \moodle_exception('errorlivereply', 'tool_aibridge', '', $record->name);
        }
        return response::success(response::ROUTE_EXTERNAL, $provider->get_id(), $provider->get_name(), (string) $record->model)
                ->set_content($answer);
    }

    #[\Override]
    public function get_prompt_for_log(): string {
        return trim($this->instructions . "\n\n" . $this->greeting);
    }

    #[\Override]
    public function get_reply_for_log(response $response): string {
        // The reply only says how to connect, but the provider may ask for the id if something goes wrong.
        return $this->sessionid;
    }
}
