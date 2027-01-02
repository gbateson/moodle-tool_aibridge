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

namespace tool_aibridge;

use tool_aibridge\action\open_live;
use tool_aibridge\fixtures\live_service;
use tool_aibridge\live\conversation;
use tool_aibridge\live\openai;
use tool_aibridge\live\service;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_aibridge\live\conversation::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_aibridge\live\service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_aibridge\live\openai::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_aibridge\action\open_live::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_aibridge\task\finish_conversations::class)]
/**
 * Tests for live conversations, and the limits on how long users can talk.
 *
 * @package    tool_aibridge
 * @category   test
 * @copyright  2027 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_aibridge\live\conversation
 * @covers     \tool_aibridge\live\service
 * @covers     \tool_aibridge\live\openai
 * @covers     \tool_aibridge\action\open_live
 * @covers     \tool_aibridge\task\finish_conversations
 */
final class live_test extends \advanced_testcase {
    /** @var \stdClass a student. */
    protected $user;

    /** @var \stdClass the course. */
    protected $course;

    /** @var provider a provider of live conversations. */
    protected $provider;

    /**
     * Set up a course with a student, and a provider with a pretend service.
     */
    protected function setUp(): void {
        global $CFG;
        require_once($CFG->dirroot . '/admin/tool/aibridge/tests/fixtures/live_service.php');
        parent::setUp();
        $this->resetAfterTest();
        set_config('requirepolicy', 0, 'tool_aibridge');
        $this->course = $this->getDataGenerator()->create_course();
        $this->user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('tool_aibridge');
        $this->provider = $generator->create_provider(['preset' => 'openailive', 'name' => 'Live', 'apikey' => 'secret']);
        service::register('api.openai.com', live_service::class);
        live_service::$calls = [];
        live_service::$works = true;
    }

    /**
     * Use the real service again.
     */
    protected function tearDown(): void {
        service::register('api.openai.com', openai::class);
        parent::tearDown();
    }

    /**
     * Ask for a conversation.
     *
     * @param int $seconds
     * @param \stdClass|null $user
     * @param string $sessionid
     * @return response
     */
    protected function open(int $seconds = 0, ?\stdClass $user = null, string $sessionid = 'live_1'): response {
        $contextid = \context_course::instance($this->course->id)->id;
        $action = new open_live($contextid, ($user ?? $this->user)->id, 'You sell "fish".', 'Say hello.', "v=0\r\n");
        $action->set_purpose('mod_test', 'talk');
        \curl::mock_response(json_encode(['session' => ['id' => $sessionid], 'transport' => ['sdp' => 'the answer']]));
        $response = conversation::open($action, $seconds);
        if (!$response->get_success()) {
            (new \curl())->get('http://example.com'); // Nothing was sent, so throw the pretend reply away.
        }
        return $response;
    }

    /**
     * Pretend that a conversation started some time ago.
     *
     * @param response $response
     * @param int $seconds
     * @return conversation
     */
    protected function start_earlier(response $response, int $seconds): conversation {
        global $DB;
        $id = $response->get_conversationid();
        $record = $DB->get_record(conversation::TABLE, ['id' => $id]);
        $DB->set_field(conversation::TABLE, 'timestarted', $record->timestarted - $seconds, ['id' => $id]);
        return conversation::get($id, $record->userid);
    }

    /**
     * A conversation is opened, logged and ended.
     */
    public function test_open_and_finish(): void {
        global $DB;
        $response = $this->open();
        $this->assertTrue($response->get_success(), $response->get_error());
        $this->assertSame('the answer', $response->get_content());
        $this->assertSame(180, $response->get_seconds());
        $this->assertSame('open_live', $DB->get_field(logger::TABLE, 'action', ['id' => $response->get_logid()]));

        $conversation = $this->start_earlier($response, 65);
        $this->assertSame(conversation::STATUS_OPEN, $conversation->get_status());
        $this->assertEqualsWithDelta(65, $conversation->get_seconds(), 2);
        // All of the time limit counts, until the conversation ends.
        $this->assertSame(180, conversation::get_seconds_today($this->user->id));

        $this->assertTrue($conversation->finish());
        $this->assertTrue($conversation->finish());
        $this->assertSame(['close live_1'], live_service::$calls);
        $this->assertSame(conversation::STATUS_ENDED, $conversation->get_status());
        $this->assertEqualsWithDelta(65, conversation::get_seconds_today($this->user->id), 2);
        $this->assertSame(0, conversation::get_seconds_today(get_admin()->id));

        // It is the user's own conversation.
        $this->expectException(\dml_missing_record_exception::class);
        conversation::get($conversation->get_id(), get_admin()->id);
    }

