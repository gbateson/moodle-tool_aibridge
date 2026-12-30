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

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_aibridge\provider::class)]
/**
 * Tests for providers: keys, sharing and permissions.
 *
 * @package    tool_aibridge
 * @category   test
 * @copyright  2026 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_aibridge\provider
 */
final class provider_test extends \advanced_testcase {
    /**
     * Get the generator.
     *
     * @return \tool_aibridge_generator
     */
    protected function get_generator(): \tool_aibridge_generator {
        return $this->getDataGenerator()->get_plugin_generator('tool_aibridge');
    }

    /**
     * API keys are encrypted, can be kept or removed, and are never in the record as plain text.
     */
    public function test_apikey(): void {
        global $DB;
        $this->resetAfterTest();
        $provider = $this->get_generator()->create_provider(['apikey' => 'sk-secret']);
        $stored = $DB->get_field(provider::TABLE, 'apikey', ['id' => $provider->get_id()]);
        $this->assertNotEmpty($stored);
        $this->assertStringNotContainsString('sk-secret', $stored);
        $this->assertSame('sk-secret', $provider->get_apikey());

        // Saving without a key keeps the key.
        $provider = provider::save((object) ['id' => $provider->get_id(), 'name' => 'Renamed']);
        $this->assertSame('sk-secret', $provider->get_apikey());
        $this->assertSame('Renamed', $provider->get_name());

        // An empty key removes the key.
        $provider = provider::save((object) ['id' => $provider->get_id()], '');
        $this->assertFalse($provider->has_apikey());
        $this->assertSame('', $provider->get_apikey());
    }

    /**
     * Providers are available where they are shared, to users who may use them.
     */
    public function test_get_available(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $category = $gen->create_category();
        $course1 = $gen->create_course(['category' => $category->id]);
        $course2 = $gen->create_course();
        $teacher = $gen->create_and_enrol($course1, 'editingteacher');
        $student = $gen->create_and_enrol($course1, 'student');
        $gen->enrol_user($student->id, $course2->id, 'student');
        $context1 = \context_course::instance($course1->id);
        $context2 = \context_course::instance($course2->id);

        $site = $this->get_generator()->create_provider(['name' => 'Site']);
        $shared = $this->get_generator()->create_provider(['name' => 'Course 1', 'ownerid' => $teacher->id,
                'contextid' => $context1->id]);
        $personal = $this->get_generator()->create_provider(['name' => 'Personal', 'ownerid' => $teacher->id,
                'contextid' => \context_user::instance($teacher->id)->id]);
        $cat = $this->get_generator()->create_provider(['name' => 'Category', 'ownerid' => $teacher->id,
                'contextid' => \context_coursecat::instance($category->id)->id, 'sortorder' => 1]);
        $speech = $this->get_generator()->create_provider(['name' => 'Speech', 'capability' => 'speech']);
        $this->get_generator()->create_provider(['name' => 'Off', 'enabled' => 0]);
        $this->get_generator()->create_provider(['name' => 'Later', 'sharedfrom' => time() + DAYSECS]);
        $this->get_generator()->create_provider(['name' => 'Over', 'shareduntil' => time() - DAYSECS]);

        $text = [provider::CAPABILITY_TEXT];

        // The student sees the course, category and site providers in course 1, nearest first.
        $names = $this->get_names(provider::get_available($context1, $text, $student->id));
        $this->assertSame(['Course 1', 'Category', 'Site'], $names);

        // In course 2, only the site's provider.
        $this->assertSame(['Site'], $this->get_names(provider::get_available($context2, $text, $student->id)));

        // The teacher's own providers come first, and can be used anywhere.
        $names = $this->get_names(provider::get_available($context2, $text, $teacher->id));
        $this->assertSame(['Course 1', 'Personal', 'Category', 'Site'], $names);

        // Speech providers are separate.
        $names = $this->get_names(provider::get_available($context1, [provider::CAPABILITY_SPEECH], $student->id));
        $this->assertSame(['Speech'], $names);

        // Shared providers are those that anyone there can use: not personal ones, nearest first.
        $names = $this->get_names(provider::get_shared($context1, $text));
        $this->assertSame(['Course 1', 'Category', 'Site'], $names);
        $this->assertSame(['Site'], $this->get_names(provider::get_shared($context2, $text)));

        // Without the capability to use providers, only one's own providers.
        $studentrole = $this->getDataGenerator()->create_role();
        assign_capability('tool/aibridge:useprovider', CAP_PROHIBIT, $studentrole, $context1->id);
        role_assign($studentrole, $student->id, $context1->id);
        $this->assertSame([], $this->get_names(provider::get_available($context1, $text, $student->id)));

        // If teachers cannot add providers, only the site's providers are shared.
        set_config('allowuserproviders', 0, 'tool_aibridge');
        $this->assertSame(['Site'], $this->get_names(provider::get_available($context2, $text, $student->id)));
        $this->assertTrue($personal->can_use($context2, $teacher->id));
        $this->assertFalse($shared->can_use($context1, $student->id));
        $this->assertFalse($cat->can_use($context1, $student->id));
        $this->assertTrue($site->can_use($context2, $student->id));
        $this->assertTrue($speech->can_use($context2, $student->id));
    }

