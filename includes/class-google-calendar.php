<?php

declare(strict_types=1);

namespace GigTally;

use RuntimeException;

final class Google_Calendar
{
    private const TOKEN_META = '_gigtally_google_calendar_token_v1';
    private const CONNECTED_META = '_gigtally_google_calendar_connected_at';
    private const LAST_SYNC_META = '_gigtally_google_calendar_last_sync';
    private const LAST_RESULT_META = '_gigtally_google_calendar_last_result';
    private const LAST_ERROR_META = '_gigtally_google_calendar_last_error';
    private const CRON_HOOK = 'gigtally_google_calendar_sync';
    private const SCOPE = 'openid email https://www.googleapis.com/auth/calendar.events.owned.readonly https://www.googleapis.com/auth/gmail.metadata';

    public function __construct(private readonly Repository $repository)
    {
    }

    public function register(): void
    {
        add_action('template_redirect', [$this, 'dispatch'], -15);
        add_action(self::CRON_HOOK, [$this, 'sync_connected_users']);
        if (! wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public static function callback_url(): string
    {
        return home_url('/gigtally/google-calendar/callback/');
    }

    public function dispatch(): void
    {
        $path = $this->relative_path();
        if ($path === 'gigtally/google-calendar/connect') {
            $this->connect();
        }
        if ($path === 'gigtally/google-calendar/callback') {
            $this->callback();
        }
    }

    public function status(): array
    {
        $userId = get_current_user_id();
        $config = self::config();
        $token = $userId ? $this->load_token($userId) : null;
        $connected = is_array($token) && ! empty($token['refresh_token']);
        $scope = $connected ? (string) ($token['scope'] ?? '') : '';
        $lastResult = $userId ? get_user_meta($userId, self::LAST_RESULT_META, true) : [];
        $lastResult = is_array($lastResult) ? $lastResult : ['calendar_created' => (int) $lastResult, 'email_created' => 0];
        return [
            'configured' => $config['client_id'] !== '' && $config['client_secret'] !== '',
            'connected' => $connected,
            'account_email' => $connected ? sanitize_email((string) ($token['account_email'] ?? '')) : '',
            'connected_at' => $userId ? (string) get_user_meta($userId, self::CONNECTED_META, true) : '',
            'last_sync' => $userId ? (string) get_user_meta($userId, self::LAST_SYNC_META, true) : '',
            'last_result' => $lastResult,
            'last_error' => $userId ? sanitize_text_field((string) get_user_meta($userId, self::LAST_ERROR_META, true)) : '',
            'automatic' => true,
            'lookback_days' => 7,
            'calendar_enabled' => str_contains($scope, 'calendar.events.owned.readonly'),
            'gmail_enabled' => str_contains($scope, 'gmail.metadata'),
            'connect_url' => $userId && $config['client_id'] !== '' && $config['client_secret'] !== ''
                ? wp_nonce_url(home_url('/gigtally/google-calendar/connect/'), 'gigtally_google_calendar_connect_' . $userId)
                : '',
            'callback_url' => self::callback_url(),
        ];
    }

    public function sync_current_user(): array
    {
        $userId = get_current_user_id();
        if ($userId < 1) {
            throw new RuntimeException('Sign in before syncing Google activity.');
        }
        return $this->sync_user($userId, $this->repository);
    }

    public function disconnect_current_user(): array
    {
        $userId = get_current_user_id();
        if ($userId < 1) {
            throw new RuntimeException('Sign in before disconnecting Google activity.');
        }
        $token = $this->load_token($userId);
        $credential = is_array($token) ? (string) ($token['refresh_token'] ?? $token['access_token'] ?? '') : '';
        if ($credential !== '') {
            wp_remote_post('https://oauth2.googleapis.com/revoke', [
                'timeout' => 15,
                'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
                'body' => ['token' => $credential],
            ]);
        }
        foreach ([self::TOKEN_META, self::CONNECTED_META, self::LAST_SYNC_META, self::LAST_RESULT_META, self::LAST_ERROR_META] as $key) {
            delete_user_meta($userId, $key);
        }
        $this->repository->audit('google_activity.disconnected', 'user', $userId);
        return $this->status();
    }

    public function sync_connected_users(): void
    {
        $userIds = get_users([
            'meta_key' => self::TOKEN_META,
            'fields' => 'ids',
            'number' => 1000,
        ]);
        $originalUserId = get_current_user_id();
        foreach ($userIds as $userId) {
            $userId = (int) $userId;
            if ($userId < 1) {
                continue;
            }
            wp_set_current_user($userId);
            $access = new Access();
            if (! $access->organization_id()) {
                continue;
            }
            $repository = new Repository($access, new PDF_Service());
            try {
                $this->sync_user($userId, $repository);
            } catch (\Throwable $e) {
                update_user_meta($userId, self::LAST_ERROR_META, substr(sanitize_text_field($e->getMessage()), 0, 500));
            }
        }
        wp_set_current_user($originalUserId);
    }

    private function connect(): never
    {
        if (! is_user_logged_in()) {
            wp_safe_redirect(home_url('/gigtally/login/'));
            exit;
        }
        $userId = get_current_user_id();
        if (! wp_verify_nonce(sanitize_text_field((string) ($_GET['_wpnonce'] ?? '')), 'gigtally_google_calendar_connect_' . $userId)) {
            $this->redirect_with_error('That Google activity connection link expired. Try again from Settings.');
        }
        $config = self::config();
        if ($config['client_id'] === '' || $config['client_secret'] === '') {
            $this->redirect_with_error('Google activity access has not been configured by the GigTally administrator.');
        }
        $state = bin2hex(random_bytes(32));
        set_transient('gigtally_calendar_state_' . hash('sha256', $state), ['user_id' => $userId], 15 * MINUTE_IN_SECONDS);
        $url = add_query_arg([
            'client_id' => $config['client_id'],
            'redirect_uri' => self::callback_url(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'access_type' => 'offline',
            'include_granted_scopes' => 'true',
            'prompt' => 'consent',
            'state' => $state,
            'login_hint' => wp_get_current_user()->user_email,
        ], 'https://accounts.google.com/o/oauth2/v2/auth');
        wp_redirect(esc_url_raw($url), 302, 'GigTally');
        exit;
    }

    private function callback(): never
    {
        try {
            if (! is_user_logged_in()) {
                throw new RuntimeException('Sign in to GigTally before connecting Google Calendar.');
            }
            if (! empty($_GET['error'])) {
                throw new RuntimeException('Google activity was not connected.');
            }
            $state = sanitize_text_field((string) ($_GET['state'] ?? ''));
            $stateKey = 'gigtally_calendar_state_' . hash('sha256', $state);
            $stored = $state === '' ? false : get_transient($stateKey);
            delete_transient($stateKey);
            if (! is_array($stored) || (int) ($stored['user_id'] ?? 0) !== get_current_user_id()) {
                throw new RuntimeException('That Google activity connection expired. Try again from Settings.');
            }
            $code = sanitize_text_field((string) ($_GET['code'] ?? ''));
            if ($code === '') {
                throw new RuntimeException('Google did not return an authorization code.');
            }
            $config = self::config();
            $response = wp_remote_post('https://oauth2.googleapis.com/token', [
                'timeout' => 20,
                'body' => [
                    'code' => $code,
                    'client_id' => $config['client_id'],
                    'client_secret' => $config['client_secret'],
                    'redirect_uri' => self::callback_url(),
                    'grant_type' => 'authorization_code',
                ],
            ]);
            $token = $this->json_response($response, 'Google could not complete the activity connection.');
            if (empty($token['access_token'])) {
                throw new RuntimeException('Google did not return activity access.');
            }
            $scope = (string) ($token['scope'] ?? '');
            if (! str_contains($scope, 'https://www.googleapis.com/auth/calendar.events.owned.readonly') || ! str_contains($scope, 'https://www.googleapis.com/auth/gmail.metadata')) {
                throw new RuntimeException('Calendar and Gmail read-only permissions are required for this pilot.');
            }
            $identityResponse = wp_remote_get('https://openidconnect.googleapis.com/v1/userinfo', [
                'timeout' => 15,
                'headers' => ['Authorization' => 'Bearer ' . $token['access_token']],
            ]);
            $identity = $this->json_response($identityResponse, 'Google could not verify the connected Calendar account.');
            $email = sanitize_email((string) ($identity['email'] ?? ''));
            $currentEmail = sanitize_email((string) wp_get_current_user()->user_email);
            if ($email === '' || strcasecmp($email, $currentEmail) !== 0 || empty($identity['email_verified'])) {
                throw new RuntimeException('Connect the same Google email address you use for GigTally.');
            }
            $existing = $this->load_token(get_current_user_id()) ?: [];
            $refreshToken = (string) ($token['refresh_token'] ?? $existing['refresh_token'] ?? '');
            if ($refreshToken === '') {
                throw new RuntimeException('Google did not provide background activity access. Revoke GigTally in your Google Account and connect again.');
            }
            $payload = [
                'access_token' => (string) $token['access_token'],
                'refresh_token' => $refreshToken,
                'expires_at' => time() + max(60, (int) ($token['expires_in'] ?? 3600)),
                'scope' => $scope,
                'account_email' => $email,
                'account_sub' => sanitize_text_field((string) ($identity['sub'] ?? '')),
            ];
            update_user_meta(get_current_user_id(), self::TOKEN_META, $this->encrypt($payload));
            update_user_meta(get_current_user_id(), self::CONNECTED_META, current_time('mysql', true));
            delete_user_meta(get_current_user_id(), self::LAST_ERROR_META);
            $this->repository->audit('google_activity.connected', 'user', get_current_user_id(), ['account_email' => $email]);
            try {
                $result = $this->sync_current_user();
                wp_safe_redirect(add_query_arg([
                    'calendar' => 'connected',
                    'created' => (int) ($result['created'] ?? 0),
                    'email_created' => (int) ($result['email']['created'] ?? 0),
                ], home_url('/gigtally/')));
                exit;
            } catch (\Throwable $e) {
                update_user_meta(get_current_user_id(), self::LAST_ERROR_META, substr(sanitize_text_field($e->getMessage()), 0, 500));
                wp_safe_redirect(add_query_arg('calendar', 'connected_sync_failed', home_url('/gigtally/')));
                exit;
            }
        } catch (RuntimeException $e) {
            $this->redirect_with_error($e->getMessage());
        }
    }

    private function sync_user(int $userId, Repository $repository): array
    {
        $token = $this->load_token($userId);
        if (! is_array($token) || empty($token['refresh_token'])) {
            throw new RuntimeException('Google activity is not connected.');
        }
        $token = $this->fresh_token($userId, $token);
        $organization = $repository->organization();
        if (! $organization) {
            throw new RuntimeException('Finish GigTally setup before syncing Google activity.');
        }
        $timezoneName = in_array((string) $organization['timezone'], timezone_identifiers_list(), true)
            ? (string) $organization['timezone']
            : 'UTC';
        $timezone = new \DateTimeZone($timezoneName);
        $calendar = $this->sync_calendar($repository, $token, $timezone);
        $email = $this->sync_gmail($repository, $token, $timezone);
        $created = (int) $calendar['created'] + (int) $email['created'];
        update_user_meta($userId, self::LAST_SYNC_META, current_time('mysql', true));
        update_user_meta($userId, self::LAST_RESULT_META, [
            'calendar_created' => (int) $calendar['created'],
            'email_created' => (int) $email['created'],
            'email_updated' => (int) $email['updated'],
        ]);
        delete_user_meta($userId, self::LAST_ERROR_META);
        $repository->audit('google_activity.synced', 'user', $userId, [
            'calendar' => $calendar,
            'email' => $email,
        ]);
        return [
            'created' => $created,
            'calendar' => $calendar,
            'email' => $email,
        ];
    }

    private function sync_calendar(Repository $repository, array $token, \DateTimeZone $timezone): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $params = [
            'singleEvents' => 'true',
            'showDeleted' => 'false',
            'orderBy' => 'startTime',
            'timeMin' => $now->modify('-7 days')->format(DATE_RFC3339),
            'timeMax' => $now->format(DATE_RFC3339),
            'maxResults' => 2500,
        ];
        $events = [];
        $pageToken = '';
        do {
            if ($pageToken !== '') {
                $params['pageToken'] = $pageToken;
            }
            $response = wp_remote_get(add_query_arg($params, 'https://www.googleapis.com/calendar/v3/calendars/primary/events'), [
                'timeout' => 25,
                'headers' => ['Authorization' => 'Bearer ' . $token['access_token']],
            ]);
            $page = $this->json_response($response, 'Google Calendar could not be checked right now.');
            $events = array_merge($events, is_array($page['items'] ?? null) ? $page['items'] : []);
            $pageToken = sanitize_text_field((string) ($page['nextPageToken'] ?? ''));
        } while ($pageToken !== '' && count($events) < 5000);

        $created = 0;
        $duplicates = 0;
        $ignored = 0;
        foreach ($events as $event) {
            if (! is_array($event) || ($event['status'] ?? '') === 'cancelled' || ($event['transparency'] ?? '') === 'transparent') {
                $ignored++;
                continue;
            }
            $declined = false;
            foreach ((array) ($event['attendees'] ?? []) as $attendee) {
                if (! empty($attendee['self']) && ($attendee['responseStatus'] ?? '') === 'declined') {
                    $declined = true;
                    break;
                }
            }
            $startValue = (string) ($event['start']['dateTime'] ?? '');
            $endValue = (string) ($event['end']['dateTime'] ?? '');
            if ($declined || $startValue === '' || $endValue === '') {
                $ignored++;
                continue;
            }
            try {
                $start = new \DateTimeImmutable($startValue);
                $end = new \DateTimeImmutable($endValue);
            } catch (\Throwable) {
                $ignored++;
                continue;
            }
            $duration = (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60);
            if ($duration < 1 || $duration > 1440 || $end->getTimestamp() > $now->getTimestamp()) {
                $ignored++;
                continue;
            }
            $summary = sanitize_text_field((string) ($event['summary'] ?? 'Calendar event')) ?: 'Calendar event';
            $project = $repository->match_active_project($summary);
            $eventId = sanitize_text_field((string) ($event['id'] ?? ''));
            if ($eventId === '') {
                $ignored++;
                continue;
            }
            $reference = 'google_calendar:' . hash('sha256', (string) ($token['account_sub'] ?? $token['account_email'] ?? '') . ':' . $eventId . ':' . $startValue);
            $saved = $repository->save_calendar_suggestion([
                'project_id' => $project['id'] ?? null,
                'entry_date' => $start->setTimezone($timezone)->format('Y-m-d'),
                'duration_minutes' => $duration,
                'description' => $summary,
                'source_reference' => $reference,
                'source_context' => [
                    'provider' => 'google_calendar',
                    'calendar_id' => 'primary',
                    'event_start' => $start->format(DATE_RFC3339),
                    'event_end' => $end->format(DATE_RFC3339),
                ],
                'confidence' => $project ? 0.8 : 0.55,
            ]);
            ! empty($saved['created']) ? $created++ : $duplicates++;
        }
        return [
            'events_checked' => count($events),
            'created' => $created,
            'duplicates_skipped' => $duplicates,
            'ignored' => $ignored,
        ];
    }

    private function sync_gmail(Repository $repository, array $token, \DateTimeZone $timezone): array
    {
        $listResponse = wp_remote_get(add_query_arg([
            'labelIds' => 'SENT',
            'maxResults' => 50,
            'includeSpamTrash' => 'false',
        ], 'https://gmail.googleapis.com/gmail/v1/users/me/threads'), [
            'timeout' => 25,
            'headers' => ['Authorization' => 'Bearer ' . $token['access_token']],
        ]);
        $list = $this->json_response($listResponse, 'Gmail activity could not be checked right now.');
        $threads = is_array($list['threads'] ?? null) ? array_slice($list['threads'], 0, 50) : [];
        $groups = [];
        $ignored = 0;
        $messagesChecked = 0;
        $cutoff = time() - 7 * DAY_IN_SECONDS;
        foreach ($threads as $threadRef) {
            $threadId = sanitize_text_field((string) ($threadRef['id'] ?? ''));
            if ($threadId === '') {
                $ignored++;
                continue;
            }
            $url = add_query_arg([
                'format' => 'metadata',
                'metadataHeaders' => 'Subject',
            ], 'https://gmail.googleapis.com/gmail/v1/users/me/threads/' . rawurlencode($threadId));
            try {
                $threadResponse = wp_remote_get($url, [
                    'timeout' => 15,
                    'headers' => ['Authorization' => 'Bearer ' . $token['access_token']],
                ]);
                $thread = $this->json_response($threadResponse, 'One Gmail thread could not be checked.');
            } catch (RuntimeException) {
                $ignored++;
                continue;
            }
            foreach ((array) ($thread['messages'] ?? []) as $message) {
                if (! is_array($message) || ! in_array('SENT', (array) ($message['labelIds'] ?? []), true)) {
                    continue;
                }
                $sentAt = (int) floor(((int) ($message['internalDate'] ?? 0)) / 1000);
                if ($sentAt < $cutoff || $sentAt > time() + 300) {
                    $ignored++;
                    continue;
                }
                $subject = $this->gmail_subject((array) ($message['payload']['headers'] ?? []));
                $date = (new \DateTimeImmutable('@' . $sentAt))->setTimezone($timezone)->format('Y-m-d');
                $key = $threadId . ':' . $date;
                if (! isset($groups[$key])) {
                    $groups[$key] = [
                        'thread_id' => $threadId,
                        'date' => $date,
                        'subject' => $subject,
                        'count' => 0,
                        'first' => $sentAt,
                        'last' => $sentAt,
                    ];
                }
                $groups[$key]['count']++;
                $groups[$key]['first'] = min((int) $groups[$key]['first'], $sentAt);
                $groups[$key]['last'] = max((int) $groups[$key]['last'], $sentAt);
                if ($groups[$key]['subject'] === 'Email correspondence' && $subject !== 'Email correspondence') {
                    $groups[$key]['subject'] = $subject;
                }
                $messagesChecked++;
            }
        }

        $created = 0;
        $updated = 0;
        $duplicates = 0;
        foreach ($groups as $group) {
            $count = (int) $group['count'];
            $minutes = min(60, 10 + max(0, $count - 1) * 5);
            $subject = (string) $group['subject'];
            $description = 'Email correspondence: ' . $subject;
            if ($count > 1) {
                $description .= " ({$count} sent messages)";
            }
            $project = $repository->match_active_project($subject);
            $reference = 'google_gmail:' . hash('sha256', (string) ($token['account_sub'] ?? $token['account_email'] ?? '') . ':' . $group['thread_id'] . ':' . $group['date']);
            $saved = $repository->save_email_suggestion([
                'project_id' => $project['id'] ?? null,
                'entry_date' => $group['date'],
                'duration_minutes' => $minutes,
                'description' => $description,
                'source_reference' => $reference,
                'source_context' => [
                    'provider' => 'google_gmail',
                    'thread_key' => hash('sha256', (string) $group['thread_id']),
                    'message_count' => $count,
                    'first_sent_at' => gmdate(DATE_RFC3339, (int) $group['first']),
                    'last_sent_at' => gmdate(DATE_RFC3339, (int) $group['last']),
                ],
                'confidence' => $project ? 0.72 : 0.42,
            ]);
            if (! empty($saved['created'])) {
                $created++;
            } elseif (! empty($saved['updated'])) {
                $updated++;
            } else {
                $duplicates++;
            }
        }
        return [
            'threads_checked' => count($threads),
            'messages_checked' => $messagesChecked,
            'created' => $created,
            'updated' => $updated,
            'duplicates_skipped' => $duplicates,
            'ignored' => $ignored,
        ];
    }

    private function gmail_subject(array $headers): string
    {
        $subject = '';
        foreach ($headers as $header) {
            if (strcasecmp((string) ($header['name'] ?? ''), 'Subject') === 0) {
                $subject = sanitize_text_field((string) ($header['value'] ?? ''));
                if ($subject !== '' && function_exists('iconv_mime_decode')) {
                    $decoded = iconv_mime_decode($subject, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
                    if (is_string($decoded) && $decoded !== '') {
                        $subject = sanitize_text_field($decoded);
                    }
                }
                break;
            }
        }
        do {
            $previous = $subject;
            $subject = trim((string) preg_replace('/^(?:re|fw|fwd)\s*:\s*/i', '', $subject));
        } while ($subject !== '' && $subject !== $previous);
        return $subject !== '' ? substr($subject, 0, 240) : 'Email correspondence';
    }

    private function fresh_token(int $userId, array $token): array
    {
        if (! empty($token['access_token']) && (int) ($token['expires_at'] ?? 0) > time() + 90) {
            return $token;
        }
        $config = self::config();
        $response = wp_remote_post('https://oauth2.googleapis.com/token', [
            'timeout' => 20,
            'body' => [
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'refresh_token' => (string) $token['refresh_token'],
                'grant_type' => 'refresh_token',
            ],
        ]);
        $fresh = $this->json_response($response, 'Google activity access needs to be reconnected.');
        if (empty($fresh['access_token'])) {
            throw new RuntimeException('Google activity access needs to be reconnected.');
        }
        $token['access_token'] = (string) $fresh['access_token'];
        $token['expires_at'] = time() + max(60, (int) ($fresh['expires_in'] ?? 3600));
        $token['scope'] = (string) ($fresh['scope'] ?? $token['scope'] ?? self::SCOPE);
        update_user_meta($userId, self::TOKEN_META, $this->encrypt($token));
        return $token;
    }

    private function json_response(mixed $response, string $fallback): array
    {
        if (is_wp_error($response)) {
            throw new RuntimeException($fallback);
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) < 200 || wp_remote_retrieve_response_code($response) >= 300 || ! is_array($body)) {
            $message = is_array($body)
                ? sanitize_text_field((string) ($body['error_description'] ?? $body['error']['message'] ?? ''))
                : '';
            throw new RuntimeException($message !== '' ? $message : $fallback);
        }
        return $body;
    }

    private function encrypt(array $payload): string
    {
        if (! function_exists('openssl_encrypt')) {
            throw new RuntimeException('Secure Calendar token storage is not available on this server.');
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            wp_json_encode($payload),
            'aes-256-gcm',
            hash('sha256', wp_salt('auth') . wp_salt('secure_auth'), true),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        if (! is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Could not securely store the Calendar connection.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    private function load_token(int $userId): ?array
    {
        $stored = (string) get_user_meta($userId, self::TOKEN_META, true);
        if (! str_starts_with($stored, 'v1:') || ! function_exists('openssl_decrypt')) {
            return null;
        }
        $bytes = base64_decode(substr($stored, 3), true);
        if (! is_string($bytes) || strlen($bytes) < 29) {
            return null;
        }
        $iv = substr($bytes, 0, 12);
        $tag = substr($bytes, 12, 16);
        $ciphertext = substr($bytes, 28);
        $json = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            hash('sha256', wp_salt('auth') . wp_salt('secure_auth'), true),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        $payload = is_string($json) ? json_decode($json, true) : null;
        return is_array($payload) ? $payload : null;
    }

    private static function config(): array
    {
        $settings = get_option('gigtally_auth_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $clientId = defined('GIGTALLY_GOOGLE_CLIENT_ID')
            ? trim((string) GIGTALLY_GOOGLE_CLIENT_ID)
            : trim((string) ($settings['google_client_id'] ?? ''));
        $environmentSecret = getenv('GIGTALLY_GOOGLE_CLIENT_SECRET');
        $clientSecret = defined('GIGTALLY_GOOGLE_CLIENT_SECRET')
            ? trim((string) GIGTALLY_GOOGLE_CLIENT_SECRET)
            : (is_string($environmentSecret) && trim($environmentSecret) !== ''
                ? trim($environmentSecret)
                : trim((string) ($settings['google_client_secret'] ?? '')));
        return ['client_id' => $clientId, 'client_secret' => $clientSecret];
    }

    private function redirect_with_error(string $message): never
    {
        wp_safe_redirect(add_query_arg([
            'calendar' => 'error',
            'calendar_message' => substr(sanitize_text_field($message), 0, 240),
        ], home_url('/gigtally/')));
        exit;
    }

    private function relative_path(): string
    {
        $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
        $homePath = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($homePath && str_starts_with($path, $homePath . '/')) {
            $path = substr($path, strlen($homePath) + 1);
        }
        return $path;
    }
}
