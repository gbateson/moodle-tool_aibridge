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

use tool_aibridge\action\open_live;
use tool_aibridge\manager;
use tool_aibridge\provider;
use tool_aibridge\response;

/**
 * A live conversation between a user and an AI, and the limits on how long users can talk.
 *
 * Providers charge for live conversations by the minute, so each one has a time limit, and so does each user's
 * day, and the whole site's. A plugin ends a conversation with finish(). If it does not, e.g. because the
 * browser was closed, a scheduled task ends it soon after its time limit.
 *
 * The time is measured by the server, not by the browser. While a conversation is open, all of its time limit
 * counts as used, so that a user cannot go over the day's limit in two windows.
 *
 * @package    tool_aibridge
 * @copyright  2027 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class conversation {
    /** The table of conversations. */
    const TABLE = 'tool_aibridge_live';

    /** The service has been asked to open the conversation. */
    const STATUS_OPENING = 'opening';

    /** The user and the AI can talk. */
    const STATUS_OPEN = 'open';

    /** The service could not be told to end the conversation, so it will be told again. */
    const STATUS_ENDING = 'ending';

    /** The conversation has ended. */
    const STATUS_ENDED = 'ended';

    /** How long a conversation lasts, in seconds, if neither the site nor the plugin says. */
    const DEFAULT_SECONDS = 180;

    /** How long each user can talk in a day, in seconds, if the site does not say. */
    const DEFAULT_USER_SECONDS = 600;

    /** The shortest conversation, in seconds. If a user has less time than this, no conversation is opened. */
    const MIN_SECONDS = 30;

    /** The longest conversation, in seconds, whatever the site's limits are. */
    const MAX_SECONDS = 1800;

    /** How much longer than its limit a conversation can last before the scheduled task ends it, in seconds. */
    const GRACE = 15;

    /** After this time, in seconds, services have ended the conversation themselves (GPT-Live: 2 hours). */
    const GIVE_UP = 7200;

    /** @var \stdClass the record of the conversation. */
    protected $record;

    /**
     * Create a conversation from its record.
     *
     * @param \stdClass $record
     */
    protected function __construct(\stdClass $record) {
        $this->record = $record;
    }

    /**
     * Get a user's conversation.
     *
     * @param int $id
     * @param int $userid
     * @return conversation
     * @throws \dml_exception if the user has no such conversation.
     */
    public static function get(int $id, int $userid): conversation {
        global $DB;
        return new conversation($DB->get_record(self::TABLE, ['id' => $id, 'userid' => $userid], '*', MUST_EXIST));
    }

    /**
     * Get the provider that a user would talk with in a context. The browser needs to know its service
     * before it asks to open a conversation.
     *
     * @param \context $context
     * @param int $userid
     * @param int $providerid one provider to use, or 0 for any.
     * @return provider|null
     */
    public static function get_provider(\context $context, int $userid, int $providerid = 0): ?provider {
        if (!manager::is_enabled() || !manager::is_external_allowed()) {
            return null;
        }
        foreach (provider::get_available($context, [provider::CAPABILITY_LIVE], $userid) as $id => $provider) {
            if ((!$providerid || $providerid == $id) && service::create($provider)) {
                return $provider;
            }
        }
        return null;
    }

    /**
     * Open a conversation.
     *
     * If it succeeds, the content of the response is what the browser needs to connect to the conversation,
     * and get_conversationid() and get_seconds() give its id, and how long it can last.
     *
     * A user has one conversation at a time, so any other is ended.
     *
     * @param open_live $action
     * @param int $seconds how long the conversation should last at most, or 0 for the site's usual limit.
     * @param int $providerid one provider to use, or 0 for any.
     * @return response
     */
    public static function open(open_live $action, int $seconds = 0, int $providerid = 0): response {
        global $DB;
        $userid = $action->get_userid();
        $provider = self::get_provider($action->get_context(), $userid, $providerid);
        if (!$provider) {
            return response::failure(manager::is_enabled() ? 'noproviders' : 'disabled');
        }
        foreach ($DB->get_records(self::TABLE, ['userid' => $userid, 'status' => self::STATUS_OPEN]) as $record) {
            (new conversation($record))->finish();
        }

        // Reserve the time, one user after another, so that together they cannot go over the site's limit.
        $lock = \core\lock\lock_config::get_lock_factory('tool_aibridge_live')->get_lock('reserve', 20);
        if (!$lock) {
            return response::failure('livebusy');
        }
        try {
            [$left, $errorcode] = self::get_seconds_left($userid, $provider);
            if ($left < self::MIN_SECONDS) {
                return response::failure($errorcode);
            }
            $seconds = max(self::MIN_SECONDS, $seconds > 0 ? $seconds : self::get_default_seconds());
            $record = (object) [
                'userid' => $userid,
                'contextid' => $action->get_contextid(),
                'component' => \core_text::substr($action->get_component(), 0, 100),
                'providerid' => $provider->get_id(),
                'status' => self::STATUS_OPENING,
                'timelimit' => min($seconds, $left, self::MAX_SECONDS),
                'timecreated' => time(),
            ];
            $record->id = $DB->insert_record(self::TABLE, $record);
        } finally {
            $lock->release();
        }

        $action->set_reserved();
        $response = manager::process($action, $provider->get_id());
        if (!$response->get_success()) {
            $DB->delete_records(self::TABLE, ['id' => $record->id]);
            return $response;
        }
        $record->logid = $response->get_logid();
        $record->sessionid = $action->get_sessionid();
        $record->status = self::STATUS_OPEN;
        $record->timestarted = time();
        $DB->update_record(self::TABLE, $record);
        return $response->set_conversation((int) $record->id, (int) $record->timelimit);
    }

    /**
     * Get the conversation's id.
     *
     * @return int
     */
    public function get_id(): int {
        return (int) $this->record->id;
    }

    /**
     * Get the conversation's status: see the STATUS constants.
     *
     * @return string
     */
    public function get_status(): string {
        return (string) $this->record->status;
    }

    /**
     * Get how long the conversation lasted, or how long it has lasted so far.
     *
     * @return int seconds.
     */
    public function get_seconds(): int {
        if ($this->record->status === self::STATUS_OPEN) {
            return max(0, time() - (int) $this->record->timestarted);
        }
        return (int) $this->record->seconds;
    }

    /**
     * End the conversation. It does not matter if it has ended already, e.g. because the browser ended it.
     *
     * @return bool true if it has ended, or false if the service could not be told. Then the scheduled task tells it.
     */
    public function finish(): bool {
        global $DB;
        if ($this->record->status === self::STATUS_ENDED) {
            return true;
        }
        $now = time();
        if ($this->record->status === self::STATUS_OPEN) {
            // If the task was late, the user was not talking all that time, as the browser stops at the limit.
            $this->record->seconds = min($this->get_seconds(), $this->record->timelimit + self::GRACE);
            $this->record->timeended = $now;
        }
        $ended = false;
        if ((string) $this->record->sessionid === '' || $this->record->timecreated < $now - self::GIVE_UP) {
            $ended = true;
        } else if ($provider = $this->find_provider()) {
            $ended = service::create($provider)->close($provider, $this->record->sessionid);
        }
        $this->record->status = $ended ? self::STATUS_ENDED : self::STATUS_ENDING;
        $DB->update_record(self::TABLE, $this->record);
        return $ended;
    }

    /**
     * Tell the AI to bring the conversation to an end, e.g. half a minute before its time limit. This is done once.
     *
     * The request takes a second or two, so plugins should call \core\session\manager::write_close() first.
     *
     * @param string $instruction what to tell the AI, or '' for the usual instruction.
     * @return bool true if the AI was told.
     */
    public function wrap_up(string $instruction = ''): bool {
        global $DB;
        if ($this->record->status !== self::STATUS_OPEN || $this->record->wrappedup) {
            return false;
        }
        $provider = $this->find_provider();
        if (!$provider) {
            return false;
        }
        $this->record->wrappedup = 1;
        $DB->set_field(self::TABLE, 'wrappedup', 1, ['id' => $this->record->id]);
        if ($instruction === '') {
            $instruction = 'The conversation ends in less than half a minute. Let the user finish speaking. Then, in your next ' .
                'turn, do not ask anything more: reply in one short sentence, and say a short, friendly goodbye that fits ' .
                'the situation. Do not say that the time is up.';
        }
        return service::create($provider)->instruct($provider, $this->record->sessionid, $instruction);
    }

    /**
     * Find the conversation's provider, unless it has been deleted or changed to another service.
     *
     * @return provider|null
     */
    protected function find_provider(): ?provider {
        global $DB;
        $record = $DB->get_record(provider::TABLE, ['id' => $this->record->providerid]);
        $provider = $record ? new provider($record) : null;
        return ($provider && service::create($provider)) ? $provider : null;
    }

    /**
     * End the conversations that have lasted longer than their time limit, or that could not be ended before.
     *
     * @return int how many were ended.
     */
    public static function finish_overdue(): int {
        global $DB;
        $count = 0;
        $now = time();
        $select = 'status = :ending OR (status = :open AND timestarted + timelimit < :limit) OR (status = :opening AND ' .
            'timecreated < :before)';
        $records = $DB->get_records_select(self::TABLE, $select, [
            'ending' => self::STATUS_ENDING,
            'open' => self::STATUS_OPEN,
            'limit' => $now - self::GRACE,
            // The request to open it was interrupted, so nobody is connected to it.
            'opening' => self::STATUS_OPENING,
            'before' => $now - 2 * \tool_aibridge\caller::REQUEST_TIMEOUT,
        ], 'id');
        foreach ($records as $record) {
            if ((new conversation($record))->finish()) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Delete old records.
     *
     * @param int $before
     */
    public static function cleanup(int $before): void {
        global $DB;
        // Today's are needed for the limits.
        $DB->delete_records_select(self::TABLE, 'status = :ended AND timecreated < :before', [
            'ended' => self::STATUS_ENDED,
            'before' => min($before, self::get_day_start()),
        ]);
    }

    /**
     * Get how long a conversation lasts if the plugin does not say.
     *
     * @return int seconds.
     */
    public static function get_default_seconds(): int {
        $seconds = (int) get_config('tool_aibridge', 'liveseconds');
        return ($seconds > 0) ? min($seconds, self::MAX_SECONDS) : self::DEFAULT_SECONDS;
    }

    /**
     * Get how long a user can still talk today.
     *
     * As with the rate limits, a user's own limit does not apply to the owner of the provider, who pays for it.
     *
     * @param int $userid
     * @param provider $provider
     * @return array [int seconds, string the error code if there is not enough time]. PHP_INT_MAX means no limit.
     */
    public static function get_seconds_left(int $userid, provider $provider): array {
        $left = PHP_INT_MAX;
        $errorcode = '';
        $limit = get_config('tool_aibridge', 'liveuserseconds');
        $limit = ($limit === false) ? self::DEFAULT_USER_SECONDS : (int) $limit;
        if ($limit > 0 && $provider->get_record()->ownerid != $userid) {
            $left = max(0, $limit - self::get_seconds_today($userid));
            $errorcode = 'liveuserlimit';
        }
        $limit = (int) get_config('tool_aibridge', 'livesiteseconds');
        if ($limit > 0) {
            $siteleft = max(0, $limit - self::get_seconds_today());
            if ($siteleft < $left) {
                $left = $siteleft;
                $errorcode = 'livesitelimit';
            }
        }
        return [$left, $errorcode];
    }

    /**
     * Get how long a user, or everyone, has talked today. The time reserved for open conversations is included.
     *
     * @param int $userid or 0 for everyone.
     * @return int seconds.
     */
    public static function get_seconds_today(int $userid = 0): int {
        global $DB;
        $params = ['opening' => self::STATUS_OPENING, 'open' => self::STATUS_OPEN, 'since' => self::get_day_start()];
        $sql = 'SELECT SUM(CASE WHEN status = :opening OR status = :open THEN timelimit ELSE seconds END)
                  FROM {' . self::TABLE . '}
                 WHERE timecreated >= :since';
        if ($userid) {
            $sql .= ' AND userid = :userid';
            $params['userid'] = $userid;
        }
        return (int) $DB->get_field_sql($sql, $params);
    }

    /**
     * Get when today started, in the site's time zone, so that users cannot start a new day by changing theirs.
     *
     * @return int
     */
    protected static function get_day_start(): int {
        return (new \DateTime('today', \core_date::get_server_timezone_object()))->getTimestamp();
    }
}
