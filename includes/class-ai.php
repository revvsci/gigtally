<?php

declare(strict_types=1);

namespace GigTally;

use RuntimeException;

interface Transcription_Provider
{
    public function transcribe(string $path, string $mimeType): array;
}

interface Interpretation_Provider
{
    public function interpret(string $text, array $context): array;
}

final class OpenAI_Transcription_Provider implements Transcription_Provider
{
    public function __construct(private readonly string $apiKey, private readonly string $model)
    {
    }

    public function transcribe(string $path, string $mimeType): array
    {
        $boundary = 'gigtally-' . wp_generate_password(16, false, false);
        $filename = sanitize_file_name(basename($path) ?: 'recording.webm');
        $binary = file_get_contents($path);
        if ($binary === false) {
            throw new RuntimeException('The recording could not be read.');
        }
        $eol = "\r\n";
        $body = '--' . $boundary . $eol;
        $body .= 'Content-Disposition: form-data; name="model"' . $eol . $eol . $this->model . $eol;
        $body .= '--' . $boundary . $eol;
        $body .= 'Content-Disposition: form-data; name="file"; filename="' . $filename . '"' . $eol;
        $body .= 'Content-Type: ' . sanitize_mime_type($mimeType) . $eol . $eol . $binary . $eol;
        $body .= '--' . $boundary . '--' . $eol;

        $response = wp_remote_post('https://api.openai.com/v1/audio/transcriptions', [
            'timeout' => 45,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            ],
            'body' => $body,
            'data_format' => 'body',
        ]);
        return self::decode($response, 'transcription');
    }

    public static function decode(mixed $response, string $operation): array
    {
        if (is_wp_error($response)) {
            throw new RuntimeException('The ' . $operation . ' service is unavailable: ' . $response->get_error_message());
        }
        $status = wp_remote_retrieve_response_code($response);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || ! is_array($decoded)) {
            $message = is_array($decoded) ? ($decoded['error']['message'] ?? '') : '';
            throw new RuntimeException($message ?: 'The ' . $operation . ' service returned an unexpected response.');
        }
        return $decoded;
    }
}

final class OpenAI_Interpretation_Provider implements Interpretation_Provider
{
    public function __construct(private readonly string $apiKey, private readonly string $model)
    {
    }

    public function interpret(string $text, array $context): array
    {
        $schema = [
            'name' => 'gigtally_time_candidates',
            'strict' => true,
            'schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['entries', 'confidence', 'unresolved_fields', 'multiple_work_items'],
                'properties' => [
                    'entries' => [
                        'type' => 'array',
                        'maxItems' => 10,
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['project_id', 'user_id', 'entry_date', 'start_time', 'end_time', 'duration_minutes', 'description', 'billable', 'hourly_rate'],
                            'properties' => [
                                'project_id' => ['type' => ['integer', 'null']],
                                'user_id' => ['type' => ['integer', 'null']],
                                'entry_date' => ['type' => ['string', 'null']],
                                'start_time' => ['type' => ['string', 'null']],
                                'end_time' => ['type' => ['string', 'null']],
                                'duration_minutes' => ['type' => ['integer', 'null']],
                                'description' => ['type' => 'string'],
                                'billable' => ['type' => 'boolean'],
                                'hourly_rate' => ['type' => ['number', 'null']],
                            ],
                        ],
                    ],
                    'confidence' => ['type' => 'number'],
                    'unresolved_fields' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'multiple_work_items' => ['type' => 'boolean'],
                ],
            ],
        ];
        $system = 'You convert a natural-language work description into one or more time-entry candidates. '
            . 'Use only project_id and user_id values present in context. Never invent IDs, rates, or projects. '
            . 'Return one entry for each distinct work item, up to 10 entries, and set multiple_work_items true when there is more than one. '
            . 'Use ISO date and 24-hour HH:MM times. Resolve relative dates using today and timezone. '
            . 'If a required value is genuinely unclear, use null and list that field in unresolved_fields. '
            . 'A duration or both start/end is required. Default billable true. Keep descriptions concise. Context: '
            . wp_json_encode($context);
        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', [
            'timeout' => 45,
            'headers' => ['Authorization' => 'Bearer ' . $this->apiKey, 'Content-Type' => 'application/json'],
            'body' => wp_json_encode([
                'model' => $this->model,
                'temperature' => 0,
                'response_format' => ['type' => 'json_schema', 'json_schema' => $schema],
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $text],
                ],
            ]),
        ]);
        $decoded = OpenAI_Transcription_Provider::decode($response, 'interpretation');
        $content = $decoded['choices'][0]['message']['content'] ?? '';
        $result = json_decode((string) $content, true);
        if (! is_array($result)) {
            throw new RuntimeException('The interpretation service did not return structured time data.');
        }
        return $result;
    }
}

