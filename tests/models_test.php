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

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_aibridge\models::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_aibridge\model_use::class)]
/**
 * Tests for finding and replacing models that are being shut down. OpenAI's replies are mocked.
 *
 * @package    tool_aibridge
 * @category   test
 * @copyright  2026 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_aibridge\models
 * @covers     \tool_aibridge\model_use
 */
final class models_test extends \advanced_testcase {
    /** OpenAI's address for text. */
    const CHAT = 'https://api.openai.com/v1/chat/completions';

    /** OpenAI's address for images. */
    const IMAGES = 'https://api.openai.com/v1/images/generations';

    /**
     * Get the generator.
     *
     * @return \tool_aibridge_generator
     */
    protected function get_generator(): \tool_aibridge_generator {
        return $this->getDataGenerator()->get_plugin_generator('tool_aibridge');
    }

    /**
     * Set up Moodle's own OpenAI provider, to make only images.
     *
     * @param string $model
     * @return string the key of its use.
     */
    protected function create_core_provider(string $model): string {
        if (!core_bridge::is_installed()) {
            $this->markTestSkipped('This Moodle has no AI subsystem.');
        }
        $class = 'core_ai\aiactions\generate_image';
        $settings = ['model' => $model, 'endpoint' => self::IMAGES];
        if (method_exists('\core_ai\manager', 'create_provider_instance')) {
            $provider = \core\di::get('core_ai\manager')->create_provider_instance(
                classname: '\aiprovider_openai\provider',
                name: 'Site OpenAI',
                enabled: true,
                config: ['apikey' => 'sk-core', 'orgid' => 'org-1'],
                actionconfig: [$class => ['enabled' => true, 'settings' => $settings + ['temperature' => 1]]],
            );
            return 'aiprovider_openai-' . $provider->id . '-generate_image';
        }
        set_config('enabled', 1, 'aiprovider_openai');
        set_config('apikey', 'sk-core', 'aiprovider_openai');
        foreach (['generate_text', 'summarise_text'] as $action) {
            set_config($action, 0, 'aiprovider_openai');
        }
        foreach ($settings as $name => $value) {
            set_config("action_generate_image_$name", $value, 'aiprovider_openai');
        }
        return 'aiprovider_openai-0-generate_image';
    }

