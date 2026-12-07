<?php

declare(strict_types=1);

namespace GigTally;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

final class Reminder_Service
{
    private const CRON_HOOK = 'gigtally_reminder_tick';
    private const TOKEN_DAYS = 30;

    public function register(): void
    {
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['gigtally_five_minutes'] = ['interval' => 300, 'display' => 'Every five minutes'];
            return $schedules;
        });
        add_action('init', [$this, 'schedule']);
        add_action(self::CRON_HOOK, [$this, 'run']);
        // Run before the application shell redirects unknown front-end paths.
        add_action('template_redirect', [$this, 'disable_screen'], -1);
    }

    public function schedule(): void
    {
        if (! wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'gigtally_five_minutes', self::CRON_HOOK);
        }
    }

    public function run(): void
    {
        $this->enumerate_due();
        $this->deliver_due();
    }

    private function enumerate_due(): void
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $organizations = $wpdb->get_results(
            "SELECT o.*,ou.user_id,u.user_email
             FROM {$p}organizations o
             JOIN {$p}organization_users ou ON ou.organization_id=o.id AND ou.active=1 AND ou.role='owner'
             JOIN {$wpdb->users} u ON u.ID=ou.user_id
             ORDER BY o.id,ou.id",
            ARRAY_A
        ) ?: [];
        $seen = [];
        foreach ($organizations as $organization) {
            $orgId = (int) $organization['id'];
            if (isset($seen[$orgId])) {
                continue;
            }
            $seen[$orgId] = true;
            $timezone = in_array($organization['timezone'], timezone_identifiers_list(), true) ? $organization['timezone'] : 'UTC';
            $localNow = new DateTimeImmutable('now', new DateTimeZone($timezone));
            $today = $localNow->format('Y-m-d');
            $working = json_decode((string) ($organization['working_days'] ?? ''), true);
            $working = is_array($working) ? array_map('intval', $working) : [1, 2, 3, 4, 5];

            if (! empty($organization['daily_reminders_enabled'])
                && in_array((int) $localNow->format('w'), $working, true)
                && $localNow->format('H:i') >= '16:30'
                && $localNow->format('H:i') < '16:40'
            ) {
                $minutes = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COALESCE(SUM(duration_minutes),0) FROM {$p}time_entries
                     WHERE organization_id=%d AND user_id=%d AND entry_date=%s AND deleted_at IS NULL",
                    $orgId,
                    (int) $organization['user_id'],
                    $today
                ));
                if ($minutes === 0) {
                    $this->enqueue($organization, 'daily', $today, 0);
                }
            }

            if (empty($organization['billing_reminders_enabled'])) {
                continue;
            }
            $customers = $wpdb->get_results($wpdb->prepare(
                "SELECT id,name,billing_cadence_override,billing_cadence_anchor FROM {$p}customers
                 WHERE organization_id=%d AND archived=0 ORDER BY id",
                $orgId
            ), ARRAY_A) ?: [];
            foreach ($customers as $customer) {
                $cadence = $customer['billing_cadence_override'] ?: $organization['billing_cadence'];
                $anchor = $customer['billing_cadence_override'] ? $customer['billing_cadence_anchor'] : $organization['billing_cadence_anchor'];
                if ($cadence === 'off' || ! $anchor) {
                    continue;
                }
                $next = $this->next_occurrence((string) $anchor, (string) $cadence, $localNow->setTime(0, 0));
                if ($next && $next->sub(new DateInterval('P3D'))->format('Y-m-d') === $today) {
                    $this->enqueue($organization, 'billing_cycle', $next->format('Y-m-d'), (int) $customer['id'], (string) $customer['name']);
                }
            }
        }
    }

    private function enqueue(array $organization, string $type, string $targetDate, int $customerId, string $customerName = ''): void
    {
        global $wpdb;
        $key = hash('sha256', implode(':', [(int) $organization['id'], (int) $organization['user_id'], $type, $targetDate, $customerId]));
        $now = current_time('mysql', true);
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->prefix}gigtally_reminder_queue
             (organization_id,user_id,reminder_type,target_date,idempotency_key,status,attempt_count,next_attempt_at,last_error,created_at,updated_at)
             VALUES (%d,%d,%s,%s,%s,'pending',0,%s,NULL,%s,%s)",
            (int) $organization['id'],
            (int) $organization['user_id'],
            $type,
            $targetDate,
            $key,
            $now,
            $now,
            $now
        ));
    }

    private function deliver_due(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_reminder_queue';
        $jobs = $wpdb->get_results($wpdb->prepare(
            "SELECT q.*,o.name organization_name,u.user_email
             FROM {$table} q
             JOIN {$wpdb->prefix}gigtally_organizations o ON o.id=q.organization_id
             JOIN {$wpdb->users} u ON u.ID=q.user_id
             WHERE q.status IN ('pending','failed') AND q.attempt_count<5
             AND (q.next_attempt_at IS NULL OR q.next_attempt_at<=%s)
             ORDER BY q.id LIMIT 10",
            current_time('mysql', true)
        ), ARRAY_A) ?: [];
        foreach ($jobs as $job) {
            $this->deliver($job);
        }
    }

    private function deliver(array $job): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_reminder_queue';
        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status='sending',attempt_count=attempt_count+1,updated_at=%s
             WHERE id=%d AND status IN ('pending','failed')",
            current_time('mysql', true),
            (int) $job['id']
        ));
        if ($claimed !== 1) {
            return;
        }
        $preference = $job['reminder_type'] === 'daily' ? 'daily' : 'billing';
        $token = $this->issue_token((int) $job['organization_id'], (int) $job['user_id'], $preference);
        $disableUrl = add_query_arg('token', rawurlencode($token), home_url('/gigtally/reminders/disable/'));
        if ($job['reminder_type'] === 'daily') {
            $subject = 'A quick GigTally reminder';
            $body = "You have no time recorded for today. Open GigTally to log your work while it is fresh.";
        } else {
            $subject = 'Billing time is coming up';
            $body = 'Your billing date is ' . $job['target_date'] . '. Review your unbilled time in GigTally.';
        }
        $html = '<p>' . esc_html($body) . '</p><p><a href="' . esc_url(home_url('/gigtally/')) . '">Open GigTally</a></p><hr><p><small><a href="' . esc_url($disableUrl) . '">Turn off this reminder</a></small></p>';
        $result = $this->postmark((string) $job['user_email'], $subject, $body . "\n\nOpen GigTally: " . home_url('/gigtally/') . "\n\nTurn off this reminder: {$disableUrl}", $html);
        $now = current_time('mysql', true);
        if ($result['ok']) {
            $wpdb->update($table, [
                'status' => 'sent',
                'sent_at' => $now,
                'provider_message_id' => $result['message_id'],
                'last_error' => null,
                'updated_at' => $now,
            ], ['id' => (int) $job['id']]);
            return;
        }
        $attempt = (int) $job['attempt_count'] + 1;
        $wpdb->update($table, [
            'status' => 'failed',
            'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + min(21600, 300 * (2 ** max(0, $attempt - 1)))),
            'last_error' => substr((string) $result['error'], 0, 1000),
            'updated_at' => $now,
        ], ['id' => (int) $job['id']]);
    }

    private function postmark(string $to, string $subject, string $text, string $html): array
    {
        $token = defined('GIGTALLY_POSTMARK_TOKEN') ? (string) GIGTALLY_POSTMARK_TOKEN : '';
        $from = defined('GIGTALLY_POSTMARK_FROM') ? (string) GIGTALLY_POSTMARK_FROM : '';
        if ($token === '' || ! is_email($from)) {
            return ['ok' => false, 'error' => 'Postmark is not configured.', 'message_id' => ''];
        }
        $response = wp_remote_post('https://api.postmarkapp.com/email', [
            'timeout' => 20,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'X-Postmark-Server-Token' => $token],
            'body' => wp_json_encode(['From' => $from, 'To' => $to, 'Subject' => $subject, 'TextBody' => $text, 'HtmlBody' => $html, 'MessageStream' => 'outbound']),
        ]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'error' => $response->get_error_message(), 'message_id' => ''];
        }
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        $ok = wp_remote_retrieve_response_code($response) >= 200 && wp_remote_retrieve_response_code($response) < 300 && empty($body['ErrorCode']);
        return ['ok' => $ok, 'error' => $ok ? '' : (string) ($body['Message'] ?? 'Postmark rejected the reminder.'), 'message_id' => (string) ($body['MessageID'] ?? '')];
    }

    private function issue_token(int $organizationId, int $userId, string $preference): string
    {
        global $wpdb;
        $token = bin2hex(random_bytes(32));
        $issued = current_time('mysql', true);
        $expires = gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS * self::TOKEN_DAYS);
        $wpdb->insert($wpdb->prefix . 'gigtally_reminder_tokens', [
            'organization_id' => $organizationId,
            'user_id' => $userId,
            'preference_type' => $preference,
            'token_digest' => hash('sha256', $token),
            'issued_at' => $issued,
            'expires_at' => $expires,
        ]);
        return $token;
    }

    private function next_occurrence(string $anchorValue, string $cadence, DateTimeImmutable $today): ?DateTimeImmutable
    {
        try {
            $anchor = new DateTimeImmutable($anchorValue . ' 00:00:00', $today->getTimezone());
        } catch (\Throwable) {
            return null;
        }
        if ($cadence === 'weekly' || $cadence === 'every_two_weeks') {
            $days = $cadence === 'weekly' ? 7 : 14;
            if ($anchor >= $today) {
                return $anchor;
            }
            $elapsed = (int) $anchor->diff($today)->format('%a');
            return $anchor->add(new DateInterval('P' . ((int) ceil($elapsed / $days) * $days) . 'D'));
        }
        if ($cadence !== 'monthly') {
            return null;
        }
        $anchorDay = (int) $anchor->format('j');
        for ($offset = 0; $offset < 240; $offset++) {
            $monthBase = $anchor->modify('first day of this month')->modify("+{$offset} months");
            $day = min($anchorDay, (int) $monthBase->format('t'));
            $candidate = $monthBase->setDate((int) $monthBase->format('Y'), (int) $monthBase->format('m'), $day);
            if ($candidate >= $anchor && $candidate >= $today) {
                return $candidate;
            }
        }
        return null;
    }

    public function disable_screen(): void
    {
        $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
        $homePath = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($homePath && str_starts_with($path, $homePath . '/')) {
            $path = substr($path, strlen($homePath) + 1);
        }
        if ($path !== 'gigtally/reminders/disable') {
            return;
        }
        $token = sanitize_text_field((string) ($_POST['token'] ?? $_GET['token'] ?? ''));
        $record = $this->token_record($token);
        $expired = ! $record || $record['consumed_at'] !== null || $record['expires_at'] < current_time('mysql', true);
        $success = false;
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ! $expired) {
            $success = $this->consume_token((int) $record['id']);
            $expired = ! $success;
        }
        status_header(200);
        nocache_headers();
        ?><!doctype html><html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GigTally reminder settings</title><style>body{margin:0;background:#f5f1e8;color:#17352b;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}.card{max-width:460px;margin:10vh auto;background:#fff;padding:36px;border-radius:24px;box-shadow:0 18px 60px #17352b1c}.mark{display:inline-grid;place-items:center;width:42px;height:42px;border-radius:13px;background:#17352b;color:#fff;font-weight:800}h1{font-size:28px}.btn{display:inline-block;border:0;border-radius:999px;background:#17352b;color:#fff;padding:12px 20px;text-decoration:none;font:inherit;font-weight:700;cursor:pointer}.muted{color:#607069}</style></head><body><main class="card"><span class="mark">S</span><?php
        if ($success) {
            echo '<h1>Reminder turned off</h1><p>You can turn it back on any time in GigTally Settings.</p><a class="btn" href="' . esc_url(home_url('/gigtally/')) . '">Open Settings</a>';
        } elseif ($expired) {
            echo '<h1>This link has expired</h1><p class="muted">It may be more than 30 days old or it may already have been used.</p><a class="btn" href="' . esc_url(home_url('/gigtally/')) . '">Open Settings</a>';
        } else {
            echo '<h1>Turn off this reminder?</h1><p>This changes only the ' . esc_html($record['preference_type'] === 'daily' ? 'daily missing-time' : 'billing-cycle') . ' reminder.</p><form method="post"><input type="hidden" name="token" value="' . esc_attr($token) . '"><button class="btn" type="submit">Turn off reminder</button></form>';
        }
        ?></main></body></html><?php
        exit;
    }

    private function token_record(string $token): ?array
    {
        global $wpdb;
        if (! preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gigtally_reminder_tokens WHERE token_digest=%s",
            hash('sha256', $token)
        ), ARRAY_A);
        return $row ?: null;
    }

    private function consume_token(int $id): bool
    {
        global $wpdb;
        $tokens = $wpdb->prefix . 'gigtally_reminder_tokens';
        $organizations = $wpdb->prefix . 'gigtally_organizations';
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        try {
            $record = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$tokens} WHERE id=%d FOR UPDATE", $id), ARRAY_A);
            if (! $record || $record['consumed_at'] !== null || $record['expires_at'] < $now) {
                $wpdb->query('ROLLBACK');
                return false;
            }
            $field = $record['preference_type'] === 'daily' ? 'daily_reminders_enabled' : 'billing_reminders_enabled';
            if ($wpdb->query($wpdb->prepare("UPDATE {$organizations} SET {$field}=0,updated_at=%s WHERE id=%d", $now, (int) $record['organization_id'])) === false) {
                throw new \RuntimeException('Preference update failed.');
            }
            if ($wpdb->update($tokens, ['consumed_at' => $now], ['id' => $id, 'consumed_at' => null]) !== 1) {
                throw new \RuntimeException('Token consumption failed.');
            }
            $wpdb->query('COMMIT');
            return true;
        } catch (\Throwable) {
            $wpdb->query('ROLLBACK');
            return false;
        }
    }
}