final class AI_Service
{
    public function __construct(private readonly Repository $repository, private readonly Access $access)
    {
    }

    public function transcribe(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            throw new RuntimeException('No usable recording was received.');
        }
        if ((int) ($file['size'] ?? 0) > 15 * MB_IN_BYTES) {
            throw new RuntimeException('Keep recordings under 15 MB.');
        }
        $allowed = ['audio/webm', 'audio/mp4', 'audio/mpeg', 'audio/wav', 'audio/x-m4a', 'video/webm'];
        $mime = sanitize_mime_type((string) ($file['type'] ?? 'audio/webm'));
        if (! in_array($mime, $allowed, true)) {
            throw new RuntimeException('That recording format is not supported.');
        }
        $settings = $this->repository->provider_secret();
        if (empty($settings['openai_api_key'])) {
            throw new RuntimeException('Voice transcription is temporarily unavailable. You can still type your hours.');
        }
        $provider = new OpenAI_Transcription_Provider((string) $settings['openai_api_key'], (string) ($settings['transcription_model'] ?? 'gpt-4o-mini-transcribe'));
        $result = $provider->transcribe((string) $file['tmp_name'], $mime);
        return ['text' => sanitize_textarea_field((string) ($result['text'] ?? ''))];
    }

    public function interpret(string $text): array
    {
        $text = trim(sanitize_textarea_field($text));
        if ($text === '') {
            throw new RuntimeException('Tell GigTally what you worked on.');
        }
        $org = $this->repository->organization() ?? [];
        $context = [
            'today' => wp_date('Y-m-d', null, new \DateTimeZone((string) ($org['timezone'] ?? 'UTC'))),
            'timezone' => $org['timezone'] ?? 'UTC',
            'current_user_id' => get_current_user_id(),
            'projects' => array_values(array_map(static fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'aliases' => $p['aliases'] ?? [], 'status' => $p['status'], 'rate' => $p['default_hourly_rate']], array_filter($this->repository->projects(), static fn (array $project): bool => $project['status'] !== 'archived'))),
            'team' => array_map(static fn ($u) => ['user_id' => (int) $u['user_id'], 'name' => $u['name'], 'rate' => $u['hourly_rate']], $this->repository->team()),
            'default_rate' => $org['default_hourly_rate'] ?? null,
        ];
        $settings = $this->repository->provider_secret();
        $providerName = 'local';
        $model = 'deterministic-v1';
        if (! empty($settings['openai_api_key'])) {
            $providerName = 'openai';
            $model = (string) ($settings['interpretation_model'] ?? 'gpt-4.1-mini');
            $provider = new OpenAI_Interpretation_Provider((string) $settings['openai_api_key'], $model);
            $raw = $provider->interpret($text, $context);
        } else {
            $raw = $this->local_interpret($text, $context);
        }
        $result = $this->validate($raw, $context);
        $this->repository->log_ai($text, $result['entries'], $result['confidence'], $result['unresolved_fields'], $providerName, $model);
        return $result + ['transcript' => $text, 'provider' => $providerName];
    }

    private function validate(array $raw, array $context): array
    {
        $projectMap = [];
        foreach ($context['projects'] as $project) {
            $projectMap[(int) $project['id']] = $project;
        }
        $teamMap = [];
        foreach ($context['team'] as $member) {
            $teamMap[(int) $member['user_id']] = $member;
        }
        $entries = [];
        $unresolved = array_values(array_filter(array_map(static fn (mixed $field): string => sanitize_key((string) $field), (array) ($raw['unresolved_fields'] ?? []))));
        $candidates = array_values(array_filter((array) ($raw['entries'] ?? []), static function (mixed $candidate): bool {
            if (! is_array($candidate)) {
                return false;
            }
            return ! empty($candidate['project_id'])
                || ! empty($candidate['duration_minutes'])
                || ! empty($candidate['start_time'])
                || ! empty($candidate['end_time'])
                || trim((string) ($candidate['description'] ?? '')) !== '';
        }));
        foreach ($candidates as $candidate) {
            $projectId = (int) ($candidate['project_id'] ?? 0);
            $userId = (int) ($candidate['user_id'] ?? get_current_user_id());
            if (! isset($projectMap[$projectId])) {
                $projectId = 0;
                $unresolved[] = 'project_id';
            }
            if (! isset($teamMap[$userId])) {
                $userId = get_current_user_id();
                $unresolved[] = 'user_id';
            }
            $date = (string) ($candidate['entry_date'] ?? $context['today']);
            $dateObject = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (! $dateObject || $dateObject->format('Y-m-d') !== $date) {
                $date = $context['today'];
                $unresolved[] = 'entry_date';
            }
            $minutes = (int) ($candidate['duration_minutes'] ?? 0);
            $start = $this->valid_time($candidate['start_time'] ?? null);
            $end = $this->valid_time($candidate['end_time'] ?? null);
            if ($minutes < 1 && $start && $end) {
                $minutes = max(0, (int) ((strtotime($end) - strtotime($start)) / 60));
            }
            if ($minutes < 1 || $minutes > 1440) {
                $minutes = 0;
                $unresolved[] = 'duration_minutes';
            }
            $projectRate = $projectId ? ($projectMap[$projectId]['rate'] ?? null) : null;
            $memberRate = $teamMap[$userId]['rate'] ?? null;
            $rate = $projectRate !== null ? (float) $projectRate : ($memberRate !== null ? (float) $memberRate : ($context['default_rate'] === null ? null : (float) $context['default_rate']));
            $entries[] = [
                'project_id' => $projectId ?: null,
                'project_name' => $projectId ? $projectMap[$projectId]['name'] : '',
                'project_status' => $projectId ? $projectMap[$projectId]['status'] : '',
                'user_id' => $userId,
                'worker_name' => $teamMap[$userId]['name'] ?? wp_get_current_user()->display_name,
                'entry_date' => $date,
                'start_time' => $start,
                'end_time' => $end,
                'duration_minutes' => $minutes,
                'description' => sanitize_text_field((string) ($candidate['description'] ?? '')),
                'billable' => isset($candidate['billable']) ? (bool) $candidate['billable'] : true,
                'hourly_rate' => $rate,
                'billable_amount' => $rate === null ? null : round(($minutes / 60) * $rate, 2),
            ];
        }
        if (! $entries) {
            return [
                'entries' => [],
                'confidence' => 0.0,
                'unresolved_fields' => ['work_item'],
                'question' => 'I could not find a work item to review. Try including the project, hours, and what you did.',
                'options' => [],
                'multiple_work_items' => false,
                'unsupported_multiple' => false,
                'parse_failed' => true,
            ];
        }
        $unresolved = array_values(array_unique($unresolved));
        $question = null;
        $options = [];
        if (in_array('project_id', $unresolved, true)) {
            $question = 'Which project did you mean?';
            $options = array_slice($context['projects'], 0, 6);
        } elseif (in_array('duration_minutes', $unresolved, true)) {
            $question = 'How long did you work?';
        } elseif (in_array('user_id', $unresolved, true)) {
            $question = 'Who did this work?';
            $options = array_slice($context['team'], 0, 6);
        } elseif (($entries[0]['project_status'] ?? '') === 'completed') {
            $question = ($entries[0]['project_name'] ?? 'This project') . ' is marked complete — log time to it anyway?';
        }
        return [
            'entries' => $entries,
            'confidence' => max(0, min(1, (float) ($raw['confidence'] ?? ($unresolved ? 0.55 : 0.9)))),
            'unresolved_fields' => $unresolved,
            'question' => $question,
            'options' => $options,
            'multiple_work_items' => count($entries) > 1,
            'unsupported_multiple' => false,
            'parse_failed' => false,
        ];
    }

    private function local_interpret(string $text, array $context): array
    {
        $lower = strtolower($text);
        $normalizedText = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/i', ' ', remove_accents($lower)) ?? '') ?? '');
        $projectId = null;
        $bestScore = 0;
        $bestMatches = 0;
        $exactProjectIds = [];
        foreach ($context['projects'] as $project) {
            $names = array_merge([(string) $project['name']], (array) ($project['aliases'] ?? []));
            $score = 0;
            foreach ($names as $candidateName) {
                $name = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/i', ' ', remove_accents(strtolower($candidateName))) ?? '') ?? '');
                $tokens = array_values(array_filter(preg_split('/\s+/', $name) ?: [], static fn ($token) => strlen($token) > 2));
                $candidateScore = $name !== '' && str_contains(' ' . $normalizedText . ' ', ' ' . $name . ' ') ? 100 : count(array_filter($tokens, static fn ($token) => str_contains($normalizedText, $token)));
                if ($candidateScore === 100) {
                    $exactProjectIds[(int) $project['id']] = true;
                }
                $score = max($score, $candidateScore);
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $projectId = (int) $project['id'];
                $bestMatches = 1;
            } elseif ($score > 0 && $score === $bestScore) {
                $bestMatches++;
            }
        }
        if ($bestMatches > 1) {
            $projectId = null;
        }
        if (count($exactProjectIds) > 1) {
            return ['entries' => [], 'confidence' => 1.0, 'unresolved_fields' => ['multiple_work_items'], 'multiple_work_items' => true];
        }
        $userId = get_current_user_id();
        foreach ($context['team'] as $member) {
            $first = strtolower((string) strtok((string) $member['name'], ' '));
            if ($first && preg_match('/\b' . preg_quote($first, '/') . '\b/', $lower)) {
                $userId = (int) $member['user_id'];
                break;
            }
        }
        $date = $context['today'];
        $contextDate = new \DateTimeImmutable($context['today']);
        if (str_contains($lower, 'yesterday')) {
            $date = $contextDate->modify('-1 day')->format('Y-m-d');
        } elseif (preg_match('/last\s+(monday|tuesday|wednesday|thursday|friday|saturday|sunday)/', $lower, $m)) {
            $date = $contextDate->modify('last ' . $m[1])->format('Y-m-d');
        }
        [$minutes, $start, $end] = $this->extract_duration($lower);
        $description = $this->extract_description($text, $context['projects']);
        $unresolved = [];
        if (! $projectId) {
            $unresolved[] = 'project_id';
        }
        if (! $minutes) {
            $unresolved[] = 'duration_minutes';
        }
        return [
            'entries' => [[
                'project_id' => $projectId,
                'user_id' => $userId,
                'entry_date' => $date,
                'start_time' => $start,
                'end_time' => $end,
                'duration_minutes' => $minutes,
                'description' => $description,
                'billable' => ! str_contains($lower, 'non-billable'),
                'hourly_rate' => null,
            ]],
            'confidence' => $unresolved ? 0.58 : 0.9,
            'unresolved_fields' => $unresolved,
            'multiple_work_items' => false,
        ];
    }

    private function extract_duration(string $text): array
    {
        $start = null;
        $end = null;
        if (preg_match('/\b(?:another|an|one)\s+hour\s+and\s+(?:a\s+)?half\b/i', $text)) {
            return [90, null, null];
        }
        if (preg_match('/\bfrom\s+([\w:.]+(?:\s*(?:a\.?m\.?|p\.?m\.?))?)\s+(?:until|to|till|through)\s+([\w:.]+(?:\s*(?:a\.?m\.?|p\.?m\.?))?)/i', $text, $m)) {
            $start = $this->parse_spoken_time($m[1]);
            $end = $this->parse_spoken_time($m[2]);
            if ($start && $end) {
                $startTs = strtotime($start);
                $endTs = strtotime($end);
                if ($endTs <= $startTs) {
                    $endTs += 12 * HOUR_IN_SECONDS;
                    $end = gmdate('H:i', $endTs);
                }
                return [(int) (($endTs - $startTs) / 60), $start, $end];
            }
        }
        if (preg_match('/\b(\d+(?:\.\d+)?)\s*(?:hours?|hrs?)\b/', $text, $m)) {
            return [(int) round((float) $m[1] * 60), null, null];
        }
        if (preg_match('/\b((?:one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)(?:\s+and\s+(?:a\s+)?half)?|half|an?\s+hour)\s+hours?\b|\b(an?\s+hour)\b/i', $text, $m)) {
            $phrase = strtolower(trim($m[1] ?: $m[2]));
            if (str_contains($phrase, 'half') && ! preg_match('/one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve/', $phrase)) {
                return [30, null, null];
            }
            $map = ['one'=>1,'two'=>2,'three'=>3,'four'=>4,'five'=>5,'six'=>6,'seven'=>7,'eight'=>8,'nine'=>9,'ten'=>10,'eleven'=>11,'twelve'=>12];
            $hours = 1.0;
            foreach ($map as $word => $value) {
                if (preg_match('/\b' . $word . '\b/', $phrase)) {
                    $hours = (float) $value;
                    break;
                }
            }
            if (str_contains($phrase, 'half')) {
                $hours += 0.5;
            }
            return [(int) round($hours * 60), null, null];
        }
        return [0, null, null];
    }

    private function parse_spoken_time(string $value): ?string
    {
        $value = strtolower(trim(str_replace('.', '', $value)));
        if ($value === 'noon') {
            return '12:00';
        }
        if ($value === 'midnight') {
            return '00:00';
        }
        $words = ['one'=>'1','two'=>'2','three'=>'3','four'=>'4','five'=>'5','six'=>'6','seven'=>'7','eight'=>'8','nine'=>'9','ten'=>'10','eleven'=>'11','twelve'=>'12','thirty'=>':30','fifteen'=>':15','forty-five'=>':45'];
        foreach ($words as $word => $number) {
            $value = preg_replace('/\b' . preg_quote($word, '/') . '\b/', $number, $value) ?? $value;
        }
        $value = preg_replace('/\s+/', '', $value) ?? $value;
        if (preg_match('/^(\d{1,2})(?::(\d{2}))?(am|pm)?$/', $value, $m)) {
            $hour = (int) $m[1];
            $minute = (int) ($m[2] ?? 0);
            $meridiem = $m[3] ?? '';
            if ($meridiem === 'pm' && $hour < 12) {
                $hour += 12;
            } elseif ($meridiem === 'am' && $hour === 12) {
                $hour = 0;
            }
            return sprintf('%02d:%02d', $hour, $minute);
        }
        return null;
    }

    private function extract_description(string $text, array $projects): string
    {
        if (preg_match('/\b(doing|installing|working on|for)\s+(.+)$/i', $text, $m)) {
            $description = trim($m[2], " .,!\t\n\r\0\x0B");
            foreach ($projects as $project) {
                if (strcasecmp($description, (string) $project['name']) === 0) {
                    return '';
                }
            }
            if (strtolower($m[1]) === 'installing') {
                $description = 'Installing ' . $description;
            }
            return ucfirst($description);
        }
        return '';
    }

    private function valid_time(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d/', $value)) {
            return null;
        }
        return substr($value, 0, 5);
    }
}