    /**
     * Each listed model has a date, a host, and something to replace it that is not being shut down itself.
     */
    public function test_retiring_models(): void {
        $models = presets::get_retiring_models();
        $presets = presets::get_presets();
        foreach ($models as $name => $model) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d$/', $model['date'], $name);
            $this->assertNotEmpty($model['host'], $name);
            $new = isset($model['preset']) ? $presets[$model['preset']]['model'] : $model['model'];
            $this->assertArrayNotHasKey($new, $models, $name);
        }
    }

    /**
     * What is known about a model depends on where it is used.
     */
    public function test_get_retirement(): void {
        $this->resetAfterTest();
        $retirement = models::get_retirement('GPT-Image-1.5', self::IMAGES);
        $this->assertSame(gmmktime(0, 0, 0, 12, 1, 2026), $retirement['time']);
        $this->assertTrue($retirement['ended']);
        $this->assertTrue($retirement['canchange']);
        $this->assertSame('gpt-image-2.6-flare', $retirement['model']);

        $this->assertNull(models::get_retirement('gpt-4o', 'https://example.openai.azure.com/chat/completions'));
        $this->assertNull(models::get_retirement('gpt-6-luna', self::CHAT));

        // The request would have to change too, in a way that the bridge does not know.
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/{{MODEL}}:predict';
        $retirement = models::get_retirement('imagen-4.0-generate-001', $url);
        $this->assertFalse($retirement['canchange']);
        $this->assertSame('gemini-nano-banana-3', $retirement['model']);

        // Presets whose models have gone are not offered.
        $this->assertArrayNotHasKey('dalle3', presets::get_menu());
        $this->assertArrayHasKey('openaiimage', presets::get_menu());
    }

    /**
     * Moodle's own AI provider is found, and its model can be changed.
     */
    public function test_core_provider(): void {
        $this->resetAfterTest();
        $key = $this->create_core_provider('gpt-image-1.5');
        $use = models::get_uses()[$key];
        $this->assertTrue($use->is_core());
        $this->assertSame('sk-core', $use->get_apikey());
        $this->assertStringContainsString('gpt-image-1.5', $use->get_warning());
        $this->assertStringContainsString('gpt-image-2.6-flare', $use->get_warning());
        $this->assertTrue($use->can_edit((int) get_admin()->id));
        $this->assertFalse($use->can_edit((int) $this->getDataGenerator()->create_user()->id));

        $this->assertSame('gpt-image-2.6-flare', $use->change());
        $use = models::get_uses()[$key];
        $this->assertSame('gpt-image-2.6-flare', $use->get_model());
        $this->assertSame(self::IMAGES, $use->get_url());
        $this->assertSame('sk-core', $use->get_apikey());
        $this->assertNull($use->get_retirement());

        // DALL-E needs a different preset in the bridge, but not here.
        core_bridge::change_model('aiprovider_openai', (int) explode('-', $key)[1], 'generate_image', '', 'dall-e-3');
        $this->assertSame('gpt-image-2.6-flare', models::get_uses()[$key]->change());
    }

    /**
     * OpenAI is asked about models, and its answers are used and kept.
     */
    public function test_check(): void {
        $this->resetAfterTest();
        set_config('enabled', 0, 'aiprovider_openai');
        $provider = $this->get_generator()->create_provider(['model' => 'gpt-next']);
        $this->assertNull($provider->get_retirement());

        // A date for a model that is not in the list. The preset's model is suggested.
        \curl::mock_response(json_encode(['id' => 'gpt-next', 'object' => 'model', 'shutdown_date' => '2100-02-03']));
        $this->assertSame(1, models::check());
        $retirement = $provider->get_retirement();
        $this->assertSame(gmmktime(0, 0, 0, 2, 3, 2100), $retirement['time']);
        $this->assertFalse($retirement['ended']);
        $this->assertSame(presets::get_presets()['openai']['model'], $retirement['model']);

        // An answer that is not clear changes nothing. The last reply that is mocked is used first.
        $denied = json_encode(['error' => ['code' => 'invalid_api_key', 'message' => 'No.']]);
        \curl::mock_response($denied);
        \curl::mock_response($denied);
        $this->assertSame(0, models::check());
        $this->assertSame($retirement, $provider->get_retirement());

        // The model has gone, and so has the one that would replace it.
        $missing = json_encode(['error' => ['code' => 'model_not_found', 'message' => 'No.']]);
        \curl::mock_response($missing);
        \curl::mock_response($missing);
        $this->assertSame(2, models::check());
        $retirement = $provider->get_retirement();
        $this->assertTrue($retirement['ended']);
        $this->assertFalse($retirement['canchange']);

        // This is so only for that provider: another may have a key that can use the model.
        $other = $this->get_generator()->create_provider(['model' => 'gpt-next']);
        $this->assertFalse($other->get_retirement()['ended'] ?? false);
    }

    /**
     * A failed request says that the model was shut down.
     */
    public function test_explain_failure(): void {
        $this->resetAfterTest();
        $old = $this->get_generator()->create_provider(['capability' => 'image', 'model' => 'gpt-image-1.5']);
        $response = models::explain_failure(response::failure('request', 'It failed.'), [model_use::from_provider($old)]);
        $this->assertStringStartsWith('It failed. ', $response->get_error());
        $this->assertStringContainsString('gpt-image-2.6-flare', $response->get_error());

        // OpenAI says that a model does not exist, before the task has asked.
        $gone = $this->get_generator()->create_provider(['model' => 'gpt-gone']);
        $error = 'The model \'gpt-gone\' does not exist.';
        $response = models::explain_failure(response::failure('request', $error), [model_use::from_provider($gone)]);
        $this->assertStringContainsString('gpt-6-luna', $response->get_error());
        $this->assertSame(0, $gone->get_retirement()['time']);

        // Other failures are left as they are.
        $good = $this->get_generator()->create_provider(['model' => 'gpt-6-luna']);
        $response = models::explain_failure(response::failure('request', 'Busy.'), [model_use::from_provider($good)]);
        $this->assertSame('Busy.', $response->get_error());
    }

    /**
     * People are told once, and models are changed only if the site allows it.
     */
    public function test_notify(): void {
        $this->resetAfterTest();
        set_config('enabled', 0, 'aiprovider_openai');
        $teacher = $this->getDataGenerator()->create_user();
        $site = $this->get_generator()->create_provider([
            'capability' => 'image',
            'model' => 'gpt-image-1.5',
            'name' => 'Pictures',
        ]);
        $own = $this->get_generator()->create_provider([
            'capability' => 'image',
            'model' => 'gpt-image-1',
            'ownerid' => $teacher->id,
            'contextid' => \context_user::instance($teacher->id)->id,
        ]);
        $this->get_generator()->create_provider(['model' => 'gpt-6-luna']);

        $sink = $this->redirectMessages();
        $this->assertSame(2, models::notify());
        $messages = [];
        foreach ($sink->get_messages() as $message) {
            $messages[$message->useridto] = $message->fullmessage;
        }
        $this->assertStringContainsString('Pictures', $messages[get_admin()->id]);
        $this->assertStringContainsString('gpt-image-1,', $messages[$teacher->id]);
        $this->assertStringNotContainsString('Pictures', $messages[$teacher->id]);
        $this->assertSame(0, models::notify());
        $this->assertSame('gpt-image-1.5', provider::get($site->get_id())->get_record()->model);

        set_config('autochangemodels', 1, 'tool_aibridge');
        $this->assertSame(2, models::notify());
        $this->assertSame('gpt-image-2.6-flare', provider::get($site->get_id())->get_record()->model);
        $this->assertSame('gpt-image-2.6-flare', provider::get($own->get_id())->get_record()->model);
        $this->assertSame(0, models::notify());
        $sink->close();
    }
}
