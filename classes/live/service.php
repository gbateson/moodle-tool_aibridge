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

use tool_aibridge\provider;

/**
 * A service for live conversations, in which a user talks with an AI, e.g. OpenAI's GPT-Live.
 *
 * The sound goes directly between the user's browser and the service. The bridge opens the conversation, with
 * the secret API key, and passes the service's answer to the browser. It can also end the conversation, so that
 * it never lasts much longer than its time limit, whatever the browser does.
 *
 * What the browser sends and receives depends on the service, so a plugin needs some JavaScript for each service
 * that it supports: see get_name().
 *
 * @package    tool_aibridge
 * @copyright  2027 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class service {
    /** @var string[] the host of each service's API => the class. */
    protected static $services = [
        'api.openai.com' => openai::class,
    ];

    /**
     * Get the service that a provider uses.
     *
     * @param provider $provider
     * @return service|null or null if the bridge does not know the service.
     */
    public static function create(provider $provider): ?service {
        $class = self::$services[$provider->get_host()] ?? null;
        return $class ? new $class() : null;
    }

    /**
     * Add a service, or replace one, e.g. in a test.
     *
     * @param string $host the host of its API.
     * @param string $class
     */
    public static function register(string $host, string $class): void {
        self::$services[$host] = $class;
    }

    /**
     * Get the name of the service, so that the browser knows how to connect to it.
     *
     * @return string e.g. "openai".
     */
    public function get_name(): string {
        $parts = explode('\\', get_class($this));
        return end($parts);
    }

    /**
     * Find the service's id for the conversation in its reply to the request that opens it.
     *
     * @param array $reply
     * @return string '' if there is none.
     */
    abstract public function find_sessionid(array $reply): string;

    /**
     * End a conversation.
     *
     * @param provider $provider
     * @param string $sessionid
     * @return bool true if it has ended, now or before.
     */
    abstract public function close(provider $provider, string $sessionid): bool;

    /**
     * Give the AI a new instruction during a conversation, e.g. to say goodbye.
     *
     * @param provider $provider
     * @param string $sessionid
     * @param string $instruction
     * @return bool true if the service accepted it.
     */
    abstract public function instruct(provider $provider, string $sessionid, string $instruction): bool;

    /**
     * Check a provider's model and API key, without paying for a conversation.
     *
     * @param provider $provider
     * @throws \moodle_exception if they do not work.
     */
    abstract public function test(provider $provider): void;
}