    /**
     * The request has what the provider needs, and the browser cannot change the instructions.
     */
    public function test_request(): void {
        $action = new open_live(SYSCONTEXTID, $this->user->id, 'You sell "fish".', 'Say hello.', "v=0\r\n", 'halo');
        $record = $this->provider->get_record();
        $tokens = $action->get_tokens($this->provider) + $this->provider->get_token_defaults() + ['MODEL' => $record->model];
        $body = json_decode(caller::substitute_escaped($record->requesttemplate, $tokens), true);
        $this->assertSame('gpt-live-1.2', $body['session']['model']);
        $this->assertSame('You sell "fish".', $body['session']['instructions']);
        $this->assertSame('Say hello.', $body['session']['input'][0]['content'][0]['text']);
        $this->assertSame('halo', $body['session']['audio']['output']['voice']);
        $this->assertSame(['session.close'], $body['session']['client']['data_channel']['allowed_client_events']);
        $this->assertSame("v=0\r\n", $body['transport']['sdp']);
        $this->assertStringNotContainsString('{{', json_encode($body));
    }

    /**
     * Each user has so much time in a day.
     */
    public function test_user_limit(): void {
        // A plugin can ask for a longer conversation, but not for more than is left of the day.
        $response = $this->open(560);
        $this->assertSame(560, $response->get_seconds());
        $this->start_earlier($response, 560)->finish();
        $response = $this->open(300);
        $this->assertEqualsWithDelta(40, $response->get_seconds(), 2);
        $this->start_earlier($response, 40)->finish();

        $response = $this->open();
        $this->assertFalse($response->get_success());
        $this->assertSame('liveuserlimit', $response->get_errorcode());
        $this->assertNotSame('', $response->get_error());

        // Others can still talk, and the owner of the provider has no limit.
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assertSame(180, $this->open(0, $other)->get_seconds());
        $this->assertSame([PHP_INT_MAX, ''], conversation::get_seconds_left(get_admin()->id, $this->provider));
        set_config('liveuserseconds', 0, 'tool_aibridge');
        $this->assertSame(180, $this->open()->get_seconds());
    }

    /**
     * Yesterday's conversations do not count today.
     */
    public function test_new_day(): void {
        global $DB;
        $this->start_earlier($this->open(600), 600)->finish();
        $this->assertSame('liveuserlimit', $this->open()->get_errorcode());
        $DB->set_field(conversation::TABLE, 'timecreated', time() - DAYSECS);
        $this->assertTrue($this->open()->get_success());
    }

    /**
     * The whole site has so much time in a day.
     */
    public function test_site_limit(): void {
        set_config('livesiteseconds', 200, 'tool_aibridge');
        set_config('liveseconds', 120, 'tool_aibridge');
        $this->assertSame(120, $this->open()->get_seconds());
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assertSame(80, $this->open(0, $other)->get_seconds());
        $third = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assertSame('livesitelimit', $this->open(0, $third)->get_errorcode());
    }

    /**
     * A user has one conversation at a time.
     */
    public function test_one_at_a_time(): void {
        global $DB;
        $first = $this->open();
        $this->start_earlier($first, 30);
        $second = $this->open(0, null, 'live_2');
        $this->assertTrue($second->get_success());
        $this->assertSame(['close live_1'], live_service::$calls);
        $ended = $DB->get_field(conversation::TABLE, 'status', ['id' => $first->get_conversationid()]);
        $this->assertSame(conversation::STATUS_ENDED, $ended);
    }

    /**
     * Nothing is opened if the policy is not accepted, if there is no provider, or outside conversation::open().
     */
    public function test_refused(): void {
        global $DB;
        set_config('requirepolicy', 1, 'tool_aibridge');
        policy::reset();
        $this->assertSame('policynotaccepted', $this->open()->get_errorcode());
        $this->assertSame(0, $DB->count_records(conversation::TABLE));
        set_config('requirepolicy', 0, 'tool_aibridge');

        $action = new open_live(SYSCONTEXTID, $this->user->id, 'Talk', 'Hello', 'v=0');
        $this->assertFalse(manager::process($action)->get_success());

        // The bridge could not end conversations with a service that it does not know.
        $DB->set_field(provider::TABLE, 'url', 'https://example.com/live');
        $this->assertNull(conversation::get_provider(\context_system::instance(), $this->user->id));
        $this->assertSame('noproviders', $this->open()->get_errorcode());
        $this->assertSame('liveservice', manager::test(provider::get($this->provider->get_id()), \context_system::instance(), 2)
                ->get_errorcode());
    }

    /**
     * A reply that does not open a conversation uses no time.
     */
    public function test_bad_reply(): void {
        global $DB;
        $action = new open_live(SYSCONTEXTID, $this->user->id, 'Talk', 'Hello', 'v=0');
        \curl::mock_response('{"session": {"id": "live_1"}}');
        $response = conversation::open($action);
        $this->assertSame('livereply', $response->get_errorcode());
        $this->assertSame(0, $DB->count_records(conversation::TABLE));
        $this->assertSame(1, $DB->count_records(logger::TABLE, ['success' => 0]));
    }

