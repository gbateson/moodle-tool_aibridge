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
 * Finds the AI models that the site uses which have been, or will be, shut
 * down by their providers, and what to use instead.
 *
 * It covers the bridge's own providers and Moodle's own AI providers. What it
 * knows comes from a list (presets::get_retiring_models()) and, for OpenAI,
 * from OpenAI itself, which gives the shutdown date of each model.
 *
 * @package    tool_aibridge
 * @copyright  2026 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class models {
    /** The host of OpenAI's API, the only one that says when its models will be shut down. */
    const OPENAI_HOST = 'api.openai.com';

    /** Where OpenAI describes a model. */
    const OPENAI_MODELS_URL = 'https://api.openai.com/v1/models/';

    /** Remind people when a model has this long left, in seconds. */
    const SOON = 14 * DAYSECS;

    /**
     * Is a model being shut down, or does it no longer exist? If so, what can replace it?
     *
     * @param string $model
     * @param string $url the address that requests are sent to. The same model may live longer elsewhere, e.g. on Azure.
     * @param string $capability one of the provider::CAPABILITY_xxx constants, to suggest a model that is not in the list.
     * @param string $usekey the place where it is used (see model_use::get_key()), as another API key may not have the model.
     * @return array|null null if nothing is known to be wrong, or an array of
     *      'time' => int, when it stops, or 0 if it does not exist and the date is not known,
     *      'ended' => bool, has it stopped working?
     *      'rerouted' => bool, does the provider send requests to the new model by itself?
     *      'model' => string, the model to use instead, or '',
     *      'preset' => string, the preset to change to, if the request must change too, or '',
     *      'canchange' => bool, can the bridge make the change?
     */
    public static function get_retirement(string $model, string $url, string $capability = '', string $usekey = ''): ?array {
        $model = strtolower(trim($model));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $listed = presets::get_retiring_models()[$model] ?? null;
        if ($listed && $listed['host'] !== $host) {
            $listed = null;
        }
        $check = ($host === self::OPENAI_HOST) ? (self::get_checks()[$model] ?? []) : [];
        $date = ($check['date'] ?? '') ?: ($listed['date'] ?? '');
        $missing = in_array($usekey, $check['missing'] ?? []);
        if ($date === '' && !$missing) {
            return null;
        }
        $time = ($date === '') ? 0 : self::get_time($date);
        $presets = presets::get_presets();
        $preset = $listed['preset'] ?? '';
        $newmodel = ($preset !== '') ? $presets[$preset]['model'] : ($listed['model'] ?? '');
        if (!$listed && strpos($model, 'ft:') !== 0) {
            // A date from OpenAI, for a model that is not in the list. Fine-tuned models cannot be replaced like this.
            foreach ($presets as $candidate) {
                if ($candidate['capability'] === $capability && $candidate['url'] === trim($url)) {
                    $newmodel = $candidate['model'];
                    break;
                }
            }
        }
        $canchange = ($newmodel !== '' && $newmodel !== $model && empty($listed['manual']));
        if ($canchange && self::has_ended($newmodel, $host, $usekey)) {
            $canchange = false;
            $newmodel = '';
        }
        return [
            'time' => $time,
            'ended' => ($missing || $time <= time()),
            'rerouted' => !empty($listed['rerouted']),
            'model' => ($newmodel === $model) ? '' : $newmodel,
            'preset' => $preset,
            'canchange' => $canchange,
        ];
    }

    /**
     * Has a model already been shut down?
     *
     * @param string $model
     * @param string $host
     * @param string $usekey
     * @return bool
     */
    protected static function has_ended(string $model, string $host, string $usekey): bool {
        $check = ($host === self::OPENAI_HOST) ? (self::get_checks()[$model] ?? []) : [];
        $date = ($check['date'] ?? '') ?: (presets::get_retiring_models()[$model]['date'] ?? '');
        return (in_array($usekey, $check['missing'] ?? []) || ($date !== '' && self::get_time($date) <= time()));
    }

    /**
     * Get the time at which a date starts, in UTC.
     *
     * @param string $date YYYY-MM-DD.
     * @return int
     */
    protected static function get_time(string $date): int {
        return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * Get the places where the site uses a model: the bridge's enabled
     * providers, and the actions of Moodle's own enabled AI providers.
     *
     * @return model_use[] key => use.
     */
    public static function get_uses(): array {
        global $DB;
        $uses = [];
        foreach (core_bridge::get_model_uses() as $use) {
            $uses[$use->get_key()] = $use;
        }
        if (manager::is_external_allowed()) {
            foreach ($DB->get_records(provider::TABLE, ['enabled' => 1], 'id') as $record) {
                $use = model_use::from_provider(new provider($record));
                $uses[$use->get_key()] = $use;
            }
        }
        return $uses;
    }

    /**
     * Get what OpenAI said about its models when it was last asked.
     *
     * @return array model => ['date' => string (YYYY-MM-DD, or ''), 'missing' => string[]]. "missing"
     *      has the keys of the places where the model was said not to exist (see model_use::get_key()).
     */
    protected static function get_checks(): array {
        $checks = json_decode((string) get_config('tool_aibridge', 'modelchecks'), true);
        return is_array($checks) ? $checks : [];
    }

    /**
     * Ask OpenAI when the models that the site uses, and those that would
     * replace them, will be shut down. This costs nothing: no text is generated.
     *
     * @return int how many answers OpenAI gave.
     */
    public static function check(): int {
        $old = self::get_checks();
        $new = [];
        $asked = [];
        foreach (self::get_uses() as $key => $use) {
            if (strtolower((string) parse_url($use->get_url(), PHP_URL_HOST)) !== self::OPENAI_HOST) {
                continue;
            }
            $names = [strtolower($use->get_model()), strtolower($use->get_retirement()['model'] ?? '')];
            foreach (array_filter($names) as $model) {
                // Ask once for each model and API key.
                $question = $model . ' ' . $use->get_apikey();
                if (!array_key_exists($question, $asked)) {
                    $asked[$question] = self::ask_openai($model, $use);
                }
                $new[$model] = $new[$model] ?? ['date' => '', 'missing' => []];
                if ($asked[$question] === null) {
                    // OpenAI gave no clear answer, so keep what it said before.
                    $date = $old[$model]['date'] ?? '';
                    $missing = in_array($key, $old[$model]['missing'] ?? []);
                } else {
                    ['date' => $date, 'missing' => $missing] = $asked[$question];
                }
                if ($date !== '') {
                    $new[$model]['date'] = $date;
                }
                if ($missing) {
                    $new[$model]['missing'][] = $key;
                }
            }
        }
        set_config('modelchecks', json_encode($new), 'tool_aibridge');
        return count(array_filter($asked));
    }

    /**
     * Ask OpenAI about one model.
     *
     * @param string $model
     * @param model_use $use whose API key to use.
     * @return array|null ['date' => string, 'missing' => bool], or null if there was no clear answer.
     */
    protected static function ask_openai(string $model, model_use $use): ?array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $apikey = $use->get_apikey();
        if ($apikey === '') {
            return null;
        }
        $curl = new \curl();
        $headers = ['Authorization: Bearer ' . $apikey];
        if ($use->get_organisation() !== '') {
            $headers[] = 'OpenAI-Organization: ' . $use->get_organisation();
        }
        $curl->setHeader($headers);
        $reply = $curl->get(self::OPENAI_MODELS_URL . rawurlencode($model), [], [
            'CURLOPT_CONNECTTIMEOUT' => caller::CONNECT_TIMEOUT,
            'CURLOPT_TIMEOUT' => 30,
        ]);
        $data = $curl->get_errno() ? null : json_decode((string) $reply, true);
        if (!is_array($data)) {
            return null;
        }
        if (($data['error']['code'] ?? '') === 'model_not_found') {
            return ['date' => '', 'missing' => true];
        }
        if (strtolower((string) ($data['id'] ?? '')) !== $model) {
            return null;
        }
        $date = (string) ($data['shutdown_date'] ?? '');
        return ['date' => preg_match('/^\d{4}-\d\d-\d\d$/', $date) ? $date : '', 'missing' => false];
    }

    /**
     * After a request fails, say so if the reason is that the model has been
     * shut down, and what to do. If OpenAI says that a model does not exist,
     * remember that, so that the providers page warns about it.
     *
     * @param response $response a failed response.
     * @param model_use[] $uses the models that may have been used.
     * @return response
     */
    public static function explain_failure(response $response, array $uses): response {
        $error = $response->get_error();
        foreach ($uses as $use) {
            $model = strtolower($use->get_model());
            if (
                $model !== '' && stripos($error, $model) !== false
                    && preg_match('/does not exist|model_not_found/i', $error)
                    && strtolower((string) parse_url($use->get_url(), PHP_URL_HOST)) === self::OPENAI_HOST
            ) {
                $checks = self::get_checks();
                $checks[$model] = $checks[$model] ?? ['date' => '', 'missing' => []];
                if (!in_array($use->get_key(), $checks[$model]['missing'])) {
                    $checks[$model]['missing'][] = $use->get_key();
                    set_config('modelchecks', json_encode($checks), 'tool_aibridge');
                }
            }
            $retirement = $use->get_retirement();
            if ($retirement && $retirement['ended'] && !$retirement['rerouted']) {
                return $response->set_error(trim($error . ' ' . $use->get_warning() . ' ' .
                    get_string('modelwheretochange', 'tool_aibridge')));
            }
        }
        return $response;
    }

    /**
     * Tell people about the models that they use which are being shut down:
     * administrators about the site's, and other owners about their own. Each
     * person is told when it is first known, when little time is left, and
     * when the model has stopped. If the site allows it, models that have
     * stopped are changed.
     *
     * @return int how many messages were sent.
     */
    public static function notify(): int {
        global $DB;
        $old = json_decode((string) get_config('tool_aibridge', 'modelnotices'), true);
        $old = is_array($old) ? $old : [];
        $new = [];
        $lines = [];
        $autochange = (bool) get_config('tool_aibridge', 'autochangemodels');
        foreach (self::get_uses() as $key => $use) {
            $retirement = $use->get_retirement();
            if (!$retirement) {
                continue;
            }
            $warning = $use->get_warning();
            // A model without a date may exist, but not be available with this API key, so people must decide.
            if ($autochange && $retirement['ended'] && $retirement['time'] && $retirement['canchange']) {
                $use->change();
                $warning .= ' ' . get_string('modelautochanged', 'tool_aibridge', $retirement['model']);
            } else {
                $stage = $retirement['ended'] ? 'ended' : (($retirement['time'] - time() <= self::SOON) ? 'soon' : 'known');
                $new[$key] = $use->get_model() . ' ' . $stage;
                if (($old[$key] ?? '') === $new[$key]) {
                    continue;
                }
            }
            foreach ($use->get_recipients() as $userid) {
                $lines[$userid][] = $warning;
            }
        }
        set_config('modelnotices', json_encode($new), 'tool_aibridge');

        $count = 0;
        $url = new \moodle_url('/admin/tool/aibridge/index.php');
        foreach ($lines as $userid => $warnings) {
            $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0]);
            if (!$user) {
                continue;
            }
            $message = new \core\message\message();
            $message->component = 'tool_aibridge';
            $message->name = 'modelretiring';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string('modelnoticesubject', 'tool_aibridge');
            $message->fullmessage = implode("\n\n", $warnings) . "\n\n" . $url->out(false);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '<ul><li>' . implode('</li><li>', array_map('s', $warnings)) . '</li></ul>' .
                \html_writer::link($url, get_string('providers', 'tool_aibridge'));
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('providers', 'tool_aibridge');
            if (message_send($message)) {
                $count++;
            }
        }
        return $count;
    }
}
