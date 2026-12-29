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
 * Talk to Moodle's own AI subsystem (Moodle 4.5 and later), if there is one.
 *
 * @package    tool_aibridge
 * @copyright  2026 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class core_bridge {
    /** Try Moodle's own AI subsystem before the bridge's providers. */
    const ROUTE_FIRST = 'first';

    /** Try Moodle's own AI subsystem after the bridge's providers. */
    const ROUTE_LAST = 'last';

    /** Never use Moodle's own AI subsystem. */
    const ROUTE_NEVER = 'never';

    /**
     * Does this site have Moodle's own AI subsystem?
     *
     * @return bool
     */
    public static function is_installed(): bool {
        return class_exists('\core_ai\manager');
    }

    /**
     * Get the AI manager.
     *
     * @return object a \core_ai\manager.
     */
    protected static function get_manager() {
        if (class_exists('\core\di')) {
            return \core\di::get('core_ai\manager');
        }
        return new \core_ai\manager();
    }

    /**
     * Can Moodle's own AI subsystem do an action?
     *
     * @param string|null $class the core action class, e.g. \core_ai\aiactions\generate_text.
     * @return bool
     */
    public static function is_action_available(?string $class): bool {
        if ($class === null || !self::is_installed() || !class_exists($class)) {
            return false;
        }
        try {
            return (bool) self::get_manager()->is_action_available(ltrim($class, '\\'));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Send an action to Moodle's own AI subsystem. Moodle logs it in its own AI usage report.
     *
     * @param object $coreaction a \core_ai\aiactions\base.
     * @return object a \core_ai\aiactions\responses\response_base.
     */
    public static function process($coreaction) {
        return self::get_manager()->process_action($coreaction);
    }

    /**
     * Get the names of Moodle's enabled AI providers, for the data notice.
     *
     * @return string[]
     */
    public static function get_provider_names(): array {
        $names = [];
        if (!self::is_installed()) {
            return $names;
        }
        try {
            $manager = self::get_manager();
            if (method_exists($manager, 'get_provider_instances')) {
                foreach ($manager->get_provider_instances(['enabled' => 1]) as $provider) {
                    $names[] = $provider->name;
                }
            } else {
                foreach (\core\plugininfo\aiprovider::get_enabled_plugins() as $plugin) {
                    $names[] = get_string('pluginname', 'aiprovider_' . $plugin);
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $names;
    }

    /**
     * Get the models that Moodle's own enabled AI providers use.
     *
     * @return model_use[]
     */
    public static function get_model_uses(): array {
        $uses = [];
        if (!self::is_installed()) {
            return $uses;
        }
        $manager = self::get_manager();
        if (method_exists($manager, 'get_provider_instances')) {
            // Moodle 5.0 and later.
            foreach ($manager->get_provider_instances(['enabled' => 1]) as $provider) {
                foreach ($provider->actionconfig as $class => $action) {
                    $settings = $action['settings'] ?? [];
                    if (empty($action['enabled']) || empty($settings['model']) || !class_exists($class)) {
                        continue;
                    }
                    $settings['apikey'] = $provider->config['apikey'] ?? '';
                    $settings['orgid'] = $provider->config['orgid'] ?? '';
                    $name = $class::get_basename();
                    $uses[] = model_use::from_core($provider->provider, (int) $provider->id, $provider->name, $name, $settings);
                }
            }
            return $uses;
        }
        // In Moodle 4.5, each plugin is one provider, with ordinary settings.
        foreach (\core\plugininfo\aiprovider::get_enabled_plugins() as $name) {
            $plugin = 'aiprovider_' . $name;
            $config = (array) get_config($plugin);
            foreach ($config as $setting => $value) {
                if (!preg_match('/^action_(\w+)_model$/', $setting, $matches) || trim((string) $value) === '') {
                    continue;
                }
                $action = $matches[1];
                if (isset($config[$action]) && !$config[$action]) {
                    continue; // This action is turned off.
                }
                $uses[] = model_use::from_core($plugin, 0, get_string('pluginname', $plugin), $action, [
                    'model' => $value,
                    'endpoint' => $config["action_{$action}_endpoint"] ?? '',
                    'apikey' => $config['apikey'] ?? '',
                    'orgid' => $config['orgid'] ?? '',
                ]);
            }
        }
        return $uses;
    }

    /**
     * Change the model that one of Moodle's own AI providers uses for an action.
     *
     * @param string $plugin e.g. "aiprovider_openai".
     * @param int $instanceid the provider's id, or 0 in Moodle 4.5.
     * @param string $action e.g. "generate_image".
     * @param string $oldmodel
     * @param string $newmodel
     */
    public static function change_model(
        string $plugin,
        int $instanceid,
        string $action,
        string $oldmodel,
        string $newmodel
    ): void {
        if (!$instanceid) {
            set_config("action_{$action}_model", $newmodel, $plugin);
            add_to_config_log("action_{$action}_model", $oldmodel, $newmodel, $plugin);
            return;
        }
        $manager = self::get_manager();
        foreach ($manager->get_provider_instances(['id' => $instanceid]) as $provider) {
            $actionconfig = $provider->actionconfig;
            foreach ($actionconfig as $class => $config) {
                if (!class_exists($class) || $class::get_basename() !== $action) {
                    continue;
                }
                // Other settings, e.g. the temperature, belong to the old model, and the new one may refuse them.
                $keep = ['model', 'endpoint', 'systeminstruction', 'providerid', 'modelextraparams'];
                $settings = array_intersect_key($config['settings'], array_flip($keep));
                $settings['model'] = $newmodel;
                if (isset($settings['endpoint'])) {
                    // Gemini has the model in the address.
                    $settings['endpoint'] = str_replace("/$oldmodel:", "/$newmodel:", $settings['endpoint']);
                }
                $actionconfig[$class]['settings'] = $settings;
            }
            $manager->update_provider_instance($provider, null, $actionconfig);
            add_to_config_log("action_{$action}_model", $oldmodel, $newmodel, $plugin);
        }
    }
}
