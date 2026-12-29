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

/**
 * A place where the site uses an AI model: one of the bridge's providers, or
 * an action of one of Moodle's own AI providers, e.g. "Generate image".
 *
 * @package    tool_aibridge
 * @copyright  2026 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class model_use {
    /** @var provider|null the bridge's provider, or null for one of Moodle's own. */
    protected $provider = null;

    /** @var string Moodle's AI provider plugin, e.g. "aiprovider_openai". */
    protected $plugin = '';

    /** @var int the id of Moodle's AI provider, or 0 in Moodle 4.5, where each plugin is one provider. */
    protected $instanceid = 0;

    /** @var string the action of Moodle's AI provider, e.g. "generate_image". */
    protected $action = '';

    /** @var string what to call it. */
    protected $name = '';

    /** @var string the model. */
    protected $model = '';

    /** @var string the address that requests are sent to. */
    protected $url = '';

    /** @var string the API key of Moodle's AI provider. */
    protected $apikey = '';

    /** @var string the OpenAI organisation of Moodle's AI provider. */
    protected $organisation = '';

    /**
     * Create one for a provider of the bridge.
     *
     * @param provider $provider
     * @return model_use
     */
    public static function from_provider(provider $provider): model_use {
        $use = new model_use();
        $use->provider = $provider;
        $use->name = $provider->get_name();
        $use->model = trim((string) $provider->get_record()->model);
        $use->url = (string) $provider->get_record()->url;
        return $use;
    }

    /**
     * Create one for an action of one of Moodle's own AI providers.
     *
     * @param string $plugin e.g. "aiprovider_openai".
     * @param int $instanceid the provider's id, or 0 in Moodle 4.5.
     * @param string $name the provider's name.
     * @param string $action e.g. "generate_image".
     * @param array $settings the action's "model" and "endpoint", and the provider's "apikey" and "orgid".
     * @return model_use
     */
    public static function from_core(string $plugin, int $instanceid, string $name, string $action, array $settings): model_use {
        $use = new model_use();
        $use->plugin = $plugin;
        $use->instanceid = $instanceid;
        $use->action = $action;
        $hasstring = get_string_manager()->string_exists("action_$action", 'core_ai');
        $use->name = get_string('coremodelname', 'tool_aibridge', (object) [
            'provider' => $name,
            'action' => $hasstring ? get_string("action_$action", 'core_ai') : $action,
        ]);
        $use->model = trim((string) ($settings['model'] ?? ''));
        $use->url = (string) ($settings['endpoint'] ?? '');
        $use->apikey = (string) ($settings['apikey'] ?? '');
        $use->organisation = trim((string) ($settings['orgid'] ?? ''));
        return $use;
    }

    /**
     * Get a key for this use, e.g. for a link.
     *
     * @return string
     */
    public function get_key(): string {
        if ($this->provider) {
            return 'bridge-' . $this->provider->get_id();
        }
        return $this->plugin . '-' . $this->instanceid . '-' . $this->action;
    }

    /**
     * Is this one of Moodle's own AI providers?
     *
     * @return bool
     */
    public function is_core(): bool {
        return ($this->provider === null);
    }

    /**
     * Get the action, for one of Moodle's own AI providers.
     *
     * @return string e.g. "generate_image", or ''.
     */
    public function get_action(): string {
        return $this->action;
    }

    /**
     * Get what to call it, e.g. the provider's name.
     *
     * @return string
     */
    public function get_name(): string {
        return $this->name;
    }

    /**
     * Get the name of the model.
     *
     * @return string
     */
    public function get_model(): string {
        return $this->model;
    }

    /**
     * Get the address that requests are sent to.
     *
     * @return string
     */
    public function get_url(): string {
        return $this->url;
    }

    /**
     * Get the API key.
     *
     * @return string
     */
    public function get_apikey(): string {
        return $this->provider ? $this->provider->get_apikey() : $this->apikey;
    }

    /**
     * Get the OpenAI organisation that goes with the API key.
     *
     * @return string the id, or ''.
     */
    public function get_organisation(): string {
        return $this->organisation;
    }

    /**
     * Is the model being shut down?
     *
     * @return array|null see models::get_retirement().
     */
    public function get_retirement(): ?array {
        if ($this->provider) {
            return $this->provider->get_retirement();
        }
        $image = ($this->action === 'generate_image');
        $capability = $image ? provider::CAPABILITY_IMAGE : provider::CAPABILITY_TEXT;
        $retirement = models::get_retirement($this->model, $this->url, $capability, $this->get_key());
        if ($retirement && $image && $this->plugin === 'aiprovider_openai') {
            // Moodle fits its image requests to the model by itself, so only the model needs to change.
            $retirement['preset'] = '';
        }
        return $retirement;
    }

    /**
     * Get a sentence or two that says what will happen to the model, and what to do.
     *
     * @return string plain text, or '' if the model is not being shut down.
     */
    public function get_warning(): string {
        $retirement = $this->get_retirement();
        if (!$retirement) {
            return '';
        }
        $a = (object) [
            'name' => $this->name,
            'model' => $this->model,
            'date' => userdate($retirement['time'], get_string('strftimedate', 'langconfig'), 'UTC'),
            'newmodel' => $retirement['model'],
        ];
        if (!$retirement['ended']) {
            $string = 'modelretiring';
        } else if ($retirement['rerouted']) {
            $string = 'modelrerouted';
        } else {
            $string = $retirement['time'] ? 'modelretired' : 'modelmissing';
        }
        $warning = get_string($string, 'tool_aibridge', $a);
        if ($retirement['canchange']) {
            $warning .= ' ' . get_string('modelsuggested', 'tool_aibridge', $a);
        } else if ($retirement['model'] !== '') {
            $warning .= ' ' . get_string('modelmanual', 'tool_aibridge', $a);
        }
        return $warning;
    }

    /**
     * May a user change the model?
     *
     * @param int $userid
     * @return bool
     */
    public function can_edit(int $userid): bool {
        if ($this->provider) {
            return $this->provider->can_edit($userid);
        }
        return has_capability('moodle/site:config', \context_system::instance(), $userid);
    }

    /**
     * Get the people to tell about the model: administrators, or the owner of
     * a provider that is not for the whole site.
     *
     * @return int[] user ids.
     */
    public function get_recipients(): array {
        if ($this->provider && $this->provider->get_record()->contextid != SYSCONTEXTID) {
            return [(int) $this->provider->get_record()->ownerid];
        }
        return array_map('intval', array_keys(get_admins()));
    }

    /**
     * Change to the model that replaces this one.
     *
     * @return string the new model, or '' if the bridge cannot make the change.
     */
    public function change(): string {
        $retirement = $this->get_retirement();
        if (!$retirement || !$retirement['canchange']) {
            return '';
        }
        if (!$this->provider) {
            core_bridge::change_model($this->plugin, $this->instanceid, $this->action, $this->model, $retirement['model']);
        } else if ($retirement['preset'] !== '') {
            $this->provider = $this->provider->change_to_preset($retirement['preset']);
        } else {
            $this->provider = $this->provider->change_model($retirement['model']);
        }
        return $retirement['model'];
    }
}