    /**
     * Only owners and managers can edit providers.
     */
    public function test_can_edit(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $other = $gen->create_and_enrol($course, 'editingteacher');
        $provider = $this->get_generator()->create_provider(['ownerid' => $teacher->id,
                'contextid' => \context_course::instance($course->id)->id]);
        $this->assertTrue($provider->can_edit($teacher->id));
        $this->assertFalse($provider->can_edit($other->id));
        $this->assertTrue($provider->can_edit(get_admin()->id));
    }

    /**
     * Teachers can share in their courses and categories, and managers with the whole site.
     */
    public function test_get_sharing_options(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $context = \context_course::instance($course->id);
        $options = provider::get_sharing_options($context, $teacher->id);
        $this->assertSame([\context_user::instance($teacher->id)->id, $context->id], array_keys($options));

        $options = provider::get_sharing_options($context, get_admin()->id);
        $this->assertArrayHasKey(SYSCONTEXTID, $options);
    }

    /**
     * The data notice names the host that data goes to.
     */
    public function test_data_notice(): void {
        $this->resetAfterTest();
        $provider = $this->get_generator()->create_provider(['name' => 'GPT']);
        $this->assertSame('api.openai.com', $provider->get_host());
        $this->assertStringContainsString('api.openai.com', $provider->get_data_notice());
        $provider = provider::save((object) ['id' => $provider->get_id(), 'datanotice' => 'Custom notice']);
        $this->assertSame('Custom notice', $provider->get_data_notice());
    }

    /**
     * A speech provider's voices come from its preset, then from its default
     * values, and it has a page where people can hear them.
     */
    public function test_get_voices(): void {
        $this->resetAfterTest();
        $gemini = $this->get_generator()->create_provider(['preset' => 'geminitts']);
        $voices = $gemini->get_voices();
        $this->assertCount(30, $voices);
        $this->assertSame(['name' => 'Kore (firm)', 'gender' => 'female'], $voices['Kore']);
        $this->assertSame('male', $voices['Puck']['gender']);
        $this->assertSame('https://aistudio.google.com/generate-speech', $gemini->get_voices_url());

        // Voices in the default values that the preset does not have are added.
        $openai = $this->get_generator()->create_provider([
            'preset' => 'openaitts',
            'tokendefaults' => json_encode(['VOICE' => 'myvoice', 'VOICES_MALE' => 'onyx, newman=New Man',
                    'VOICES_URL' => 'https://example.com/voices']),
        ]);
        $voices = $openai->get_voices();
        $this->assertSame('female', reset($voices)['gender']);
        $this->assertSame('male', $voices['onyx']['gender']);
        $this->assertSame(['name' => 'New Man', 'gender' => 'male'], $voices['newman']);
        $this->assertSame(['name' => 'myvoice', 'gender' => ''], $voices['myvoice']);
        $this->assertSame('https://example.com/voices', $openai->get_voices_url());

        // A provider made from no preset has only its default values.
        $custom = $this->get_generator()->create_provider([
            'preset' => 'openaitts',
            'url' => 'https://tts.example.com/speak',
            'tokendefaults' => json_encode(['VOICE' => 'one', 'VOICES_URL' => 'javascript:alert(1)']),
        ]);
        $this->assertSame(['one' => ['name' => 'one', 'gender' => '']], $custom->get_voices());
        $this->assertSame('', $custom->get_voices_url());
    }

    /**
     * A provider whose model is being shut down can change to the preset that
     * replaces it, keeping its name, key and default values.
     */
    public function test_change_to_preset(): void {
        $this->resetAfterTest();
        $provider = $this->get_generator()->create_provider([
            'preset' => 'openaitts',
            'name' => 'My voices',
            'apikey' => 'sk-voices',
            'tokendefaults' => json_encode(['VOICE' => 'nova', 'AUDIOFORMAT' => 'mp3']),
        ]);
        $retirement = $provider->get_retirement();
        $this->assertSame('openaiaudio', $retirement['preset']);
        $this->assertSame(gmmktime(0, 0, 0, 1, 6, 2027), $retirement['time']);

        $provider = $provider->change_to_preset('openaiaudio');
        $record = $provider->get_record();
        $this->assertSame('My voices', $provider->get_name());
        $this->assertSame('sk-voices', $provider->get_apikey());
        $this->assertSame('gpt-audio-1.5', $record->model);
        $this->assertSame('https://api.openai.com/v1/chat/completions', $record->url);
        $tokens = $provider->get_token_defaults();
        $this->assertSame('nova', $tokens['VOICE']);
        $this->assertSame('Speak clearly, at a natural pace.', $tokens['STYLE']);
        $this->assertNull($provider->get_retirement());
        $this->assertCount(13, $provider->get_voices());
        $this->assertSame('https://www.openai.fm/', $provider->get_voices_url());

        // An image provider gets the new model's sizes and qualities, and keeps the rest.
        $dalle = $this->get_generator()->create_provider([
            'preset' => 'dalle3',
            'tokendefaults' => json_encode(['SIZE_LANDSCAPE' => '1792x1024', 'BACKGROUND' => 'opaque']),
        ]);
        $tokens = $dalle->change_to_preset('openaiimage')->get_token_defaults();
        $this->assertSame('1536x1024', $tokens['SIZE_LANDSCAPE']);
        $this->assertSame('medium', $tokens['QUALITY_STANDARD']);
        $this->assertSame('opaque', $tokens['BACKGROUND']);

        // Only to a preset that does the same thing.
        $this->expectException(\coding_exception::class);
        $provider->change_to_preset('openai');
    }