    /**
     * The task ends conversations that are over their time limit, and tries again if the service cannot be reached.
     */
    public function test_task(): void {
        $conversation = $this->start_earlier($this->open(), 100);
        $this->assertSame(0, conversation::finish_overdue());

        $response = $this->open(60);
        $conversation = $this->start_earlier($response, 5000);
        live_service::$calls = [];
        live_service::$works = false;
        $this->assertSame(0, conversation::finish_overdue());
        $get = fn() => conversation::get($conversation->get_id(), $this->user->id);
        $this->assertSame(conversation::STATUS_ENDING, $get()->get_status());
        // The task was late, but that is not the user's fault.
        $this->assertSame(75, $get()->get_seconds());

        live_service::$works = true;
        $this->expectOutputRegex('/1 ended/');
        (new task\finish_conversations())->execute();
        $this->assertSame(['close live_1', 'close live_1'], live_service::$calls);
        $this->assertSame(conversation::STATUS_ENDED, $get()->get_status());
        $this->assertSame(75, $get()->get_seconds());
        $this->assertSame(0, conversation::finish_overdue());
    }

    /**
     * Some conversations cannot be ended by the service, so they are given up after a time.
     */
    public function test_give_up(): void {
        global $DB;
        $conversation = $this->start_earlier($this->open(), 500);
        $DB->delete_records(provider::TABLE);
        $this->assertSame(0, conversation::finish_overdue());
        $DB->set_field(conversation::TABLE, 'timecreated', time() - conversation::GIVE_UP - 1);
        $this->assertSame(1, conversation::finish_overdue());

        // The request to open this one was interrupted.
        $DB->set_field(conversation::TABLE, 'status', conversation::STATUS_OPENING);
        $DB->set_field(conversation::TABLE, 'sessionid', null);
        $DB->set_field(conversation::TABLE, 'seconds', 0);
        $this->assertSame(1, conversation::finish_overdue());
        $this->assertSame([], live_service::$calls);
    }

    /**
     * The AI is told once that the end is near.
     */
    public function test_wrap_up(): void {
        $id = $this->open()->get_conversationid();
        $this->assertTrue(conversation::get($id, $this->user->id)->wrap_up('Say goodbye.'));
        $this->assertFalse(conversation::get($id, $this->user->id)->wrap_up('Say goodbye.'));
        $this->assertSame(['instruct live_1 Say goodbye.'], live_service::$calls);
    }

    /**
     * Old records are deleted with the old log, but not today's.
     */
    public function test_cleanup(): void {
        global $DB;
        set_config('logretention', 30, 'tool_aibridge');
        $this->start_earlier($this->open(), 50)->finish();
        logger::cleanup(time() + 60 * DAYSECS);
        $this->assertSame(1, $DB->count_records(conversation::TABLE));
        $DB->set_field(conversation::TABLE, 'timecreated', time() - 31 * DAYSECS);
        logger::cleanup();
        $this->assertSame(0, $DB->count_records(conversation::TABLE));
    }

    /**
     * Testing a provider does not start a conversation.
     */
    public function test_test(): void {
        $context = \context_system::instance();
        $response = manager::test($this->provider, $context, 2);
        $this->assertTrue($response->get_success());
        $this->assertSame(get_string('testlive', 'tool_aibridge'), $response->get_content());
        live_service::$works = false;
        $response = manager::test($this->provider, $context, 2);
        $this->assertStringContainsString('Wrong key', $response->get_error());
    }

    /**
     * OpenAI's own way to end a conversation, and the frames that are sent to it.
     */
    public function test_openai(): void {
        $openai = new openai();
        $this->assertSame('openai', $openai->get_name());
        \curl::mock_response('');
        $this->assertTrue($openai->close($this->provider, 'live_1'));

        \curl::mock_response('{"id": "gpt-live-1.2"}');
        $openai->test($this->provider);

        foreach ([10 => 2, 125 => 2, 126 => 4, 70000 => 10] as $length => $header) {
            $message = str_repeat('abcde', (int) ceil($length / 5));
            $message = substr($message, 0, $length);
            $frame = openai::make_frame($message);
            $this->assertSame($header + 4 + $length, strlen($frame));
            $mask = substr($frame, $header, 4);
            $this->assertSame($message, substr($frame, $header + 4) ^ str_pad('', $length, $mask));
        }

        \curl::mock_response('{"error": {"message": "Incorrect API key: secret"}}');
        try {
            $openai->test($this->provider);
            $this->fail('The key is wrong');
        } catch (request_exception $e) {
            $this->assertStringContainsString('Incorrect API key: ********', $e->getMessage());
        }
    }
}
