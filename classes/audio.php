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
 * Work out what kind of audio a provider sent back.
 *
 * @package    tool_aibridge
 * @copyright  2026 Gordon Bateson
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class audio {
    /** Sample rate of raw PCM audio, if the provider does not say (Gemini uses 24 kHz). */
    const DEFAULT_PCM_RATE = 24000;

    /**
     * Work out what kind of audio this is, from its first bytes. Raw PCM
     * samples (audio/L16 or audio/pcm) are given a WAV header.
     *
     * @param string $audio
     * @param string $mimetype the MIME type the provider gave, if any.
     * @return array [string $audio, string $extension, string $mimetype]
     * @throws \moodle_exception if this is not audio.
     */
    public static function identify(string $audio, string $mimetype = ''): array {
        $start = substr($audio, 0, 12);
        // Raw PCM samples can start with the same bytes as an MP3 frame, e.g. quiet sound (0xFFFF is -1).
        $ispcm = (bool) preg_match('#^audio/(L16|pcm)\b#i', $mimetype);
        if (
            strncmp($start, 'ID3', 3) === 0 || (!$ispcm && strlen($start) > 1 && ord($start[0]) === 0xFF
                && (ord($start[1]) & 0xE0) === 0xE0)
        ) {
            return [$audio, 'mp3', 'audio/mpeg'];
        }
        if (strncmp($start, 'RIFF', 4) === 0 && substr($start, 8, 4) === 'WAVE') {
            return [$audio, 'wav', 'audio/wav'];
        }
        if (strncmp($start, 'OggS', 4) === 0) {
            return [$audio, 'ogg', 'audio/ogg'];
        }
        if (strncmp($start, 'fLaC', 4) === 0) {
            return [$audio, 'flac', 'audio/flac'];
        }
        if (substr($start, 4, 4) === 'ftyp') {
            return [$audio, 'm4a', 'audio/mp4'];
        }
        if (strncmp($start, "\x1A\x45\xDF\xA3", 4) === 0) {
            return [$audio, 'webm', 'audio/webm'];
        }
        if ($ispcm) {
            $rate = preg_match('/rate=(\d+)/i', $mimetype, $matches) ? (int) $matches[1] : self::DEFAULT_PCM_RATE;
            return [self::pcm_to_wav($audio, $rate), 'wav', 'audio/wav'];
        }
        // The text of a JSON or HTML reply, e.g. an error page, is not audio.
        throw new \moodle_exception('errornotaudio', 'tool_aibridge');
    }

    /**
     * Find the MIME type next to the audio data in a JSON reply, e.g.
     * Gemini's "inlineData": {"mimeType": "audio/L16;codec=pcm;rate=24000", "data": "..."}.
     *
     * @param array $decoded the decoded JSON reply.
     * @param string $path the return path of the audio data.
     * @return string the MIME type, or '' if there is none.
     */
    public static function find_mimetype(array $decoded, string $path): string {
        $keys = array_map('trim', explode(',', $path));
        array_pop($keys);
        $parent = $keys ? caller::extract_by_path($decoded, implode(',', $keys)) : $decoded;
        if (is_array($parent)) {
            foreach (['mimeType', 'mime_type', 'mimetype', 'contentType', 'content_type'] as $key) {
                if (isset($parent[$key]) && is_string($parent[$key])) {
                    return $parent[$key];
                }
            }
        }
        return '';
    }

    /**
     * Add a WAV header to raw 16-bit little-endian mono PCM samples.
     *
     * @param string $pcm
     * @param int $rate samples per second.
     * @return string the WAV file.
     */
    public static function pcm_to_wav(string $pcm, int $rate): string {
        $channels = 1;
        $bits = 16;
        $blockalign = $channels * $bits / 8;
        $length = strlen($pcm);
        return 'RIFF' . pack('V', 36 + $length) . 'WAVE' .
                'fmt ' . pack('VvvVVvv', 16, 1, $channels, $rate, $rate * $blockalign, $blockalign, $bits) .
                'data' . pack('V', $length) . $pcm;
    }

    /**
     * Join pieces of audio into one, e.g. the lines of a conversation.
     * WAV pieces must have the same sample rate, channels and bits; a pause is
     * put between them. MP3 pieces are joined frame by frame, with no pause.
     *
     * @param array $pieces each [string $audio, string $extension, string $mimetype].
     * @param int $pause the pause between pieces, in milliseconds (WAV only).
     * @return array [string $audio, string $extension, string $mimetype]
     * @throws \moodle_exception if the pieces cannot be joined.
     */
    public static function join(array $pieces, int $pause = 400): array {
        $pieces = array_values($pieces);
        if (empty($pieces)) {
            throw new \moodle_exception('errornotaudio', 'tool_aibridge');
        }
        if (count($pieces) == 1) {
            return $pieces[0];
        }
        $extensions = array_unique(array_column($pieces, 1));
        if ($extensions === ['wav']) {
            $format = null;
            $data = '';
            foreach ($pieces as $i => $piece) {
                [$fmt, $pcm] = self::read_wav($piece[0]);
                if ($format === null) {
                    $format = $fmt;
                } else if ($fmt != $format) {
                    throw new \moodle_exception('erroraudiomismatch', 'tool_aibridge');
                }
                if ($i > 0 && $pause > 0) {
                    $bytes = (int) round($format['rate'] * $pause / 1000) * $format['blockalign'];
                    $data .= str_repeat("\0", $bytes);
                }
                $data .= $pcm;
            }
            return [self::make_wav($data, $format), 'wav', 'audio/wav'];
        }
        if ($extensions === ['mp3']) {
            $data = '';
            foreach ($pieces as $piece) {
                $data .= self::strip_id3($piece[0]);
            }
            return [$data, 'mp3', 'audio/mpeg'];
        }
        throw new \moodle_exception('erroraudiomismatch', 'tool_aibridge');
    }

    /**
     * Read the format and samples of a WAV file.
     *
     * @param string $wav
     * @return array [array $format (channels, rate, bits, blockalign, audioformat), string $samples]
     * @throws \moodle_exception if this is not a WAV file.
     */
    public static function read_wav(string $wav): array {
        if (strncmp($wav, 'RIFF', 4) !== 0 || substr($wav, 8, 4) !== 'WAVE') {
            throw new \moodle_exception('errornotaudio', 'tool_aibridge');
        }
        $format = null;
        $samples = null;
        $offset = 12;
        $length = strlen($wav);
        while ($offset + 8 <= $length) {
            $id = substr($wav, $offset, 4);
            $size = unpack('V', substr($wav, $offset + 4, 4))[1];
            if ($id === 'fmt ') {
                $fmt = unpack('vaudioformat/vchannels/Vrate/Vbyterate/vblockalign/vbits', substr($wav, $offset + 8, 16));
                $format = [
                    'audioformat' => $fmt['audioformat'],
                    'channels' => $fmt['channels'],
                    'rate' => $fmt['rate'],
                    'bits' => $fmt['bits'],
                    'blockalign' => $fmt['blockalign'],
                ];
            } else if ($id === 'data') {
                // Some streamed WAV files give the data size as 0 or as too big.
                $available = $length - $offset - 8;
                $samples = substr($wav, $offset + 8, ($size > 0 && $size <= $available) ? $size : $available);
                break;
            }
            $offset += 8 + $size + ($size % 2);
        }
        if ($format === null || $samples === null) {
            throw new \moodle_exception('errornotaudio', 'tool_aibridge');
        }
        return [$format, $samples];
    }

    /**
     * Make a WAV file from samples.
     *
     * @param string $samples
     * @param array $format channels, rate, bits, blockalign, audioformat.
     * @return string
     */
    public static function make_wav(string $samples, array $format): string {
        $length = strlen($samples);
        $byterate = $format['rate'] * $format['blockalign'];
        return 'RIFF' . pack('V', 36 + $length) . 'WAVE' .
            'fmt ' . pack(
                'VvvVVvv',
                16,
                $format['audioformat'],
                $format['channels'],
                $format['rate'],
                $byterate,
                $format['blockalign'],
                $format['bits']
            ) .
            'data' . pack('V', $length) . $samples;
    }

    /**
     * Remove the ID3 tags from an MP3 file, so that MP3 files can be joined.
     *
     * @param string $mp3
     * @return string
     */
    public static function strip_id3(string $mp3): string {
        if (strncmp($mp3, 'ID3', 3) === 0 && strlen($mp3) > 10) {
            // The size is four "syncsafe" bytes, of 7 bits each.
            $bytes = array_values(unpack('C4', substr($mp3, 6, 4)));
            $size = ($bytes[0] << 21) | ($bytes[1] << 14) | ($bytes[2] << 7) | $bytes[3];
            $mp3 = substr($mp3, 10 + $size);
        }
        if (strlen($mp3) > 128 && substr($mp3, -128, 3) === 'TAG') {
            $mp3 = substr($mp3, 0, -128);
        }
        return $mp3;
    }

    /**
     * Get the length of a piece of audio. For MP3, the bit rate of the first
     * frame is used, so the length of variable-bit-rate audio is only roughly right.
     *
     * @param string $audio
     * @param string $extension "wav" or "mp3".
     * @return float seconds, or 0 if the length cannot be found.
     */
    public static function get_duration(string $audio, string $extension): float {
        if ($extension === 'wav') {
            try {
                [$format, $samples] = self::read_wav($audio);
            } catch (\moodle_exception $e) {
                return 0.0;
            }
            $byterate = $format['rate'] * $format['blockalign'];
            return $byterate ? strlen($samples) / $byterate : 0.0;
        }
        if ($extension === 'mp3') {
            $mp3 = self::strip_id3($audio);
            $length = strlen($mp3);
            // MPEG-1 Layer III bit rates, in kbit/s.
            $bitrates = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0];
            $offset = strpos($mp3, "\xFF");
            while ($offset !== false && $offset + 4 <= $length) {
                if ((ord($mp3[$offset + 1]) & 0xE0) === 0xE0) {
                    $header = unpack('N', substr($mp3, $offset, 4))[1];
                    $bitrate = $bitrates[($header >> 12) & 0xF];
                    if ($bitrate) {
                        return ($length - $offset) * 8 / ($bitrate * 1000);
                    }
                }
                $offset = strpos($mp3, "\xFF", $offset + 1);
            }
        }
        return 0.0;
    }

    /**
     * Make WebVTT subtitles for pieces of audio that are played one after another.
     *
     * @param array $cues each [float $seconds, string $text].
     * @param int $pause the pause between pieces, in milliseconds.
     * @return string
     */
    public static function make_captions(array $cues, int $pause = 0): string {
        $lines = ['WEBVTT', ''];
        $start = 0.0;
        foreach (array_values($cues) as $i => $cue) {
            [$seconds, $text] = $cue;
            if ($i > 0) {
                $start += $pause / 1000;
            }
            $end = $start + $seconds;
            $lines[] = $i + 1;
            $lines[] = self::format_time($start) . ' --> ' . self::format_time($end);
            $lines[] = trim(preg_replace('/\s+/', ' ', $text));
            $lines[] = '';
            $start = $end;
        }
        return implode("\n", $lines);
    }

    /**
     * Format a time for WebVTT, e.g. 00:01:23.456.
     *
     * @param float $seconds
     * @return string
     */
    public static function format_time(float $seconds): string {
        $ms = (int) round($seconds * 1000);
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