    /**
     * The OpenAI speech preset puts the text in a script, and its audio is
     * found in the reply.
     */
    public function test_openai_audio_preset(): void {
        $this->resetAfterTest();
        $provider = $this->get_generator()->create_provider(['preset' => 'openaiaudio']);
        $template = $provider->get_record()->requesttemplate;
        $body = json_decode(caller::substitute_escaped($template, $provider->get_token_defaults() +
                ['TEXT' => 'What is "your" favourite season?', 'MODEL' => 'gpt-audio-1.5']), true);
        $this->assertSame('<script>What is "your" favourite season?</script>', end($body['messages'])['content']);
        $this->assertSame(['voice' => 'marin', 'format' => 'mp3'], $body['audio']);

        $mp3 = "ID3\x04\x00\x00\x00\x00\x00\x00audio";
        $reply = json_encode(['choices' => [['message' => ['audio' => ['data' => base64_encode($mp3),
                'transcript' => 'Hello.']]]]]);
        $action = new action\generate_speech(SYSCONTEXTID, get_admin()->id, 'Hello.');
        $response = $action->parse_reply($reply, [], $provider);
        $this->assertSame($mp3, $response->get_audio());
        $this->assertSame('audio/mpeg', $response->get_mimetype());
    }

    /**
     * A Gemini speech provider can change to the new models, which are told
     * how to speak separately from the text, and it keeps its voices.
     */
    public function test_gemini_audio_preset(): void {
        $this->resetAfterTest();
        $provider = $this->get_generator()->create_provider([
            'preset' => 'geminitts',
            'apikey' => 'gemini-key',
            'tokendefaults' => json_encode(['VOICE' => 'Puck', 'STYLE' => 'Say this slowly']),
        ]);
        $voices = $provider->get_voices();
        $this->assertCount(30, $voices);
        $retirement = $provider->get_retirement();
        $this->assertSame(gmmktime(0, 0, 0, 1, 30, 2027), $retirement['time']);
        $this->assertSame('gemini-3.8-flash-tts', $retirement['model']);
        $this->assertTrue($retirement['canchange']);

        $this->assertSame('gemini-3.8-flash-tts', model_use::from_provider($provider)->change());
        $provider = provider::get($provider->get_id());
        $this->assertNull($provider->get_retirement());
        $this->assertSame('gemini-key', $provider->get_apikey());
        $this->assertSame($voices, $provider->get_voices());
        $this->assertSame('https://aistudio.google.com/generate-speech', $provider->get_voices_url());

        $record = $provider->get_record();
        $body = json_decode(caller::substitute_escaped($record->requesttemplate, $provider->get_token_defaults() +
                ['TEXT' => 'What is "your" name?', 'MODEL' => $record->model]), true);
        $part = $body['input'][0]['content'][0];
        $this->assertSame('What is "your" name?', $part['text']);
        $this->assertSame([['type' => 'speech_metadata', 'style' => 'Say this slowly']], $part['annotations']);
        $this->assertSame([['voice' => 'Puck']], $body['generation_config']['speech_config']);

        $wav = audio::pcm_to_wav(str_repeat("\x01\x00", 100), 24000);
        $reply = json_encode(['steps' => [['type' => 'model_output', 'content' => [
            ['type' => 'audio', 'mime_type' => 'audio/wav', 'data' => base64_encode($wav)],
        ]]]]);
        $action = new action\generate_speech(SYSCONTEXTID, get_admin()->id, 'Hello.');
        $response = $action->parse_reply($reply, [], $provider);
        $this->assertSame($wav, $response->get_audio());
        $this->assertSame('audio/wav', $response->get_mimetype());
    }

    /**
     * Get the names of some providers.
     *
     * @param provider[] $providers
     * @return string[]
     */
    protected function get_names(array $providers): array {
        $names = [];
        foreach ($providers as $provider) {
            $names[] = $provider->get_name();
        }
        return $names;
    }
}
