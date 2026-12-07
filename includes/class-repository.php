<?php

declare(strict_types=1);

namespace GigTally;

use RuntimeException;

final class Repository
{
    public function __construct(private readonly Access $access, private readonly PDF_Service $pdf)
    {
    }

    private function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'gigtally_' . $name;
    }

    private function now(): string
    {
        return current_time('mysql', true);
    }

    public function organization(): ?array
    {
        global $wpdb;
        $id = $this->access->organization_id();
        if (! $id) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table('organizations')} WHERE id=%d", $id), ARRAY_A);
        return $row ? $this->format_organization($row) : null;
    }

    public function personal_profile(): array
    {
        return $this->personal_profile_for_user(get_current_user_id());
    }

    private function personal_profile_for_user(int $userId): array
    {
        $user = get_user_by('id', $userId);
        if (! $user) {
            $user = wp_get_current_user();
        }
        $payload = $this->access->user_payload($user);
        return $payload + [
            'phone' => sanitize_text_field((string) get_user_meta($user->ID, 'gigtally_profile_phone', true)),
            'address' => sanitize_textarea_field((string) get_user_meta($user->ID, 'gigtally_profile_address', true)),
        ];
    }

    public function update_personal_profile(array $data): array
    {
        $name = sanitize_text_field((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Enter your name.');
        }
        $userId = get_current_user_id();
        $updated = wp_update_user(['ID' => $userId, 'display_name' => $name]);
        if (is_wp_error($updated)) {
            throw new RuntimeException($updated->get_error_message());
        }
        update_user_meta($userId, 'gigtally_profile_phone', sanitize_text_field((string) ($data['phone'] ?? '')));
        update_user_meta($userId, 'gigtally_profile_address', sanitize_textarea_field((string) ($data['address'] ?? '')));
        $this->audit('profile.updated', 'user', $userId);
        return $this->personal_profile();
    }

    public function upload_profile_photo(array $file): array
    {
        $userId = get_current_user_id();
        $previous = (int) get_user_meta($userId, 'gigtally_profile_photo_id', true);
        $attachmentId = $this->store_image($file, 'GigTally profile photo');
        update_user_meta($userId, 'gigtally_profile_photo_id', $attachmentId);
        if ($previous && $previous !== $attachmentId) {
            wp_delete_attachment($previous, true);
        }
        $this->audit('profile.photo_updated', 'user', $userId, ['attachment_id' => $attachmentId]);
        return $this->personal_profile();
    }

    public function remove_profile_photo(): array
    {
        $userId = get_current_user_id();
        $attachmentId = (int) get_user_meta($userId, 'gigtally_profile_photo_id', true);
        delete_user_meta($userId, 'gigtally_profile_photo_id');
        if ($attachmentId) {
            wp_delete_attachment($attachmentId, true);
        }
        $this->audit('profile.photo_removed', 'user', $userId);
        return $this->personal_profile();
    }

    public function upload_company_logo(array $file): array
    {
        global $wpdb;
        $organization = $this->organization() ?? [];
        $previous = (int) ($organization['logo_id'] ?? 0);
        $attachmentId = $this->store_image($file, 'GigTally company logo');
        if ($wpdb->update($this->table('organizations'), ['logo_id' => $attachmentId, 'updated_at' => $this->now()], ['id' => $this->access->organization_id()]) === false) {
            wp_delete_attachment($attachmentId, true);
            throw new RuntimeException('Could not save the company logo.');
        }
        if ($previous && $previous !== $attachmentId) {
            wp_delete_attachment($previous, true);
        }
        $this->audit('organization.logo_updated', 'organization', $this->access->organization_id(), ['attachment_id' => $attachmentId]);
        return $this->organization() ?? [];
    }

    public function remove_company_logo(): array
    {
        global $wpdb;
        $organization = $this->organization() ?? [];
        $attachmentId = (int) ($organization['logo_id'] ?? 0);
        if ($wpdb->update($this->table('organizations'), ['logo_id' => null, 'updated_at' => $this->now()], ['id' => $this->access->organization_id()]) === false) {
            throw new RuntimeException('Could not remove the company logo.');
        }
        if ($attachmentId) {
            wp_delete_attachment($attachmentId, true);
        }
        $this->audit('organization.logo_removed', 'organization', $this->access->organization_id());
        return $this->organization() ?? [];
    }

    public function billing_organization(): array
    {
        $organization = $this->organization() ?? [];
        if (! empty($organization['combine_profiles'])) {
            $combinedUserId = (int) ($organization['combine_user_id'] ?? 0) ?: get_current_user_id();
            $profile = $this->personal_profile_for_user($combinedUserId);
            $organization['name'] = $profile['name'];
            $organization['email'] = $profile['email'];
            $organization['phone'] = $profile['phone'];
            $organization['address'] = $profile['address'];
            $organization['logo_id'] = (int) get_user_meta($combinedUserId, 'gigtally_profile_photo_id', true) ?: null;
            $organization['logo_url'] = $profile['photo_url'];
        }
        $logo = $this->pdf_logo_image((int) ($organization['logo_id'] ?? 0));
        if ($logo) {
            $organization['_logo_image'] = $logo;
        }
        return $organization;
    }

    public function onboard(array $data): array
    {
        global $wpdb;
        $name = sanitize_text_field((string) ($data['name'] ?? ''));
        $customerName = sanitize_text_field((string) ($data['customer_name'] ?? ''));
        $projectName = sanitize_text_field((string) ($data['project_name'] ?? ''));
        $rate = isset($data['default_hourly_rate']) && $data['default_hourly_rate'] !== '' ? max(0, (float) $data['default_hourly_rate']) : null;
        $timezone = sanitize_text_field((string) ($data['timezone'] ?? wp_timezone_string() ?: 'UTC'));
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new RuntimeException('Choose a valid timezone.');
        }
        if ($name === '' || $projectName === '') {
            throw new RuntimeException('Add your company and first job or project.');
        }
        $membership = $this->access->membership();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            if ($membership) {
                $orgId = (int) $membership['organization_id'];
                $projectCount = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->table('projects')} WHERE organization_id=%d",
                    $orgId
                ));
                if ($projectCount > 0) {
                    throw new RuntimeException('Your GigTally organization is already configured.');
                }
                $wpdb->update($this->table('organizations'), [
                    'name' => $name,
                    'timezone' => $timezone,
                    'default_hourly_rate' => $rate,
                    'updated_at' => $now,
                ], ['id' => $orgId]);
            } else {
                $ok = $wpdb->insert($this->table('organizations'), [
                    'name' => $name,
                    'email' => sanitize_email((string) ($data['email'] ?? wp_get_current_user()->user_email)),
                    'timezone' => $timezone,
                    'currency' => 'USD',
                    'default_hourly_rate' => $rate,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if (! $ok) {
                    throw new RuntimeException('Could not create the organization.');
                }
                $orgId = (int) $wpdb->insert_id;
                $membershipInserted = $wpdb->insert($this->table('organization_users'), [
                    'organization_id' => $orgId,
                    'user_id' => get_current_user_id(),
                    'role' => 'owner',
                    'active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if (! $membershipInserted) {
                    throw new RuntimeException('Could not create the organization owner.');
                }
            }

            $customerId = 0;
            if ($customerName !== '') {
                $customerId = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$this->table('customers')} WHERE organization_id=%d AND name=%s AND archived=0 ORDER BY id LIMIT 1",
                    $orgId,
                    $customerName
                ));
            }
            if ($customerName !== '' && ! $customerId) {
                $wpdb->insert($this->table('customers'), [
                    'organization_id' => $orgId,
                    'name' => $customerName,
                    'email' => sanitize_email((string) ($data['customer_email'] ?? '')),
                    'archived' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $customerId = (int) $wpdb->insert_id;
                if (! $customerId) {
                    throw new RuntimeException('Could not create the first customer.');
                }
            }
            $normalizedName = $this->normalize_identifier($projectName);
            $projectInserted = $wpdb->insert($this->table('projects'), [
                'organization_id' => $orgId,
                'customer_id' => $customerId ?: null,
                'name' => $projectName,
                'normalized_name' => $normalizedName,
                'status' => 'active',
                'default_hourly_rate' => $rate,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (! $projectInserted) {
                throw new RuntimeException('Could not create the first project.');
            }
            $wpdb->query('COMMIT');
            $this->access->clear();
            $this->audit('organization.created', 'organization', $orgId);
            return $this->organization() ?? [];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function dashboard(): array
    {
        global $wpdb;
        $org = $this->organization();
        if (! $org) {
            return ['needs_onboarding' => true, 'user' => $this->access->user_payload(wp_get_current_user())];
        }
        $orgId = (int) $org['id'];
        $projectCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table('projects')} WHERE organization_id=%d",
            $orgId
        ));
        if ($projectCount === 0) {
            return [
                'needs_onboarding' => true,
                'organization' => $org,
                'user' => $this->access->user_payload(wp_get_current_user()),
            ];
        }
        $today = wp_date('Y-m-d', null, new \DateTimeZone((string) $org['timezone']));
        $entries = $wpdb->get_results($wpdb->prepare(
            "SELECT t.*,p.name project_name,p.billing_type,p.fixed_price,u.display_name worker_name
             FROM {$this->table('time_entries')} t
             JOIN {$this->table('projects')} p ON p.id=t.project_id AND p.organization_id=t.organization_id
             JOIN {$wpdb->users} u ON u.ID=t.user_id
             WHERE t.organization_id=%d AND t.entry_date=%s AND t.user_id=%d AND t.deleted_at IS NULL
             ORDER BY t.created_at DESC LIMIT 50",
            $orgId,
            $today,
            get_current_user_id()
        ), ARRAY_A);
        $entries = array_map([$this, 'format_entry'], $entries ?: []);
        $recent = array_values(array_filter(
            $this->time_entries(['user_id' => get_current_user_id(), 'limit' => 25]),
            static fn (array $entry): bool => $entry['entry_date'] !== $today
        ));
        $recent = array_slice($recent, 0, 8);
        $unbilled = $wpdb->get_row($wpdb->prepare(
            "SELECT COALESCE(SUM(project_value),0) rated_value,COALESCE(SUM(unrated_minutes),0) unrated_minutes FROM (
                SELECT p.id,
                    CASE WHEN p.billing_type='fixed' THEN CASE WHEN EXISTS (
                        SELECT 1 FROM {$this->table('invoice_items')} fixed_item
                        JOIN {$this->table('invoices')} fixed_invoice ON fixed_invoice.id=fixed_item.invoice_id AND fixed_invoice.organization_id=fixed_item.organization_id
                        WHERE fixed_item.organization_id=p.organization_id AND fixed_item.project_id=p.id AND fixed_item.billing_type='fixed' AND fixed_invoice.discarded_at IS NULL
                    ) THEN 0 ELSE COALESCE(p.fixed_price,0) END ELSE COALESCE(SUM(CASE WHEN t.hourly_rate IS NOT NULL THEN t.billable_amount ELSE 0 END),0) END project_value,
                    COALESCE(SUM(CASE WHEN p.billing_type='hourly' AND t.hourly_rate IS NULL THEN t.duration_minutes ELSE 0 END),0) unrated_minutes
                FROM {$this->table('projects')} p LEFT JOIN {$this->table('time_entries')} t ON t.project_id=p.id AND t.organization_id=p.organization_id AND t.billable=1 AND t.invoice_id IS NULL AND t.deleted_at IS NULL
                WHERE p.organization_id=%d AND p.status<>'archived'
                GROUP BY p.id
             ) unbilled_projects",
            $orgId
        ), ARRAY_A) ?: ['rated_value' => 0, 'unrated_minutes' => 0];
        $ratePrompt = $wpdb->get_row($wpdb->prepare(
            "SELECT p.id,p.name,SUM(t.duration_minutes) unrated_minutes
             FROM {$this->table('projects')} p
             JOIN {$this->table('time_entries')} t ON t.project_id=p.id AND t.organization_id=p.organization_id
             WHERE p.organization_id=%d AND p.status<>'archived'
             AND p.billing_type='hourly' AND p.default_hourly_rate IS NULL AND p.rate_prompt_shown_at IS NULL
             AND t.hourly_rate IS NULL AND t.invoice_id IS NULL AND t.deleted_at IS NULL
             GROUP BY p.id,p.name HAVING SUM(t.duration_minutes)>=120
             ORDER BY MIN(t.created_at),p.id LIMIT 1",
            $orgId
        ), ARRAY_A);
        if ($ratePrompt) {
            $wpdb->update($this->table('projects'), ['rate_prompt_shown_at' => $this->now(), 'updated_at' => $this->now()], [
                'id' => (int) $ratePrompt['id'],
                'organization_id' => $orgId,
            ]);
            $ratePrompt['id'] = (int) $ratePrompt['id'];
            $ratePrompt['unrated_minutes'] = (int) $ratePrompt['unrated_minutes'];
        }
        $suggestionCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table('work_suggestions')} WHERE organization_id=%d AND user_id=%d AND status='pending'",
            $orgId,
            get_current_user_id()
        ));
        return [
            'needs_onboarding' => false,
            'organization' => $org,
            'membership' => $this->access->membership(),
            'user' => $this->access->user_payload(wp_get_current_user()),
            'today' => [
                'date' => $today,
                'minutes' => array_sum(array_column($entries, 'duration_minutes')),
                'entries' => $entries,
            ],
            'recent' => $recent,
            'week_gaps' => $this->week_gaps($org, get_current_user_id()),
            'unbilled' => [
                'rated_value' => (float) $unbilled['rated_value'],
                'unrated_minutes' => (int) $unbilled['unrated_minutes'],
            ],
            'rate_prompt' => $ratePrompt ?: null,
            'pending_suggestion_count' => $suggestionCount,
            'projects' => $this->projects(),
            'customers' => $this->customers(),
            'team' => array_values(array_filter($this->team(), static fn (array $member): bool => (int) $member['user_id'] === get_current_user_id())),
            'voice_configured' => System_Settings::configured(),
        ];
    }

    public function customers(bool $includeArchived = false): array
    {
        global $wpdb;
        $sql = "SELECT c.*,
                (SELECT COUNT(*) FROM {$this->table('projects')} p WHERE p.customer_id=c.id AND p.organization_id=c.organization_id) project_count
                FROM {$this->table('customers')} c WHERE c.organization_id=%d";
        if (! $includeArchived) {
            $sql .= ' AND c.archived=0';
        }
        $sql .= ' ORDER BY c.name ASC';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $this->access->organization_id()), ARRAY_A) ?: [];
        return array_map([$this, 'format_customer'], $rows);
    }

    public function save_customer(array $data, int $id = 0): array
    {
        global $wpdb;
        $cadence = sanitize_key((string) ($data['billing_cadence_override'] ?? 'inherit'));
        if (! in_array($cadence, ['inherit', 'weekly', 'every_two_weeks', 'monthly', 'off'], true)) {
            throw new RuntimeException('Choose a valid customer billing cadence.');
        }
        $anchor = empty($data['billing_cadence_anchor']) ? null : $this->valid_date((string) $data['billing_cadence_anchor'], 'Choose a valid customer billing anchor date.');
        if (! in_array($cadence, ['inherit', 'off'], true) && $anchor === null) {
            throw new RuntimeException('Choose an anchor date for this billing cadence.');
        }
        $row = [
            'organization_id' => $this->access->organization_id(),
            'name' => sanitize_text_field((string) $data['name']),
            'company' => sanitize_text_field((string) ($data['company'] ?? '')),
            'email' => sanitize_email((string) ($data['email'] ?? '')),
            'phone' => sanitize_text_field((string) ($data['phone'] ?? '')),
            'billing_address' => sanitize_textarea_field((string) ($data['billing_address'] ?? '')),
            'notes' => sanitize_textarea_field((string) ($data['notes'] ?? '')),
            'billing_cadence_override' => $cadence === 'inherit' ? null : $cadence,
            'billing_cadence_anchor' => in_array($cadence, ['inherit', 'off'], true) ? null : $anchor,
            'archived' => ! empty($data['archived']) ? 1 : 0,
            'updated_at' => $this->now(),
        ];
        if ($id) {
            if ($wpdb->update($this->table('customers'), $row, ['id' => $id, 'organization_id' => $this->access->organization_id()]) === false) {
                throw new RuntimeException('Could not save the customer.');
            }
        } else {
            $row['created_at'] = $this->now();
            if (! $wpdb->insert($this->table('customers'), $row)) {
                throw new RuntimeException('Could not save the customer.');
            }
            $id = (int) $wpdb->insert_id;
        }
        $this->audit('customer.saved', 'customer', $id);
        return $this->customer($id) ?? [];
    }

    public function customer(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table('customers')} WHERE id=%d AND organization_id=%d",
            $id,
            $this->access->organization_id()
        ), ARRAY_A);
        return $row ? $this->format_customer($row) : null;
    }

    public function projects(array $filters = []): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $where = ['p.organization_id=%d'];
        $args = [$orgId];
        if (! empty($filters['status'])) {
            $where[] = 'p.status=%s';
            $args[] = sanitize_key((string) $filters['status']);
        }
        $sql = "SELECT p.*,c.name customer_name,
                COALESCE(SUM(t.duration_minutes),0) total_minutes,
                COALESCE(SUM(CASE WHEN t.billable=1 THEN t.duration_minutes ELSE 0 END),0) billable_minutes,
                CASE WHEN p.billing_type='fixed' THEN COALESCE(p.fixed_price,0) ELSE COALESCE(SUM(CASE WHEN t.billable=1 AND t.hourly_rate IS NOT NULL THEN t.billable_amount ELSE 0 END),0) END billable_value,
                CASE WHEN p.billing_type='fixed' THEN CASE WHEN EXISTS (
                    SELECT 1 FROM {$this->table('invoice_items')} fixed_item
                    JOIN {$this->table('invoices')} fixed_invoice ON fixed_invoice.id=fixed_item.invoice_id AND fixed_invoice.organization_id=fixed_item.organization_id
                    WHERE fixed_item.organization_id=p.organization_id AND fixed_item.project_id=p.id AND fixed_item.billing_type='fixed' AND fixed_invoice.discarded_at IS NULL
                ) THEN 0 ELSE COALESCE(p.fixed_price,0) END ELSE COALESCE(SUM(CASE WHEN t.billable=1 AND t.invoice_id IS NULL AND t.hourly_rate IS NOT NULL THEN t.billable_amount ELSE 0 END),0) END uninvoiced_value,
                COALESCE(SUM(CASE WHEN p.billing_type='hourly' AND t.billable=1 AND t.invoice_id IS NULL AND t.hourly_rate IS NULL THEN t.duration_minutes ELSE 0 END),0) uninvoiced_unrated_minutes
                FROM {$this->table('projects')} p
                LEFT JOIN {$this->table('customers')} c ON c.id=p.customer_id AND c.organization_id=p.organization_id
                LEFT JOIN {$this->table('time_entries')} t ON t.project_id=p.id AND t.organization_id=p.organization_id AND t.deleted_at IS NULL
                WHERE " . implode(' AND ', $where) . '
                GROUP BY p.id ORDER BY (p.status=\'active\') DESC,p.name ASC';
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A) ?: [];
        $aliases = $wpdb->get_results($wpdb->prepare(
            "SELECT project_id,alias FROM {$this->table('project_aliases')} WHERE organization_id=%d ORDER BY alias",
            $orgId
        ), ARRAY_A) ?: [];
        $aliasMap = [];
        foreach ($aliases as $alias) {
            $aliasMap[(int) $alias['project_id']][] = (string) $alias['alias'];
        }
        return array_map(function (array $row) use ($aliasMap): array {
            $row = $this->cast_money($row);
            $row['aliases'] = $aliasMap[(int) $row['id']] ?? [];
            return $row;
        }, $rows);
    }

    public function project(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT p.*,c.name customer_name
             FROM {$this->table('projects')} p LEFT JOIN {$this->table('customers')} c ON c.id=p.customer_id
             WHERE p.id=%d AND p.organization_id=%d",
            $id,
            $this->access->organization_id()
        ), ARRAY_A);
        if (! $row) {
            return null;
        }
        $row = $this->cast_money($row);
        $row['aliases'] = array_values(array_map(
            static fn (array $alias): string => (string) $alias['alias'],
            $wpdb->get_results($wpdb->prepare(
                "SELECT alias FROM {$this->table('project_aliases')} WHERE organization_id=%d AND project_id=%d ORDER BY alias",
                $this->access->organization_id(),
                $id
            ), ARRAY_A) ?: []
        ));
        $row['entries'] = $this->time_entries(['project_id' => $id, 'all' => true]);
        $row['total_minutes'] = array_sum(array_column($row['entries'], 'duration_minutes'));
        if (($row['billing_type'] ?? 'hourly') === 'fixed') {
            $fixedInvoice = $wpdb->get_row($wpdb->prepare(
                "SELECT i.id,i.invoice_number,i.status FROM {$this->table('invoice_items')} ii
                 JOIN {$this->table('invoices')} i ON i.id=ii.invoice_id AND i.organization_id=ii.organization_id
                 WHERE ii.organization_id=%d AND ii.project_id=%d AND ii.billing_type='fixed' AND i.discarded_at IS NULL
                 ORDER BY i.id LIMIT 1",
                $this->access->organization_id(),
                $id
            ), ARRAY_A);
            $row['billable_value'] = (float) ($row['fixed_price'] ?? 0);
            $row['uninvoiced_value'] = $fixedInvoice ? 0.0 : (float) ($row['fixed_price'] ?? 0);
            $row['uninvoiced_unrated_minutes'] = 0;
            $row['fixed_price_invoiced'] = (bool) $fixedInvoice;
            $row['fixed_price_invoice'] = $fixedInvoice ?: null;
        } else {
            $row['billable_value'] = array_sum(array_map(static fn ($entry): float => (float) ($entry['billable_amount'] ?? 0), $row['entries']));
            $row['uninvoiced_value'] = array_sum(array_map(static fn ($entry): float => $entry['invoice_id'] ? 0 : (float) ($entry['billable_amount'] ?? 0), $row['entries']));
            $row['uninvoiced_unrated_minutes'] = array_sum(array_map(static fn ($entry): int => ! $entry['invoice_id'] && $entry['billable'] && $entry['hourly_rate'] === null ? $entry['duration_minutes'] : 0, $row['entries']));
        }
        $history = $this->project_deletion_blockers($id);
        $row['can_delete'] = ($row['code'] ?? '') !== '__unassigned__';
        $row['deletion_blockers'] = $history;
        $row['reassignment_count'] = $history['time_entries'] + $history['work_suggestions'];
        return $row;
    }

    public function save_project(array $data, int $id = 0): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $existingProject = $id ? $this->project($id) : null;
        $customerId = (int) ($data['customer_id'] ?? 0);
        if ($customerId && ! $this->customer($customerId)) {
            throw new RuntimeException('That customer is not available.');
        }
        $name = sanitize_text_field((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Enter a project name.');
        }
        $normalizedName = $this->normalize_identifier($name);
        $status = sanitize_key((string) ($data['status'] ?? 'active'));
        if (! in_array($status, ['active', 'completed', 'archived'], true)) {
            throw new RuntimeException('Choose Active, Completed, or Archived.');
        }
        $billingType = sanitize_key((string) ($data['billing_type'] ?? $existingProject['billing_type'] ?? 'hourly'));
        if (! in_array($billingType, ['hourly', 'fixed'], true)) {
            throw new RuntimeException('Choose Hourly or Fixed price billing.');
        }
        $fixedPrice = isset($data['fixed_price']) && $data['fixed_price'] !== '' ? (float) $data['fixed_price'] : null;
        if ($billingType === 'fixed' && ($fixedPrice === null || $fixedPrice < 0)) {
            throw new RuntimeException('Enter a valid fixed project price, including 0 for intentionally free work.');
        }
        $termsValue = $data['invoice_terms_override'] ?? null;
        $terms = $termsValue === null || $termsValue === '' || $termsValue === 'inherit' ? null : (int) $termsValue;
        if ($terms !== null && ($terms < 0 || $terms > 365)) {
            throw new RuntimeException('Choose valid payment terms.');
        }
        $aliases = [];
        foreach ((array) ($data['aliases'] ?? []) as $alias) {
            $clean = sanitize_text_field((string) $alias);
            $normalized = $this->normalize_identifier($clean);
            if ($clean !== '' && $normalized !== '' && $normalized !== $normalizedName) {
                $aliases[$normalized] = $clean;
            }
        }
        $row = [
            'organization_id' => $orgId,
            'customer_id' => $customerId ?: null,
            'name' => $name,
            'normalized_name' => $normalizedName,
            'code' => sanitize_text_field((string) ($data['code'] ?? '')),
            'address' => sanitize_textarea_field((string) ($data['address'] ?? '')),
            'description' => sanitize_textarea_field((string) ($data['description'] ?? '')),
            'status' => $status,
            'billing_type' => $billingType,
            'default_hourly_rate' => $billingType === 'hourly' && isset($data['default_hourly_rate']) && $data['default_hourly_rate'] !== '' ? max(0, (float) $data['default_hourly_rate']) : null,
            'fixed_price' => $billingType === 'fixed' ? $fixedPrice : null,
            'invoice_terms_override' => $terms,
            'updated_at' => $this->now(),
        ];
        $wpdb->query('START TRANSACTION');
        $propagated = 0;
        try {
            $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table('organizations')} WHERE id=%d FOR UPDATE", $orgId));
            if ($status === 'active') {
                $identifiers = array_merge([$normalizedName], array_keys($aliases));
                foreach ($identifiers as $identifier) {
                    $collision = (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT p.id FROM {$this->table('projects')} p
                         LEFT JOIN {$this->table('project_aliases')} a ON a.project_id=p.id AND a.organization_id=p.organization_id
                         WHERE p.organization_id=%d AND p.status='active' AND p.id<>%d
                         AND (p.normalized_name=%s OR a.normalized_alias=%s) LIMIT 1",
                        $orgId,
                        $id,
                        $identifier,
                        $identifier
                    ));
                    if ($collision) {
                        throw new RuntimeException('That name or alias is already used by an Active project.');
                    }
                }
            }
            if ($id) {
                $updated = $wpdb->update($this->table('projects'), $row, ['id' => $id, 'organization_id' => $orgId]);
                if ($updated === false) {
                    throw new RuntimeException('Could not update the project.');
                }
                $wpdb->delete($this->table('project_aliases'), ['project_id' => $id, 'organization_id' => $orgId]);
            } else {
                $row['created_at'] = $this->now();
                if (! $wpdb->insert($this->table('projects'), $row)) {
                    throw new RuntimeException('Could not create the project.');
                }
                $id = (int) $wpdb->insert_id;
            }
            foreach ($aliases as $normalized => $alias) {
                if (! $wpdb->insert($this->table('project_aliases'), [
                    'organization_id' => $orgId,
                    'project_id' => $id,
                    'alias' => $alias,
                    'normalized_alias' => $normalized,
                    'created_at' => $this->now(),
                    'updated_at' => $this->now(),
                ])) {
                    throw new RuntimeException('Could not save a project alias.');
                }
            }
            if ($id && $billingType === 'hourly' && ! empty($data['apply_rate_to_unbilled']) && $row['default_hourly_rate'] !== null) {
                $oldRate = $existingProject['default_hourly_rate'] ?? null;
                if ($oldRate === null) {
                    $propagated = (int) $wpdb->query($wpdb->prepare(
                        "UPDATE {$this->table('time_entries')}
                         SET hourly_rate=%f,billable_amount=ROUND((duration_minutes/60)*%f,2),updated_at=%s
                         WHERE organization_id=%d AND project_id=%d AND invoice_id IS NULL AND deleted_at IS NULL AND hourly_rate IS NULL",
                        (float) $row['default_hourly_rate'],
                        (float) $row['default_hourly_rate'],
                        $this->now(),
                        $orgId,
                        $id
                    ));
                } elseif ((float) $oldRate !== (float) $row['default_hourly_rate']) {
                    $propagated = (int) $wpdb->query($wpdb->prepare(
                        "UPDATE {$this->table('time_entries')}
                         SET hourly_rate=%f,billable_amount=ROUND((duration_minutes/60)*%f,2),updated_at=%s
                         WHERE organization_id=%d AND project_id=%d AND invoice_id IS NULL AND deleted_at IS NULL AND hourly_rate=%f",
                        (float) $row['default_hourly_rate'],
                        (float) $row['default_hourly_rate'],
                        $this->now(),
                        $orgId,
                        $id,
                        (float) $oldRate
                    ));
                }
            }
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        $this->audit('project.saved', 'project', $id, ['propagated_unbilled_entries' => $propagated]);
        return $this->project($id) ?? [];
    }

    public function delete_project(int $id): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $wpdb->query('START TRANSACTION');
        try {
            $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table('organizations')} WHERE id=%d FOR UPDATE", $orgId));
            $project = $wpdb->get_row($wpdb->prepare(
                "SELECT id,name,code FROM {$this->table('projects')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $id,
                $orgId
            ), ARRAY_A);
            if (! $project) {
                throw new RuntimeException('That project is not available.');
            }
            if (($project['code'] ?? '') === '__unassigned__') {
                throw new RuntimeException('The Unassigned project is retained so deleted-project work always has a safe destination.');
            }
            $history = $this->project_deletion_blockers($id);
            $unassignedId = ($history['time_entries'] + $history['work_suggestions']) > 0 ? $this->ensure_unassigned_project($orgId) : 0;
            $affectedDrafts = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT i.id FROM {$this->table('invoices')} i
                 LEFT JOIN {$this->table('time_entries')} t ON t.invoice_id=i.id AND t.organization_id=i.organization_id
                 WHERE i.organization_id=%d AND i.status='draft' AND i.discarded_at IS NULL
                 AND (i.project_id=%d OR t.project_id=%d)",
                $orgId,
                $id,
                $id
            )) ?: [];
            if ($unassignedId) {
                if ($wpdb->update($this->table('time_entries'), ['project_id' => $unassignedId, 'updated_at' => $this->now()], ['organization_id' => $orgId, 'project_id' => $id]) === false) {
                    throw new RuntimeException('Could not move the project hours to Unassigned.');
                }
                if ($wpdb->update($this->table('work_suggestions'), ['project_id' => $unassignedId, 'updated_at' => $this->now()], ['organization_id' => $orgId, 'project_id' => $id]) === false) {
                    throw new RuntimeException('Could not move the project suggestions to Unassigned.');
                }
            }
            if ($wpdb->update($this->table('invoice_items'), ['project_id' => null], ['organization_id' => $orgId, 'project_id' => $id]) === false
                || $wpdb->update($this->table('invoice_groups'), ['project_id' => null], ['organization_id' => $orgId, 'project_id' => $id]) === false
                || $wpdb->update($this->table('invoices'), ['project_id' => null, 'updated_at' => $this->now()], ['organization_id' => $orgId, 'project_id' => $id]) === false) {
                throw new RuntimeException('Could not detach the deleted project from its invoice history.');
            }
            if ($affectedDrafts) {
                $placeholders = implode(',', array_fill(0, count($affectedDrafts), '%d'));
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$this->table('invoices')} SET draft_dirty=1,updated_at=%s WHERE organization_id=%d AND id IN ({$placeholders})",
                    $this->now(),
                    $orgId,
                    ...array_map('intval', $affectedDrafts)
                ));
            }
            if ($wpdb->delete($this->table('project_aliases'), ['project_id' => $id, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not remove the project aliases.');
            }
            if ($wpdb->delete($this->table('projects'), ['id' => $id, 'organization_id' => $orgId]) !== 1) {
                throw new RuntimeException('Could not delete the project.');
            }
            $this->audit('project.deleted', 'project', $id, [
                'name' => (string) $project['name'],
                'unassigned_project_id' => $unassignedId ?: null,
                'reassigned_time_entries' => $history['time_entries'],
                'reassigned_work_suggestions' => $history['work_suggestions'],
                'affected_drafts' => array_values(array_map('intval', $affectedDrafts)),
            ]);
            $wpdb->query('COMMIT');
            return ['id' => $id, 'deleted' => true, 'unassigned_project_id' => $unassignedId ?: null, 'reassigned_count' => $history['time_entries'] + $history['work_suggestions']];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function team(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ou.*,u.display_name name,u.user_email email
             FROM {$this->table('organization_users')} ou JOIN {$wpdb->users} u ON u.ID=ou.user_id
             WHERE ou.organization_id=%d AND ou.active=1 ORDER BY u.display_name",
            $this->access->organization_id()
        ), ARRAY_A) ?: [];
        return array_map([$this, 'cast_money'], $rows);
    }

    public function save_team_member(array $data): array
    {
        global $wpdb;
        $email = sanitize_email((string) ($data['email'] ?? ''));
        $name = sanitize_text_field((string) ($data['name'] ?? ''));
        $role = sanitize_key((string) ($data['role'] ?? 'worker'));
        if (! is_email($email) || $name === '') {
            throw new RuntimeException('Add the team member’s name and a valid email.');
        }
        if (! in_array($role, ['administrator', 'manager', 'worker'], true)) {
            $role = 'worker';
        }
        $user = get_user_by('email', $email);
        $created = false;
        if (! $user) {
            $base = sanitize_user(strstr($email, '@', true) ?: $name, true) ?: 'gigtally-user';
            $login = $base;
            $suffix = 1;
            while (username_exists($login)) {
                $login = $base . $suffix++;
            }
            $userId = wp_insert_user([
                'user_login' => $login,
                'user_email' => $email,
                'display_name' => $name,
                'user_pass' => wp_generate_password(24, true, true),
                'role' => 'subscriber',
            ]);
            if (is_wp_error($userId)) {
                throw new RuntimeException($userId->get_error_message());
            }
            $user = get_user_by('id', (int) $userId);
            $created = true;
        }
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table('organization_users')} WHERE user_id=%d ORDER BY id LIMIT 1",
            $user->ID
        ), ARRAY_A);
        if ($existing && (int) $existing['organization_id'] !== $this->access->organization_id()) {
            throw new RuntimeException('That WordPress account already belongs to another GigTally organization.');
        }
        $row = [
            'organization_id' => $this->access->organization_id(),
            'user_id' => $user->ID,
            'role' => $role,
            'hourly_rate' => isset($data['hourly_rate']) && $data['hourly_rate'] !== '' ? max(0, (float) $data['hourly_rate']) : null,
            'active' => 1,
            'updated_at' => $this->now(),
        ];
        if ($existing) {
            $wpdb->update($this->table('organization_users'), $row, ['id' => (int) $existing['id'], 'organization_id' => $this->access->organization_id()]);
        } else {
            $row['created_at'] = $this->now();
            $wpdb->insert($this->table('organization_users'), $row);
        }
        if ($created) {
            wp_new_user_notification($user->ID, null, 'user');
        }
        $this->audit('team_member.saved', 'user', $user->ID, ['role' => $role]);
        foreach ($this->team() as $member) {
            if ((int) $member['user_id'] === (int) $user->ID) {
                return $member;
            }
        }
        return [];
    }

    public function time_entries(array $filters = []): array
    {
        global $wpdb;
        $where = ['t.organization_id=%d', 't.deleted_at IS NULL'];
        $args = [$this->access->organization_id()];
        $map = ['project_id' => 't.project_id', 'user_id' => 't.user_id', 'customer_id' => 'p.customer_id'];
        foreach ($map as $key => $column) {
            if (! empty($filters[$key])) {
                $where[] = "{$column}=%d";
                $args[] = (int) $filters[$key];
            }
        }
        if (! empty($filters['from'])) {
            $where[] = 't.entry_date>=%s';
            $args[] = sanitize_text_field((string) $filters['from']);
        }
        if (! empty($filters['to'])) {
            $where[] = 't.entry_date<=%s';
            $args[] = sanitize_text_field((string) $filters['to']);
        }
        if (isset($filters['billable']) && $filters['billable'] !== '') {
            $where[] = 't.billable=%d';
            $args[] = (int) (bool) $filters['billable'];
        }
        if (! empty($filters['status'])) {
            $where[] = 't.status=%s';
            $args[] = sanitize_key((string) $filters['status']);
        }
        if (! empty($filters['uninvoiced'])) {
            $where[] = 't.invoice_id IS NULL';
        }
        if ($this->access->role() === 'worker') {
            $where[] = 't.user_id=%d';
            $args[] = get_current_user_id();
        }
        $perPage = min(200, max(1, (int) ($filters['per_page'] ?? $filters['limit'] ?? 100)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $limitSql = ! empty($filters['all']) ? '' : ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage);
        $sql = "SELECT t.*,p.name project_name,p.customer_id,p.billing_type,p.fixed_price,u.display_name worker_name,c.name customer_name
                FROM {$this->table('time_entries')} t
                JOIN {$this->table('projects')} p ON p.id=t.project_id AND p.organization_id=t.organization_id
                JOIN {$wpdb->users} u ON u.ID=t.user_id
                LEFT JOIN {$this->table('customers')} c ON c.id=p.customer_id AND c.organization_id=p.organization_id
                WHERE " . implode(' AND ', $where) . " ORDER BY t.entry_date DESC,t.created_at DESC,t.id DESC{$limitSql}";
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A) ?: [];
        return array_map([$this, 'format_entry'], $rows);
    }

    public function save_time_entry(array $data, int $id = 0, array $provenance = []): array
    {
        global $wpdb;
        $project = $this->project((int) ($data['project_id'] ?? 0));
        if (! $project) {
            throw new RuntimeException('Choose a valid project.');
        }
        if ($project['status'] === 'archived') {
            throw new RuntimeException('Archived projects cannot receive new time.');
        }
        if (! $id && $project['status'] === 'completed' && empty($data['confirm_completed_project'])) {
            throw new RuntimeException($project['name'] . ' is marked complete — confirm that you want to log time to it.');
        }
        $workerId = get_current_user_id();
        $member = $this->access->membership($workerId);
        if (! $member || (int) $member['organization_id'] !== $this->access->organization_id()) {
            throw new RuntimeException('Your GigTally membership is not available.');
        }
        $duration = (int) ($data['duration_minutes'] ?? 0);
        if ($duration < 1 || $duration > 1440) {
            throw new RuntimeException('Enter a duration between 1 minute and 24 hours.');
        }
        $org = $this->organization() ?? [];
        $entryDate = sanitize_text_field((string) ($data['entry_date'] ?? ''));
        $dateObject = \DateTimeImmutable::createFromFormat('!Y-m-d', $entryDate);
        if (! $dateObject || $dateObject->format('Y-m-d') !== $entryDate) {
            throw new RuntimeException('Choose a valid work date.');
        }
        foreach (['start_time', 'end_time'] as $timeField) {
            if (! empty($data[$timeField]) && ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', (string) $data[$timeField])) {
                throw new RuntimeException('Choose a valid start and end time.');
            }
        }
        $existing = $id ? $this->time_entry($id) : null;
        if ($id && (! $existing || ($this->access->role() === 'worker' && (int) $existing['user_id'] !== $workerId))) {
            throw new RuntimeException('That time entry is not available.');
        }
        if ($existing && ! empty($existing['invoice_id'])) {
            throw new RuntimeException('Invoiced time can only be changed through the invoice correction workflow.');
        }
        $rate = (($project['billing_type'] ?? 'hourly') === 'fixed') ? null : ($existing
            ? $existing['hourly_rate']
            : ($project['default_hourly_rate'] ?? $member['hourly_rate'] ?? $org['default_hourly_rate'] ?? null));
        $rate = $rate === null ? null : max(0, (float) $rate);
        $status = $existing['status'] ?? 'confirmed';
        if ($status === 'invoiced') {
            throw new RuntimeException('Invoiced time cannot be edited.');
        }
        $allowedSources = ['voice', 'text', 'manual', 'agent', 'calendar', 'email', 'api', 'invoice_finalization'];
        $source = $existing
            ? (string) $existing['source']
            : (in_array(($data['source'] ?? 'manual'), $allowedSources, true) ? (string) $data['source'] : 'manual');
        $sourceActor = $existing
            ? (string) ($existing['source_actor'] ?? 'human')
            : (in_array(($provenance['source_actor'] ?? 'human'), ['human', 'agent', 'integration'], true) ? (string) $provenance['source_actor'] : 'human');
        $row = [
            'organization_id' => $this->access->organization_id(),
            'user_id' => $workerId,
            'project_id' => (int) $project['id'],
            'entry_date' => $entryDate,
            'start_time' => empty($data['start_time']) ? null : sanitize_text_field((string) $data['start_time']),
            'end_time' => empty($data['end_time']) ? null : sanitize_text_field((string) $data['end_time']),
            'duration_minutes' => $duration,
            'description' => sanitize_textarea_field((string) ($data['description'] ?? '')),
            'hourly_rate' => $rate,
            'billable' => 1,
            'billable_amount' => $rate === null ? null : round(($duration / 60) * $rate, 2),
            'status' => $status,
            'source' => $source,
            'source_actor' => $sourceActor,
            'source_reference' => $existing['source_reference'] ?? ($provenance['source_reference'] ?? null),
            'suggestion_id' => $existing['suggestion_id'] ?? ($provenance['suggestion_id'] ?? null),
            'confirmed_by' => $existing['confirmed_by'] ?? get_current_user_id(),
            'confirmed_at' => $existing['confirmed_at'] ?? $this->now(),
            'updated_at' => $this->now(),
        ];
        if ($id) {
            if ($wpdb->update($this->table('time_entries'), $row, ['id' => $id, 'organization_id' => $this->access->organization_id()]) === false) {
                throw new RuntimeException('Could not update the time entry.');
            }
        } else {
            $row['created_at'] = $this->now();
            $duplicate = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->table('time_entries')}
                 WHERE organization_id=%d AND user_id=%d AND project_id=%d AND entry_date=%s
                 AND deleted_at IS NULL AND ABS(duration_minutes-%d)<=15
                 AND created_at>=DATE_SUB(%s,INTERVAL 10 MINUTE) ORDER BY id DESC LIMIT 1",
                $this->access->organization_id(),
                $workerId,
                (int) $project['id'],
                $entryDate,
                $duration,
                $this->now()
            ));
            if (! $wpdb->insert($this->table('time_entries'), $row)) {
                throw new RuntimeException('Could not save the time entry.');
            }
            $id = (int) $wpdb->insert_id;
        }
        $this->audit('time_entry.saved', 'time_entry', $id, ['source' => $row['source']]);
        $saved = $this->time_entry($id) ?? [];
        if (! empty($duplicate)) {
            $saved['duplicate_warning'] = 'This looks similar to time you logged in the last 10 minutes.';
        }
        return $saved;
    }

    public function work_suggestions(string $status = 'pending'): array
    {
        global $wpdb;
        $allowed = ['pending', 'accepted', 'dismissed', 'all'];
        $status = in_array($status, $allowed, true) ? $status : 'pending';
        $where = ['s.organization_id=%d', 's.user_id=%d'];
        $args = [$this->access->organization_id(), get_current_user_id()];
        if ($status !== 'all') {
            $where[] = 's.status=%s';
            $args[] = $status;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.*,p.name project_name
             FROM {$this->table('work_suggestions')} s
             LEFT JOIN {$this->table('projects')} p ON p.id=s.project_id AND p.organization_id=s.organization_id
             WHERE " . implode(' AND ', $where) . " ORDER BY s.created_at DESC,s.id DESC LIMIT 200",
            ...$args
        ), ARRAY_A) ?: [];
        return array_map([$this, 'format_work_suggestion'], $rows);
    }

    public function save_work_suggestion(array $data): array
    {
        global $wpdb;
        $description = sanitize_textarea_field((string) ($data['description'] ?? ''));
        if ($description === '') {
            throw new RuntimeException('Describe the work you want to review later.');
        }
        $projectId = empty($data['project_id']) ? null : (int) $data['project_id'];
        if ($projectId && ! $this->project($projectId)) {
            throw new RuntimeException('Choose a valid project or leave it unassigned.');
        }
        $entryDate = sanitize_text_field((string) ($data['entry_date'] ?? ''));
        if ($entryDate !== '') {
            $dateObject = \DateTimeImmutable::createFromFormat('!Y-m-d', $entryDate);
            if (! $dateObject || $dateObject->format('Y-m-d') !== $entryDate) {
                throw new RuntimeException('Choose a valid suggested work date.');
            }
        }
        $duration = isset($data['duration_minutes']) && $data['duration_minutes'] !== '' ? (int) $data['duration_minutes'] : null;
        if ($duration !== null && ($duration < 1 || $duration > 1440)) {
            throw new RuntimeException('Suggested time must be between 1 minute and 24 hours.');
        }
        $source = in_array(($data['source'] ?? 'manual'), ['manual', 'text', 'voice'], true) ? (string) $data['source'] : 'manual';
        $confidence = isset($data['confidence']) && is_numeric($data['confidence'])
            ? min(1, max(0, (float) $data['confidence']))
            : null;
        $now = $this->now();
        if (! $wpdb->insert($this->table('work_suggestions'), [
            'organization_id' => $this->access->organization_id(),
            'user_id' => get_current_user_id(),
            'project_id' => $projectId,
            'suggested_entry_date' => $entryDate ?: null,
            'suggested_duration_minutes' => $duration,
            'description' => $description,
            'source' => $source,
            'source_actor' => 'human',
            'source_reference' => null,
            'source_context' => null,
            'confidence' => $confidence,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ])) {
            throw new RuntimeException('Could not save the work suggestion.');
        }
        $id = (int) $wpdb->insert_id;
        $this->audit('work_suggestion.created', 'work_suggestion', $id, ['source' => $source]);
        return $this->work_suggestion($id) ?? [];
    }

    public function save_calendar_suggestion(array $data): array
    {
        global $wpdb;
        $reference = substr(sanitize_text_field((string) ($data['source_reference'] ?? '')), 0, 255);
        if ($reference === '') {
            throw new RuntimeException('A calendar event reference is required.');
        }
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT s.*,p.name project_name
             FROM {$this->table('work_suggestions')} s
             LEFT JOIN {$this->table('projects')} p ON p.id=s.project_id AND p.organization_id=s.organization_id
             WHERE s.organization_id=%d AND s.user_id=%d AND s.source_actor='integration' AND s.source_reference=%s
             LIMIT 1",
            $this->access->organization_id(),
            get_current_user_id(),
            $reference
        ), ARRAY_A);
        if ($existing) {
            return ['created' => false, 'suggestion' => $this->format_work_suggestion($existing)];
        }

        $description = sanitize_textarea_field((string) ($data['description'] ?? ''));
        if ($description === '') {
            $description = 'Calendar event';
        }
        $projectId = empty($data['project_id']) ? null : (int) $data['project_id'];
        if ($projectId && ! $this->project($projectId)) {
            $projectId = null;
        }
        $entryDate = sanitize_text_field((string) ($data['entry_date'] ?? ''));
        $dateObject = \DateTimeImmutable::createFromFormat('!Y-m-d', $entryDate);
        if (! $dateObject || $dateObject->format('Y-m-d') !== $entryDate) {
            throw new RuntimeException('The calendar event has an invalid work date.');
        }
        $duration = (int) ($data['duration_minutes'] ?? 0);
        if ($duration < 1 || $duration > 1440) {
            throw new RuntimeException('The calendar event duration must be between 1 minute and 24 hours.');
        }
        $context = array_intersect_key((array) ($data['source_context'] ?? []), array_flip([
            'provider', 'calendar_id', 'event_start', 'event_end',
        ]));
        $confidence = isset($data['confidence']) && is_numeric($data['confidence'])
            ? min(1, max(0, (float) $data['confidence']))
            : null;
        $now = $this->now();
        $inserted = $wpdb->insert($this->table('work_suggestions'), [
            'organization_id' => $this->access->organization_id(),
            'user_id' => get_current_user_id(),
            'project_id' => $projectId,
            'suggested_entry_date' => $entryDate,
            'suggested_duration_minutes' => $duration,
            'description' => $description,
            'source' => 'calendar',
            'source_actor' => 'integration',
            'source_reference' => $reference,
            'source_context' => wp_json_encode($context),
            'confidence' => $confidence,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if (! $inserted) {
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT s.*,p.name project_name
                 FROM {$this->table('work_suggestions')} s
                 LEFT JOIN {$this->table('projects')} p ON p.id=s.project_id AND p.organization_id=s.organization_id
                 WHERE s.organization_id=%d AND s.user_id=%d AND s.source_actor='integration' AND s.source_reference=%s
                 LIMIT 1",
                $this->access->organization_id(),
                get_current_user_id(),
                $reference
            ), ARRAY_A);
            if ($existing) {
                return ['created' => false, 'suggestion' => $this->format_work_suggestion($existing)];
            }
            throw new RuntimeException('Could not save the calendar suggestion.');
        }
        $id = (int) $wpdb->insert_id;
        $this->audit('work_suggestion.created', 'work_suggestion', $id, ['source' => 'calendar']);
        return ['created' => true, 'suggestion' => $this->work_suggestion($id) ?? []];
    }

    public function save_email_suggestion(array $data): array
    {
        global $wpdb;
        $reference = substr(sanitize_text_field((string) ($data['source_reference'] ?? '')), 0, 255);
        if (! str_starts_with($reference, 'google_gmail:')) {
            throw new RuntimeException('A valid Gmail thread reference is required.');
        }
        $description = sanitize_textarea_field((string) ($data['description'] ?? '')) ?: 'Email correspondence';
        $projectId = empty($data['project_id']) ? null : (int) $data['project_id'];
        if ($projectId && ! $this->project($projectId)) {
            $projectId = null;
        }
        $entryDate = sanitize_text_field((string) ($data['entry_date'] ?? ''));
        $dateObject = \DateTimeImmutable::createFromFormat('!Y-m-d', $entryDate);
        if (! $dateObject || $dateObject->format('Y-m-d') !== $entryDate) {
            throw new RuntimeException('The email activity has an invalid work date.');
        }
        $duration = (int) ($data['duration_minutes'] ?? 0);
        if ($duration < 1 || $duration > 1440) {
            throw new RuntimeException('The email activity estimate must be between 1 minute and 24 hours.');
        }
        $context = array_intersect_key((array) ($data['source_context'] ?? []), array_flip([
            'provider', 'thread_key', 'message_count', 'first_sent_at', 'last_sent_at',
        ]));
        $confidence = isset($data['confidence']) && is_numeric($data['confidence'])
            ? min(1, max(0, (float) $data['confidence']))
            : null;
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT s.*,p.name project_name
             FROM {$this->table('work_suggestions')} s
             LEFT JOIN {$this->table('projects')} p ON p.id=s.project_id AND p.organization_id=s.organization_id
             WHERE s.organization_id=%d AND s.user_id=%d AND s.source_actor='integration' AND s.source_reference=%s
             LIMIT 1",
            $this->access->organization_id(),
            get_current_user_id(),
            $reference
        ), ARRAY_A);
        if ($existing) {
            if (($existing['status'] ?? '') !== 'pending') {
                return ['created' => false, 'updated' => false, 'suggestion' => $this->format_work_suggestion($existing)];
            }
            $updated = $wpdb->update($this->table('work_suggestions'), [
                'project_id' => $projectId,
                'suggested_entry_date' => $entryDate,
                'suggested_duration_minutes' => $duration,
                'description' => $description,
                'source_context' => wp_json_encode($context),
                'confidence' => $confidence,
                'updated_at' => $this->now(),
            ], [
                'id' => (int) $existing['id'],
                'organization_id' => $this->access->organization_id(),
                'user_id' => get_current_user_id(),
                'status' => 'pending',
            ]);
            if ($updated === false) {
                throw new RuntimeException('Could not update the Gmail suggestion.');
            }
            if ($updated > 0) {
                $this->audit('work_suggestion.updated', 'work_suggestion', (int) $existing['id'], ['source' => 'email']);
            }
            return ['created' => false, 'updated' => $updated > 0, 'suggestion' => $this->work_suggestion((int) $existing['id']) ?? []];
        }

        $now = $this->now();
        $inserted = $wpdb->insert($this->table('work_suggestions'), [
            'organization_id' => $this->access->organization_id(),
            'user_id' => get_current_user_id(),
            'project_id' => $projectId,
            'suggested_entry_date' => $entryDate,
            'suggested_duration_minutes' => $duration,
            'description' => $description,
            'source' => 'email',
            'source_actor' => 'integration',
            'source_reference' => $reference,
            'source_context' => wp_json_encode($context),
            'confidence' => $confidence,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if (! $inserted) {
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT s.*,p.name project_name
                 FROM {$this->table('work_suggestions')} s
                 LEFT JOIN {$this->table('projects')} p ON p.id=s.project_id AND p.organization_id=s.organization_id
                 WHERE s.organization_id=%d AND s.user_id=%d AND s.source_actor='integration' AND s.source_reference=%s
                 LIMIT 1",
                $this->access->organization_id(),
                get_current_user_id(),
                $reference
            ), ARRAY_A);
            if ($existing) {
                return ['created' => false, 'updated' => false, 'suggestion' => $this->format_work_suggestion($existing)];
            }
            throw new RuntimeException('Could not save the Gmail suggestion.');
        }
        $id = (int) $wpdb->insert_id;
        $this->audit('work_suggestion.created', 'work_suggestion', $id, ['source' => 'email']);
        return ['created' => true, 'updated' => false, 'suggestion' => $this->work_suggestion($id) ?? []];
    }

    public function match_active_project(string $text): ?array
    {
        $haystack = $this->normalize_identifier($text);
        if ($haystack === '') {
            return null;
        }
        $matches = [];
        foreach ($this->projects(['status' => 'active']) as $project) {
            $identifiers = array_merge([(string) $project['name']], (array) ($project['aliases'] ?? []));
            foreach ($identifiers as $identifier) {
                $needle = $this->normalize_identifier((string) $identifier);
                if (strlen($needle) >= 3 && preg_match('/(?:^|\s)' . preg_quote($needle, '/') . '(?:$|\s)/u', $haystack)) {
                    $matches[(int) $project['id']] = $project;
                    break;
                }
            }
        }
        return count($matches) === 1 ? array_values($matches)[0] : null;
    }

    public function save_work_suggestions(array $suggestions): array
    {
        global $wpdb;
        $suggestions = array_values($suggestions);
        if (! $suggestions || count($suggestions) > 10) {
            throw new RuntimeException('Save between 1 and 10 suggestions at a time.');
        }
        $wpdb->query('START TRANSACTION');
        try {
            $saved = [];
            foreach ($suggestions as $suggestion) {
                if (! is_array($suggestion)) {
                    throw new RuntimeException('One of the work suggestions is not valid.');
                }
                $saved[] = $this->save_work_suggestion($suggestion);
            }
            $wpdb->query('COMMIT');
            return $saved;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function accept_work_suggestion(int $id, array $data): array
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            $suggestion = $this->work_suggestion($id, true);
            if (! $suggestion || $suggestion['status'] !== 'pending') {
                throw new RuntimeException('That work suggestion is no longer available for review.');
            }
            $entry = $this->save_time_entry([
                'project_id' => $data['project_id'] ?? $suggestion['project_id'],
                'entry_date' => $data['entry_date'] ?? $suggestion['suggested_entry_date'],
                'duration_minutes' => $data['duration_minutes'] ?? $suggestion['suggested_duration_minutes'],
                'description' => $data['description'] ?? $suggestion['description'],
                'source' => $suggestion['source'],
                'confirm_completed_project' => ! empty($data['confirm_completed_project']),
            ], 0, [
                'source_actor' => $suggestion['source_actor'],
                'source_reference' => $suggestion['source_reference'],
                'suggestion_id' => $id,
            ]);
            $updated = $wpdb->update($this->table('work_suggestions'), [
                'status' => 'accepted',
                'reviewed_by' => get_current_user_id(),
                'reviewed_at' => $this->now(),
                'accepted_entry_id' => (int) $entry['id'],
                'updated_at' => $this->now(),
            ], [
                'id' => $id,
                'organization_id' => $this->access->organization_id(),
                'user_id' => get_current_user_id(),
                'status' => 'pending',
            ]);
            if ($updated !== 1) {
                throw new RuntimeException('Could not accept the work suggestion.');
            }
            $this->audit('work_suggestion.accepted', 'work_suggestion', $id, ['time_entry_id' => (int) $entry['id']]);
            $wpdb->query('COMMIT');
            return ['suggestion' => $this->work_suggestion($id), 'entry' => $entry];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function dismiss_work_suggestion(int $id): array
    {
        global $wpdb;
        $suggestion = $this->work_suggestion($id);
        if (! $suggestion || $suggestion['status'] !== 'pending') {
            throw new RuntimeException('That work suggestion is no longer available for review.');
        }
        $updated = $wpdb->update($this->table('work_suggestions'), [
            'status' => 'dismissed',
            'reviewed_by' => get_current_user_id(),
            'reviewed_at' => $this->now(),
            'updated_at' => $this->now(),
        ], [
            'id' => $id,
            'organization_id' => $this->access->organization_id(),
            'user_id' => get_current_user_id(),
            'status' => 'pending',
        ]);
        if ($updated !== 1) {
            throw new RuntimeException('Could not dismiss the work suggestion.');
        }
        $this->audit('work_suggestion.dismissed', 'work_suggestion', $id);
        return $this->work_suggestion($id) ?? [];
    }

    private function work_suggestion(int $id, bool $forUpdate = false): ?array
    {
        global $wpdb;
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT s.*,p.name project_name
             FROM {$this->table('work_suggestions')} s
             LEFT JOIN {$this->table('projects')} p ON p.id=s.project_id AND p.organization_id=s.organization_id
             WHERE s.id=%d AND s.organization_id=%d AND s.user_id=%d LIMIT 1{$lock}",
            $id,
            $this->access->organization_id(),
            get_current_user_id()
        ), ARRAY_A);
        return $row ? $this->format_work_suggestion($row) : null;
    }

    public function save_time_entries(array $entries): array
    {
        global $wpdb;
        $entries = array_values($entries);
        if (! $entries || count($entries) > 10) {
            throw new RuntimeException('Review between 1 and 10 work entries at a time.');
        }
        $wpdb->query('START TRANSACTION');
        try {
            $saved = [];
            foreach ($entries as $entry) {
                if (! is_array($entry)) {
                    throw new RuntimeException('One of the work entries is not valid.');
                }
                $saved[] = $this->save_time_entry($entry);
            }
            $wpdb->query('COMMIT');
            return $saved;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function time_entry(int $id): ?array
    {
        global $wpdb;
        $where = ['t.id=%d', 't.organization_id=%d', 't.deleted_at IS NULL'];
        $args = [$id, $this->access->organization_id()];
        if ($this->access->role() === 'worker') {
            $where[] = 't.user_id=%d';
            $args[] = get_current_user_id();
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT t.*,p.name project_name,p.customer_id,u.display_name worker_name,c.name customer_name
             FROM {$this->table('time_entries')} t
             JOIN {$this->table('projects')} p ON p.id=t.project_id AND p.organization_id=t.organization_id
             JOIN {$wpdb->users} u ON u.ID=t.user_id
             LEFT JOIN {$this->table('customers')} c ON c.id=p.customer_id AND c.organization_id=p.organization_id
             WHERE " . implode(' AND ', $where) . ' LIMIT 1',
            ...$args
        ), ARRAY_A);
        return $row ? $this->format_entry($row) : null;
    }

    public function approve_time_entry(int $id): array
    {
        global $wpdb;
        $entry = $this->time_entry($id);
        if (! $entry || ! empty($entry['invoice_id'])) {
            throw new RuntimeException('That time entry cannot be approved.');
        }
        if ($entry['status'] !== 'confirmed' && $entry['status'] !== 'approved') {
            throw new RuntimeException('Only confirmed time can be approved.');
        }
        if ($wpdb->update($this->table('time_entries'), ['status' => 'approved', 'updated_at' => $this->now()], [
            'id' => $id,
            'organization_id' => $this->access->organization_id(),
        ]) === false) {
            throw new RuntimeException('Could not approve the time entry.');
        }
        $this->audit('time_entry.approved', 'time_entry', $id);
        return $this->time_entry($id) ?? [];
    }

    public function approve_time_period(array $data): array
    {
        global $wpdb;
        $from = $this->valid_date((string) ($data['from'] ?? ''), 'Choose a valid approval start date.');
        $to = $this->valid_date((string) ($data['to'] ?? ''), 'Choose a valid approval end date.');
        if ($from > $to) {
            throw new RuntimeException('The approval start date must not be after the end date.');
        }
        $orgId = $this->access->organization_id();
        $where = ['organization_id=%d', 'entry_date BETWEEN %s AND %s', "status='confirmed'", 'invoice_id IS NULL', 'deleted_at IS NULL'];
        $args = [$orgId, $from, $to];
        $projectId = (int) ($data['project_id'] ?? 0);
        if ($projectId) {
            if (! $this->project($projectId)) {
                throw new RuntimeException('Choose a valid project.');
            }
            $where[] = 'project_id=%d';
            $args[] = $projectId;
        }
        $userId = (int) ($data['user_id'] ?? 0);
        if ($userId) {
            $where[] = 'user_id=%d';
            $args[] = $userId;
        }
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table('time_entries')} SET status='approved',updated_at=%s WHERE " . implode(' AND ', $where),
            $this->now(),
            ...$args
        ));
        if ($updated === false) {
            throw new RuntimeException('Could not approve the selected time.');
        }
        $this->audit('time_entry.period_approved', 'time_entry', null, [
            'from' => $from,
            'to' => $to,
            'project_id' => $projectId ?: null,
            'user_id' => $userId ?: null,
            'approved_count' => (int) $updated,
        ]);
        return ['approved_count' => (int) $updated, 'from' => $from, 'to' => $to];
    }

    public function delete_time_entry(int $id): array
    {
        global $wpdb;
        $entry = $this->time_entry($id);
        if (! $entry) {
            throw new RuntimeException('That time entry is not available.');
        }
        if (! empty($entry['invoice_id'])) {
            throw new RuntimeException('Invoice-attached time can only be deleted through the invoice correction workflow.');
        }
        if ($wpdb->update($this->table('time_entries'), [
            'deleted_at' => $this->now(),
            'deleted_by' => get_current_user_id(),
            'updated_at' => $this->now(),
        ], ['id' => $id, 'organization_id' => $this->access->organization_id()]) === false) {
            throw new RuntimeException('Could not delete the time entry.');
        }
        $this->audit('time_entry.deleted', 'time_entry', $id);
        return ['id' => $id, 'deleted' => true];
    }

    public function resolve_rate_prompt(int $id, array $data): array
    {
        global $wpdb;
        $project = $this->project($id);
        if (! $project || $project['status'] === 'archived') {
            throw new RuntimeException('That project is not available.');
        }
        if (! empty($data['dismiss'])) {
            if ($wpdb->update($this->table('projects'), [
                'rate_prompt_dismissed_at' => $this->now(),
                'updated_at' => $this->now(),
            ], ['id' => $id, 'organization_id' => $this->access->organization_id()]) === false) {
                throw new RuntimeException('Could not dismiss the rate reminder.');
            }
            $this->audit('project.rate_prompt_dismissed', 'project', $id);
            return ['id' => $id, 'dismissed' => true];
        }
        if (! array_key_exists('rate', $data) || $data['rate'] === '' || ! is_numeric($data['rate'])) {
            throw new RuntimeException('Enter an hourly rate, including 0 for intentionally free work.');
        }
        $rate = max(0, (float) $data['rate']);
        $wpdb->query('START TRANSACTION');
        try {
            if ($wpdb->update($this->table('projects'), [
                'default_hourly_rate' => $rate,
                'rate_prompt_dismissed_at' => $this->now(),
                'updated_at' => $this->now(),
            ], ['id' => $id, 'organization_id' => $this->access->organization_id()]) === false) {
                throw new RuntimeException('Could not save the project rate.');
            }
            if (! empty($data['apply_to_unbilled'])) {
                $amountExpression = $wpdb->prepare('ROUND((duration_minutes/60)*%f,2)', $rate);
                $updated = $wpdb->query($wpdb->prepare(
                    "UPDATE {$this->table('time_entries')} SET hourly_rate=%f,billable_amount={$amountExpression},updated_at=%s
                     WHERE organization_id=%d AND project_id=%d AND hourly_rate IS NULL
                     AND invoice_id IS NULL AND deleted_at IS NULL",
                    $rate,
                    $this->now(),
                    $this->access->organization_id(),
                    $id
                ));
                if ($updated === false) {
                    throw new RuntimeException('Could not apply the rate to existing time.');
                }
            }
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        $this->audit('project.rate_prompt_resolved', 'project', $id, ['applied_to_unbilled' => ! empty($data['apply_to_unbilled'])]);
        return $this->project($id) ?? [];
    }

    public function report(array $filters): array
    {
        $entries = $this->time_entries($filters + ['all' => true]);
        return [
            'entries' => $entries,
            'totals' => [
                'minutes' => array_sum(array_column($entries, 'duration_minutes')),
                'billable_minutes' => array_sum(array_map(static fn ($e) => $e['billable'] ? $e['duration_minutes'] : 0, $entries)),
                'billable_value' => round(array_sum(array_map(static fn (array $entry): float => (float) ($entry['billable_amount'] ?? 0), $entries)), 2),
                'unrated_minutes' => array_sum(array_map(static fn (array $entry): int => ($entry['billing_type'] ?? 'hourly') === 'hourly' && $entry['billable'] && $entry['hourly_rate'] === null ? $entry['duration_minutes'] : 0, $entries)),
            ],
        ];
    }

    public function invoices(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT i.*,c.name customer_name,p.name project_name
             FROM {$this->table('invoices')} i JOIN {$this->table('customers')} c ON c.id=i.customer_id
             LEFT JOIN {$this->table('projects')} p ON p.id=i.project_id
             WHERE i.organization_id=%d AND i.discarded_at IS NULL ORDER BY i.invoice_date DESC,i.id DESC",
            $this->access->organization_id()
        ), ARRAY_A) ?: [];
        return array_map(fn (array $row): array => $this->format_invoice($row), $rows);
    }

    public function invoice(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT i.*,c.name customer_name,c.company customer_company,c.email customer_email,c.billing_address,
                    p.name project_name
             FROM {$this->table('invoices')} i JOIN {$this->table('customers')} c ON c.id=i.customer_id
             LEFT JOIN {$this->table('projects')} p ON p.id=i.project_id
             WHERE i.id=%d AND i.organization_id=%d",
            $id,
            $this->access->organization_id()
        ), ARRAY_A);
        if (! $row) {
            return null;
        }
        $row = $this->format_invoice($row);
        $row['items'] = array_map([$this, 'format_invoice_item'], $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table('invoice_items')} WHERE invoice_id=%d AND organization_id=%d ORDER BY service_start,id",
            $id,
            $this->access->organization_id()
        ), ARRAY_A) ?: []);
        foreach ($row['items'] as &$item) {
            $item['service_start'] = $item['service_start'] ?: $row['invoice_date'];
            $item['service_end'] = $item['service_end'] ?: $item['service_start'];
        }
        unset($item);
        $row['presentation_groups'] = array_map([$this, 'format_invoice_group'], $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table('invoice_groups')} WHERE invoice_id=%d AND organization_id=%d ORDER BY service_start,project_name,rate,id",
            $id,
            $this->access->organization_id()
        ), ARRAY_A) ?: []);
        $row['total_minutes'] = array_sum(array_map(static fn (array $item): int => (int) ($item['duration_minutes'] ?? round((float) $item['quantity'] * 60)), $row['items']));
        $row['service_from'] = $row['period_start'] ?: ($row['items'] ? min(array_column($row['items'], 'service_start')) : null);
        $row['service_to'] = $row['period_end'] ?: ($row['items'] ? max(array_column($row['items'], 'service_end')) : null);
        $row['needs_context_count'] = count(array_filter($row['presentation_groups'], static fn (array $group): bool => ! empty($group['needs_context'])));
        $row['artifacts'] = array_map([$this, 'format_artifact'], $wpdb->get_results($wpdb->prepare(
            "SELECT id,invoice_id,revision_number,sent_at,pdf_sha256,artifact_source,created_by,created_at
             FROM {$this->table('invoice_artifacts')} WHERE invoice_id=%d AND organization_id=%d ORDER BY revision_number",
            $id,
            $this->access->organization_id()
        ), ARRAY_A) ?: []);
        $row['events'] = $wpdb->get_results($wpdb->prepare(
            "SELECT id,event_type,actor_user_id,artifact_id,context,created_at
             FROM {$this->table('invoice_events')} WHERE invoice_id=%d AND organization_id=%d ORDER BY id",
            $id,
            $this->access->organization_id()
        ), ARRAY_A) ?: [];
        return $row;
    }

    public function create_invoice(array $data): array
    {
        global $wpdb;
        $customer = $this->customer((int) ($data['customer_id'] ?? 0));
        if (! $customer) {
            throw new RuntimeException('Choose a valid customer.');
        }
        $projectId = (int) ($data['project_id'] ?? 0);
        $selectedProject = $projectId ? $this->invoice_project($projectId, (int) $customer['id']) : null;
        $org = $this->organization() ?? [];
        $timezone = new \DateTimeZone(in_array($org['timezone'] ?? '', timezone_identifiers_list(), true) ? $org['timezone'] : 'UTC');
        $todayObject = new \DateTimeImmutable('now', $timezone);
        $today = $todayObject->format('Y-m-d');
        $paymentTermsDays = (int) ($org['invoice_terms'] ?? 30);
        $due = $todayObject->modify('+' . $paymentTermsDays . ' days')->format('Y-m-d');
        $from = $this->valid_date((string) ($data['from'] ?? $todayObject->format('Y-m-01')), 'Choose a valid invoice start date.');
        $to = $this->valid_date((string) ($data['to'] ?? $today), 'Choose a valid invoice end date.');
        if ($from > $to) {
            throw new RuntimeException('The invoice start date must not be after the end date.');
        }
        $now = $this->now();
        $orgId = $this->access->organization_id();
        $defaultNotes = trim((string) ($org['invoice_payment_instructions'] ?? ''));
        if ($defaultNotes === '') {
            $defaultNotes = 'Thank you for your business.';
        }
        $invoiceNotes = sanitize_textarea_field((string) (array_key_exists('notes', $data) ? $data['notes'] : $defaultNotes));

        $wpdb->query('START TRANSACTION');
        try {
            if ($selectedProject && ($selectedProject['billing_type'] ?? 'hourly') === 'fixed') {
                $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table('projects')} WHERE id=%d AND organization_id=%d FOR UPDATE", $projectId, $orgId));
                $existingFixedInvoice = $wpdb->get_row($wpdb->prepare(
                    "SELECT i.invoice_number,i.status FROM {$this->table('invoice_items')} ii
                     JOIN {$this->table('invoices')} i ON i.id=ii.invoice_id AND i.organization_id=ii.organization_id
                     WHERE ii.organization_id=%d AND ii.project_id=%d AND ii.billing_type='fixed' AND i.discarded_at IS NULL
                     ORDER BY i.id LIMIT 1 FOR UPDATE",
                    $orgId,
                    $projectId
                ), ARRAY_A);
                if ($existingFixedInvoice) {
                    throw new RuntimeException('This fixed-price project is already included on invoice ' . $existingFixedInvoice['invoice_number'] . '.');
                }
            }
            $whereProject = $projectId ? $wpdb->prepare(' AND t.project_id=%d', $projectId) : '';
            $entries = $wpdb->get_results($wpdb->prepare(
                "SELECT t.*,p.name project_name,p.billing_type,p.fixed_price,p.invoice_terms_override FROM {$this->table('time_entries')} t
                 JOIN {$this->table('projects')} p ON p.id=t.project_id AND p.organization_id=t.organization_id
                 WHERE t.organization_id=%d AND p.customer_id=%d{$whereProject}
                 AND t.entry_date BETWEEN %s AND %s AND t.status='approved' AND t.billable=1
                 AND t.invoice_id IS NULL AND t.deleted_at IS NULL AND (p.billing_type='fixed' OR t.hourly_rate IS NOT NULL)
                 AND (p.billing_type<>'fixed' OR NOT EXISTS (
                    SELECT 1 FROM {$this->table('invoice_items')} prior_item
                    JOIN {$this->table('invoices')} prior_invoice ON prior_invoice.id=prior_item.invoice_id AND prior_invoice.organization_id=prior_item.organization_id
                    WHERE prior_item.organization_id=p.organization_id AND prior_item.project_id=p.id AND prior_item.billing_type='fixed' AND prior_invoice.discarded_at IS NULL
                 ))
                 ORDER BY t.entry_date,t.id FOR UPDATE",
                $orgId,
                (int) $customer['id'],
                $from,
                $to
            ), ARRAY_A) ?: [];
            if (! $entries && ! ($selectedProject && ($selectedProject['billing_type'] ?? 'hourly') === 'fixed')) {
                throw new RuntimeException('No approved, billable, uninvoiced work matched that selection.');
            }
            $projectIds = array_values(array_unique(array_map(static fn (array $entry): int => (int) $entry['project_id'], $entries)));
            if ($selectedProject && $selectedProject['invoice_terms_override'] !== null) {
                $paymentTermsDays = (int) $selectedProject['invoice_terms_override'];
                $due = $todayObject->modify('+' . $paymentTermsDays . ' days')->format('Y-m-d');
            } elseif (count($projectIds) === 1 && $entries[0]['invoice_terms_override'] !== null) {
                $paymentTermsDays = (int) $entries[0]['invoice_terms_override'];
                $due = $todayObject->modify('+' . $paymentTermsDays . ' days')->format('Y-m-d');
            }
            $fixedProjects = [];
            $subtotal = 0.0;
            foreach ($entries as $entry) {
                if (($entry['billing_type'] ?? 'hourly') === 'fixed') {
                    $fixedProjects[(int) $entry['project_id']] = [
                        'price' => (float) ($entry['fixed_price'] ?? 0),
                        'name' => (string) $entry['project_name'],
                        'description' => (string) ($entry['project_name'] ?? ''),
                    ];
                } else {
                    $subtotal += (float) $entry['billable_amount'];
                }
            }
            if ($selectedProject && ($selectedProject['billing_type'] ?? 'hourly') === 'fixed') {
                $fixedProjects[(int) $selectedProject['id']] = [
                    'price' => (float) ($selectedProject['fixed_price'] ?? 0),
                    'name' => (string) $selectedProject['name'],
                    'description' => trim((string) ($selectedProject['description'] ?? '')) ?: (string) $selectedProject['name'],
                ];
            }
            $subtotal = round($subtotal + array_sum(array_column($fixedProjects, 'price')), 2);
            $tax = round($subtotal * ((float) ($org['tax_rate'] ?? 0) / 100), 2);
            $year = (int) $todayObject->format('Y');
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$this->table('invoice_sequences')} (organization_id,sequence_year,next_sequence,updated_at) VALUES (%d,%d,1,%s)",
                $orgId,
                $year,
                $now
            ));
            $sequence = $wpdb->get_row($wpdb->prepare(
                "SELECT next_sequence FROM {$this->table('invoice_sequences')} WHERE organization_id=%d AND sequence_year=%d FOR UPDATE",
                $orgId,
                $year
            ), ARRAY_A);
            if (! $sequence) {
                throw new RuntimeException('Could not reserve an invoice number.');
            }
            $next = (int) $sequence['next_sequence'];
            $number = sprintf('%04d-%03d', $year, $next);
            if ($wpdb->update($this->table('invoice_sequences'), ['next_sequence' => $next + 1, 'updated_at' => $now], [
                'organization_id' => $orgId,
                'sequence_year' => $year,
            ]) === false) {
                throw new RuntimeException('Could not advance the invoice sequence.');
            }
            if (! $wpdb->insert($this->table('invoices'), [
                'organization_id' => $orgId,
                'customer_id' => (int) $customer['id'],
                'project_id' => $projectId ?: null,
                'invoice_number' => $number,
                'invoice_date' => $today,
                'due_date' => $due,
                'payment_terms_days' => $paymentTermsDays,
                'period_start' => $from,
                'period_end' => $to,
                'period_type' => $this->invoice_period_type($from, $to),
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => $subtotal + $tax,
                'balance_due' => $subtotal + $tax,
                'status' => 'draft',
                'include_details' => ! empty($data['include_details']) ? 1 : 0,
                'notes' => $invoiceNotes,
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new RuntimeException('Could not create the invoice Draft.');
            }
            $invoiceId = (int) $wpdb->insert_id;
            $allocatedFixedProjects = [];
            foreach ($entries as $entry) {
                $billingType = ($entry['billing_type'] ?? 'hourly') === 'fixed' ? 'fixed' : 'hourly';
                $isFirstFixedLine = $billingType === 'fixed' && empty($allocatedFixedProjects[(int) $entry['project_id']]);
                if ($billingType === 'fixed') {
                    $allocatedFixedProjects[(int) $entry['project_id']] = true;
                }
                $lineRate = $billingType === 'fixed' ? (float) ($entry['fixed_price'] ?? 0) : (float) $entry['hourly_rate'];
                $lineQuantity = $billingType === 'fixed' ? ($isFirstFixedLine ? 1 : 0) : round($entry['duration_minutes'] / 60, 2);
                $lineAmount = $billingType === 'fixed' ? ($isFirstFixedLine ? $lineRate : 0) : (float) $entry['billable_amount'];
                if (! $wpdb->insert($this->table('invoice_items'), [
                    'organization_id' => $orgId,
                    'invoice_id' => $invoiceId,
                    'time_entry_id' => (int) $entry['id'],
                    'service_start' => $entry['entry_date'],
                    'service_end' => $entry['entry_date'],
                    'duration_minutes' => (int) $entry['duration_minutes'],
                    'project_id' => (int) $entry['project_id'],
                    'project_name' => $entry['project_name'],
                    'description' => $entry['description'] ?: $entry['project_name'],
                    'billing_type' => $billingType,
                    'quantity' => $lineQuantity,
                    'rate' => $lineRate,
                    'amount' => $lineAmount,
                    'created_at' => $now,
                ])) {
                    throw new RuntimeException('Could not snapshot an invoice line.');
                }
                if ($wpdb->update($this->table('time_entries'), ['invoice_id' => $invoiceId, 'status' => 'invoiced', 'updated_at' => $now], ['id' => (int) $entry['id'], 'organization_id' => $orgId, 'invoice_id' => null]) !== 1) {
                    throw new RuntimeException('Could not attach all selected time to the invoice.');
                }
            }
            foreach ($fixedProjects as $fixedProjectId => $fixedProject) {
                if (! empty($allocatedFixedProjects[$fixedProjectId])) {
                    continue;
                }
                if (! $wpdb->insert($this->table('invoice_items'), [
                    'organization_id' => $orgId,
                    'invoice_id' => $invoiceId,
                    'time_entry_id' => null,
                    'service_start' => $from,
                    'service_end' => $to,
                    'duration_minutes' => 0,
                    'project_id' => (int) $fixedProjectId,
                    'project_name' => $fixedProject['name'],
                    'description' => $fixedProject['description'],
                    'billing_type' => 'fixed',
                    'quantity' => 1,
                    'rate' => $fixedProject['price'],
                    'amount' => $fixedProject['price'],
                    'created_at' => $now,
                ])) {
                    throw new RuntimeException('Could not snapshot the fixed-price invoice line.');
                }
            }
            $this->replace_invoice_groups($invoiceId);
            $this->append_invoice_event($invoiceId, 'created', null, ['entries' => count($entries)]);
            $wpdb->query('COMMIT');
            $this->audit('invoice.created', 'invoice', $invoiceId, ['entries' => count($entries), 'invoice_number' => $number]);
            return $this->invoice($invoiceId) ?? [];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function update_invoice_status(int $id, string $status): array
    {
        return match ($status) {
            'sent' => $this->mark_invoice_sent($id),
            'paid' => $this->mark_invoice_paid($id),
            'draft' => $this->reopen_invoice($id),
            default => throw new RuntimeException('That invoice transition is not available.'),
        };
    }

    public function invoice_period_suggestion(int $customerId, int $projectId = 0): array
    {
        global $wpdb;
        $customer = $this->customer($customerId);
        if (! $customer) {
            throw new RuntimeException('Choose a valid customer.');
        }
        if ($projectId) {
            $this->invoice_project($projectId, $customerId);
        }
        $orgId = $this->access->organization_id();
        $projectSql = $projectId ? $wpdb->prepare(
            " AND (i.project_id=%d OR EXISTS (SELECT 1 FROM {$this->table('invoice_items')} ii WHERE ii.invoice_id=i.id AND ii.organization_id=i.organization_id AND ii.project_id=%d))",
            $projectId,
            $projectId
        ) : '';
        $last = $wpdb->get_row($wpdb->prepare(
            "SELECT i.id,i.invoice_number,i.period_start,i.period_end,i.period_type
             FROM {$this->table('invoices')} i
             WHERE i.organization_id=%d AND i.customer_id=%d AND i.discarded_at IS NULL
             AND i.period_start IS NOT NULL AND i.period_end IS NOT NULL{$projectSql}
             ORDER BY i.period_end DESC,i.id DESC LIMIT 1",
            $orgId,
            $customerId
        ), ARRAY_A);
        $org = $this->organization() ?? [];
        $timezone = new \DateTimeZone(in_array($org['timezone'] ?? '', timezone_identifiers_list(), true) ? $org['timezone'] : 'UTC');
        $today = new \DateTimeImmutable('now', $timezone);
        if ($last) {
            $start = (new \DateTimeImmutable((string) $last['period_end']))->modify('+1 day');
            $type = in_array($last['period_type'], ['single_day', 'weekly', 'monthly', 'custom'], true) ? (string) $last['period_type'] : 'custom';
            $end = match ($type) {
                'single_day' => $start,
                'weekly' => $start->modify('+6 days'),
                'monthly' => $start->modify('last day of this month'),
                default => $start->modify('+' . max(0, (new \DateTimeImmutable((string) $last['period_start']))->diff(new \DateTimeImmutable((string) $last['period_end']))->days) . ' days'),
            };
        } else {
            $start = $today->modify('first day of this month');
            $end = $today;
            $type = $this->invoice_period_type($start->format('Y-m-d'), $end->format('Y-m-d'));
        }
        $whereProject = $projectId ? $wpdb->prepare(' AND t.project_id=%d', $projectId) : '';
        $earlier = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table('time_entries')} t
             JOIN {$this->table('projects')} p ON p.id=t.project_id AND p.organization_id=t.organization_id
             WHERE t.organization_id=%d AND p.customer_id=%d{$whereProject}
             AND t.billable=1 AND t.invoice_id IS NULL AND t.deleted_at IS NULL AND t.entry_date<%s",
            $orgId,
            $customerId,
            $start->format('Y-m-d')
        ));
        return [
            'last' => $last ? [
                'invoice_id' => (int) $last['id'],
                'invoice_number' => (string) $last['invoice_number'],
                'period_start' => (string) $last['period_start'],
                'period_end' => (string) $last['period_end'],
                'period_type' => (string) $last['period_type'],
            ] : null,
            'suggested_start' => $start->format('Y-m-d'),
            'suggested_end' => $end->format('Y-m-d'),
            'suggested_type' => $type,
            'earlier_unbilled_count' => $earlier,
        ];
    }

    public function update_invoice_period(int $invoiceId, array $data): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $start = $this->valid_date((string) ($data['period_start'] ?? ''), 'Choose a valid billing-period start date.');
        $end = $this->valid_date((string) ($data['period_end'] ?? ''), 'Choose a valid billing-period end date.');
        if ($start > $end) {
            throw new RuntimeException('The billing-period start must not be after its end.');
        }
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $invoiceId,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('The billing period can only be changed on an active Draft.');
            }
            $outside = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table('time_entries')} WHERE organization_id=%d AND invoice_id=%d AND deleted_at IS NULL AND (entry_date<%s OR entry_date>%s)",
                $orgId,
                $invoiceId,
                $start,
                $end
            ));
            if ($outside > 0) {
                throw new RuntimeException("{$outside} attached work " . ($outside === 1 ? 'entry falls' : 'entries fall') . ' outside that billing period. Edit or unbill the work first.');
            }
            if ($wpdb->update($this->table('invoices'), [
                'period_start' => $start,
                'period_end' => $end,
                'period_type' => $this->invoice_period_type($start, $end),
                'updated_at' => $this->now(),
            ], ['id' => $invoiceId, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not save the billing period.');
            }
            $this->replace_invoice_groups($invoiceId);
            $this->append_invoice_event($invoiceId, 'period_updated', null, ['period_start' => $start, 'period_end' => $end]);
            $wpdb->query('COMMIT');
            $this->audit('invoice.period_updated', 'invoice', $invoiceId, ['period_start' => $start, 'period_end' => $end]);
            return $this->invoice($invoiceId) ?? [];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function update_invoice_group(int $invoiceId, int $groupId, array $data): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $summary = trim(sanitize_textarea_field((string) ($data['summary'] ?? '')));
        if ($summary === '' || Invoice_Presenter::needs_context($summary)) {
            throw new RuntimeException('Add a specific summary of the work completed during this service period.');
        }
        $start = $this->valid_date((string) ($data['service_start'] ?? ''), 'Choose a valid service start date.');
        $end = $this->valid_date((string) ($data['service_end'] ?? ''), 'Choose a valid service end date.');
        if ($start > $end) {
            throw new RuntimeException('The service start date must not be after the end date.');
        }

        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $invoiceId,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('Only an active Draft summary can be edited.');
            }
            if ((int) $invoice['draft_dirty'] === 1) {
                throw new RuntimeException('Rebuild the corrected Draft before editing its summaries.');
            }
            if ((! empty($invoice['period_start']) && $start < $invoice['period_start']) || (! empty($invoice['period_end']) && $end > $invoice['period_end'])) {
                throw new RuntimeException('Keep the service summary inside the invoice billing period.');
            }
            $group = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoice_groups')} WHERE id=%d AND invoice_id=%d AND organization_id=%d FOR UPDATE",
                $groupId,
                $invoiceId,
                $orgId
            ), ARRAY_A);
            if (! $group) {
                throw new RuntimeException('That service-period summary is unavailable.');
            }
            if ($wpdb->update($this->table('invoice_groups'), [
                'service_start' => $start,
                'service_end' => $end,
                'summary' => $summary,
                'summary_source' => 'manual',
                'needs_context' => 0,
                'updated_at' => $this->now(),
            ], ['id' => $groupId, 'invoice_id' => $invoiceId, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not save the service-period summary.');
            }
            $this->append_invoice_event($invoiceId, 'presentation_updated', null, ['group_id' => $groupId]);
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        $this->audit('invoice.presentation_updated', 'invoice', $invoiceId, ['group_id' => $groupId]);
        return $this->invoice($invoiceId) ?? [];
    }

    public function update_invoice_presentation(int $invoiceId, array $data): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $include = ! empty($data['include_details']) ? 1 : 0;
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $invoiceId,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('Only an active Draft presentation can be changed.');
            }
            if ((int) $invoice['draft_dirty'] === 1) {
                throw new RuntimeException('Rebuild the corrected Draft before changing its presentation.');
            }
            if ($wpdb->update($this->table('invoices'), [
                'include_details' => $include,
                'updated_at' => $this->now(),
            ], ['id' => $invoiceId, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not update the invoice presentation.');
            }
            $this->append_invoice_event($invoiceId, 'presentation_updated', null, ['include_details' => (bool) $include]);
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        $this->audit('invoice.presentation_updated', 'invoice', $invoiceId, ['include_details' => (bool) $include]);
        return $this->invoice($invoiceId) ?? [];
    }

    public function update_invoice_notes(int $invoiceId, array $data): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $notes = sanitize_textarea_field((string) ($data['notes'] ?? ''));
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $invoiceId,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('Payment instructions can only be changed on an active Draft.');
            }
            if ($wpdb->update($this->table('invoices'), [
                'notes' => $notes,
                'updated_at' => $this->now(),
            ], ['id' => $invoiceId, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not save the invoice payment instructions.');
            }
            $this->append_invoice_event($invoiceId, 'presentation_updated', null, ['payment_instructions_updated' => true]);
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        $this->audit('invoice.payment_instructions_updated', 'invoice', $invoiceId);
        return $this->invoice($invoiceId) ?? [];
    }

    public function discard_invoice(int $id): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $id,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null || ! empty($invoice['current_artifact_id'])) {
                throw new RuntimeException('Only a Draft that has never been Sent can be discarded.');
            }
            if ($wpdb->query($wpdb->prepare(
                "UPDATE {$this->table('time_entries')} SET invoice_id=NULL,status='approved',updated_at=%s WHERE organization_id=%d AND invoice_id=%d",
                $now,
                $orgId,
                $id
            )) === false) {
                throw new RuntimeException('Could not release the Draft time entries.');
            }
            if ($wpdb->update($this->table('invoices'), [
                'discarded_at' => $now,
                'discarded_by' => get_current_user_id(),
                'updated_at' => $now,
            ], ['id' => $id, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not retain the discarded Draft.');
            }
            $this->append_invoice_event($id, 'discarded');
            $wpdb->query('COMMIT');
            $this->audit('invoice.discarded', 'invoice', $id);
            return ['id' => $id, 'discarded' => true];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function reopen_invoice(int $id): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $id,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'sent' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('Only a Sent invoice can be reopened. Paid invoices are permanent.');
            }
            $groupCount = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table('invoice_groups')} WHERE invoice_id=%d AND organization_id=%d",
                $id,
                $orgId
            ));
            $outsideGroups = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table('invoice_groups')} WHERE invoice_id=%d AND organization_id=%d AND (service_start<%s OR service_end>%s)",
                $id,
                $orgId,
                (string) ($invoice['period_start'] ?? $invoice['invoice_date']),
                (string) ($invoice['period_end'] ?? $invoice['invoice_date'])
            ));
            if ($wpdb->update($this->table('invoices'), [
                'status' => 'draft',
                'draft_dirty' => 0,
                'updated_at' => $now,
            ], ['id' => $id, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not reopen the invoice.');
            }
            if ($groupCount === 0 || $outsideGroups > 0) {
                $this->refresh_invoice_from_time($id, $invoice, $now);
            }
            $this->append_invoice_event($id, 'reopened', (int) $invoice['current_artifact_id']);
            $wpdb->query('COMMIT');
            $this->audit('invoice.reopened', 'invoice', $id);
            return $this->invoice($id) ?? [];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function rebuild_invoice(int $id): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $id,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('Only an active Draft can be rebuilt.');
            }
            $result = $this->refresh_invoice_from_time($id, $invoice, $now);
            $this->append_invoice_event($id, 'rebuilt', null, ['before_total' => $result['before_total'], 'after_total' => $result['after_total']]);
            $wpdb->query('COMMIT');
            $this->audit('invoice.rebuilt', 'invoice', $id, ['before_total' => $result['before_total'], 'after_total' => $result['after_total']]);
            return $this->invoice($id) ?? [];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function mark_invoice_sent(int $id): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            $locked = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $id,
                $orgId
            ), ARRAY_A);
            if (! $locked || $locked['status'] !== 'draft' || $locked['discarded_at'] !== null) {
                throw new RuntimeException('Only an active Draft can be marked Sent.');
            }
            if ((int) $locked['draft_dirty'] === 1) {
                throw new RuntimeException('Rebuild this corrected Draft before marking it Sent.');
            }
            $invoice = $this->invoice($id);
            if (! $invoice || ! $invoice['items']) {
                throw new RuntimeException('The Draft has no invoice lines.');
            }
            if (empty($invoice['presentation_groups'])) {
                throw new RuntimeException('Rebuild this Draft before marking it Sent.');
            }
            if (! empty($invoice['needs_context_count'])) {
                throw new RuntimeException('Review the flagged weekly summaries before marking this invoice Sent.');
            }
            $organization = $this->billing_organization();
            $snapshotOrganization = $organization;
            if (! empty($snapshotOrganization['_logo_image']['data'])) {
                $snapshotOrganization['logo_sha256'] = hash('sha256', (string) $snapshotOrganization['_logo_image']['data']);
            }
            unset($snapshotOrganization['_logo_image']);
            $snapshot = ['organization' => $snapshotOrganization, 'invoice' => $invoice];
            $pdfBytes = $this->pdf->invoice($organization, $invoice);
            $revision = 1 + (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COALESCE(MAX(revision_number),0) FROM {$this->table('invoice_artifacts')} WHERE invoice_id=%d",
                $id
            ));
            if (! $wpdb->insert($this->table('invoice_artifacts'), [
                'organization_id' => $orgId,
                'invoice_id' => $id,
                'revision_number' => $revision,
                'sent_at' => $now,
                'pdf_sha256' => hash('sha256', $pdfBytes),
                'pdf_bytes' => $pdfBytes,
                'frozen_snapshot' => wp_json_encode($snapshot),
                'created_by' => get_current_user_id(),
                'artifact_source' => 'native',
                'created_at' => $now,
            ], ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s'])) {
                throw new RuntimeException('Could not retain the immutable Sent artifact.');
            }
            $artifactId = (int) $wpdb->insert_id;
            if ($wpdb->update($this->table('invoices'), [
                'status' => 'sent',
                'current_artifact_id' => $artifactId,
                'sent_at' => $now,
                'updated_at' => $now,
            ], ['id' => $id, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not transition the Draft to Sent.');
            }
            $this->append_invoice_event($id, 'sent', $artifactId, ['revision' => $revision]);
            $wpdb->query('COMMIT');
            $this->audit('invoice.sent', 'invoice', $id, ['artifact_id' => $artifactId, 'revision' => $revision]);
            return $this->invoice($id) ?? [];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function mark_invoice_paid(int $id): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $id,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'sent' || empty($invoice['current_artifact_id'])) {
                throw new RuntimeException('Only a Sent invoice with a retained artifact can be marked Paid.');
            }
            if ($wpdb->update($this->table('invoices'), [
                'status' => 'paid',
                'amount_paid' => (float) $invoice['total'],
                'balance_due' => 0,
                'paid_at' => $now,
                'updated_at' => $now,
            ], ['id' => $id, 'organization_id' => $orgId]) === false) {
                throw new RuntimeException('Could not mark the invoice Paid.');
            }
            $this->append_invoice_event($id, 'paid', (int) $invoice['current_artifact_id']);
            $wpdb->query('COMMIT');
            $this->audit('invoice.paid', 'invoice', $id);
            return $this->invoice($id) ?? [];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function correct_invoice_time(int $invoiceId, int $entryId, array $data, bool $delete = false): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $invoiceId,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('Hours can only be finalized on an active Draft invoice.');
            }
            $entry = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('time_entries')} WHERE id=%d AND organization_id=%d AND invoice_id=%d FOR UPDATE",
                $entryId,
                $orgId,
                $invoiceId
            ), ARRAY_A);
            if (! $entry) {
                throw new RuntimeException('That attached time entry is not available.');
            }
            if ($delete) {
                if ($wpdb->update($this->table('time_entries'), [
                    'deleted_at' => $now,
                    'deleted_by' => get_current_user_id(),
                    'invoice_id' => null,
                    'updated_at' => $now,
                ], ['id' => $entryId, 'organization_id' => $orgId, 'invoice_id' => $invoiceId]) === false) {
                    throw new RuntimeException('Could not delete the attached time entry.');
                }
            } else {
                $duration = (int) ($data['duration_minutes'] ?? $entry['duration_minutes']);
                if ($duration < 1 || $duration > 1440) {
                    throw new RuntimeException('Enter a duration between 1 minute and 24 hours.');
                }
                $date = $this->valid_date((string) ($data['entry_date'] ?? $entry['entry_date']), 'Choose a valid work date.');
                if ((! empty($invoice['period_start']) && $date < $invoice['period_start']) || (! empty($invoice['period_end']) && $date > $invoice['period_end'])) {
                    throw new RuntimeException('Choose a work date inside this invoice billing period.');
                }
                $project = $this->invoice_project((int) ($data['project_id'] ?? $entry['project_id']), (int) $invoice['customer_id']);
                $rateValue = $data['rate'] ?? $entry['hourly_rate'];
                $fixedBilling = ($project['billing_type'] ?? 'hourly') === 'fixed';
                if (! $fixedBilling && ($rateValue === null || $rateValue === '' || ! is_numeric($rateValue) || (float) $rateValue < 0)) {
                    throw new RuntimeException('Enter a valid hourly rate, including 0 for intentionally free work.');
                }
                $rate = $fixedBilling ? null : (float) $rateValue;
                if ($wpdb->update($this->table('time_entries'), [
                    'project_id' => (int) $project['id'],
                    'entry_date' => $date,
                    'start_time' => null,
                    'end_time' => null,
                    'duration_minutes' => $duration,
                    'description' => sanitize_textarea_field((string) ($data['description'] ?? $entry['description'])),
                    'hourly_rate' => $rate,
                    'billable_amount' => $fixedBilling ? null : round(($duration / 60) * $rate, 2),
                    'updated_at' => $now,
                ], ['id' => $entryId, 'organization_id' => $orgId, 'invoice_id' => $invoiceId]) === false) {
                    throw new RuntimeException('Could not correct the attached time entry.');
                }
            }
            $result = $this->refresh_invoice_from_time($invoiceId, $invoice, $now);
            $this->append_invoice_event($invoiceId, $delete ? 'time_deleted' : 'time_updated', null, [
                'time_entry_id' => $entryId,
                'before_total' => $result['before_total'],
                'after_total' => $result['after_total'],
            ]);
            $wpdb->query('COMMIT');
            $this->audit($delete ? 'invoice.time_deleted' : 'invoice.time_corrected', 'invoice', $invoiceId, ['time_entry_id' => $entryId]);
            return ['invoice' => $this->invoice($invoiceId), 'entry_id' => $entryId, 'deleted' => $delete];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function add_invoice_time(int $invoiceId, array $data): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $invoiceId,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('Missed work can only be added to an active Draft invoice.');
            }
            $project = $this->invoice_project((int) ($data['project_id'] ?? 0), (int) $invoice['customer_id']);
            $duration = (int) ($data['duration_minutes'] ?? 0);
            if ($duration < 1 || $duration > 1440) {
                throw new RuntimeException('Enter a duration between 1 minute and 24 hours.');
            }
            $date = $this->valid_date((string) ($data['entry_date'] ?? ''), 'Choose a valid work date.');
            if ((! empty($invoice['period_start']) && $date < $invoice['period_start']) || (! empty($invoice['period_end']) && $date > $invoice['period_end'])) {
                throw new RuntimeException('Choose a work date inside this invoice billing period.');
            }
            $fixedBilling = ($project['billing_type'] ?? 'hourly') === 'fixed';
            if (! $fixedBilling && (! isset($data['rate']) || $data['rate'] === '' || ! is_numeric($data['rate']) || (float) $data['rate'] < 0)) {
                throw new RuntimeException('Enter a valid hourly rate, including 0 for intentionally free work.');
            }
            $rate = $fixedBilling ? null : (float) $data['rate'];
            if (! $wpdb->insert($this->table('time_entries'), [
                'organization_id' => $orgId,
                'user_id' => get_current_user_id(),
                'project_id' => (int) $project['id'],
                'entry_date' => $date,
                'start_time' => null,
                'end_time' => null,
                'duration_minutes' => $duration,
                'description' => sanitize_textarea_field((string) ($data['description'] ?? '')),
                'hourly_rate' => $rate,
                'billable' => 1,
                'billable_amount' => $fixedBilling ? null : round(($duration / 60) * $rate, 2),
                'status' => 'invoiced',
                'source' => 'invoice',
                'invoice_id' => $invoiceId,
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new RuntimeException('Could not add the missed work to this invoice.');
            }
            $entryId = (int) $wpdb->insert_id;
            $result = $this->refresh_invoice_from_time($invoiceId, $invoice, $now);
            $this->append_invoice_event($invoiceId, 'time_added', null, [
                'time_entry_id' => $entryId,
                'before_total' => $result['before_total'],
                'after_total' => $result['after_total'],
            ]);
            $wpdb->query('COMMIT');
            $this->audit('invoice.time_added', 'invoice', $invoiceId, ['time_entry_id' => $entryId]);
            return ['invoice' => $this->invoice($invoiceId), 'entry_id' => $entryId];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function return_invoice_time(int $invoiceId, int $entryId): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $now = $this->now();
        $wpdb->query('START TRANSACTION');
        try {
            $invoice = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d FOR UPDATE",
                $invoiceId,
                $orgId
            ), ARRAY_A);
            if (! $invoice || $invoice['status'] !== 'draft' || $invoice['discarded_at'] !== null) {
                throw new RuntimeException('Hours can only be returned from an active Draft invoice.');
            }
            $entry = $wpdb->get_row($wpdb->prepare(
                "SELECT id FROM {$this->table('time_entries')} WHERE id=%d AND organization_id=%d AND invoice_id=%d AND deleted_at IS NULL FOR UPDATE",
                $entryId,
                $orgId,
                $invoiceId
            ), ARRAY_A);
            if (! $entry) {
                throw new RuntimeException('That attached time entry is not available.');
            }
            if ($wpdb->update($this->table('time_entries'), [
                'invoice_id' => null,
                'status' => 'approved',
                'updated_at' => $now,
            ], ['id' => $entryId, 'organization_id' => $orgId, 'invoice_id' => $invoiceId]) !== 1) {
                throw new RuntimeException('Could not return the work to Unbilled.');
            }
            $result = $this->refresh_invoice_from_time($invoiceId, $invoice, $now);
            $this->append_invoice_event($invoiceId, 'time_returned', null, [
                'time_entry_id' => $entryId,
                'before_total' => $result['before_total'],
                'after_total' => $result['after_total'],
            ]);
            $wpdb->query('COMMIT');
            $this->audit('invoice.time_returned', 'invoice', $invoiceId, ['time_entry_id' => $entryId]);
            return ['invoice' => $this->invoice($invoiceId), 'entry_id' => $entryId, 'returned' => true];
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    public function invoice_pdf_bytes(int $id): ?string
    {
        global $wpdb;
        $invoice = $this->invoice($id);
        if (! $invoice) {
            return null;
        }
        if (in_array($invoice['status'], ['sent', 'paid'], true) && ! empty($invoice['current_artifact_id'])) {
            $bytes = $wpdb->get_var($wpdb->prepare(
                "SELECT pdf_bytes FROM {$this->table('invoice_artifacts')} WHERE id=%d AND invoice_id=%d AND organization_id=%d",
                (int) $invoice['current_artifact_id'],
                $id,
                $this->access->organization_id()
            ));
            return is_string($bytes) ? $bytes : null;
        }
        return $this->pdf->invoice($this->billing_organization(), $invoice);
    }

    public function update_settings(array $data): array
    {
        global $wpdb;
        $timezone = sanitize_text_field((string) ($data['timezone'] ?? 'UTC'));
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new RuntimeException('Choose a valid timezone.');
        }
        $workingDays = array_values(array_unique(array_filter(
            array_map('intval', (array) ($data['working_days'] ?? [1, 2, 3, 4, 5])),
            static fn (int $day): bool => $day >= 0 && $day <= 6
        )));
        sort($workingDays);
        $cadence = sanitize_key((string) ($data['billing_cadence'] ?? 'monthly'));
        if (! in_array($cadence, ['weekly', 'every_two_weeks', 'monthly', 'off'], true)) {
            throw new RuntimeException('Choose a valid billing cadence.');
        }
        $anchor = empty($data['billing_cadence_anchor']) ? null : $this->valid_date((string) $data['billing_cadence_anchor'], 'Choose a valid billing anchor date.');
        if ($cadence !== 'off' && $anchor === null) {
            throw new RuntimeException('Choose an anchor date for the billing cadence.');
        }
        $storedSettings = json_decode((string) $wpdb->get_var($wpdb->prepare(
            "SELECT settings FROM {$this->table('organizations')} WHERE id=%d",
            $this->access->organization_id()
        )), true);
        $storedSettings = is_array($storedSettings) ? $storedSettings : [];
        $wasCombined = ! empty($storedSettings['combine_profiles']);
        $combineProfiles = ! empty($data['combine_profiles']);
        if ($combineProfiles && (! $wasCombined || empty($storedSettings['combine_user_id']))) {
            $storedSettings['combine_user_id'] = get_current_user_id();
        }
        $storedSettings['combine_profiles'] = $combineProfiles;
        $storedSettings['invoice_payment_instructions'] = sanitize_textarea_field((string) ($data['invoice_payment_instructions'] ?? ''));
        $storedSettings['invoice_custom_branding'] = ! empty($data['invoice_custom_branding']);
        $storedSettings['invoice_brand_tagline'] = substr(sanitize_text_field((string) ($data['invoice_brand_tagline'] ?? '')), 0, 90);
        $allowed = [
            'name' => sanitize_text_field((string) ($data['name'] ?? '')),
            'email' => sanitize_email((string) ($data['email'] ?? '')),
            'phone' => sanitize_text_field((string) ($data['phone'] ?? '')),
            'address' => sanitize_textarea_field((string) ($data['address'] ?? '')),
            'timezone' => $timezone,
            'default_hourly_rate' => isset($data['default_hourly_rate']) && $data['default_hourly_rate'] !== '' ? max(0, (float) $data['default_hourly_rate']) : null,
            'invoice_terms' => max(0, (int) ($data['invoice_terms'] ?? 30)),
            'tax_rate' => max(0, (float) ($data['tax_rate'] ?? 0)),
            'working_days' => wp_json_encode($workingDays),
            'billing_cadence' => $cadence,
            'billing_cadence_anchor' => $cadence === 'off' ? null : $anchor,
            'daily_reminders_enabled' => ! empty($data['daily_reminders_enabled']) ? 1 : 0,
            'billing_reminders_enabled' => ! empty($data['billing_reminders_enabled']) ? 1 : 0,
            'settings' => wp_json_encode($storedSettings),
            'updated_at' => $this->now(),
        ];
        if ($wpdb->update($this->table('organizations'), $allowed, ['id' => $this->access->organization_id()]) === false) {
            throw new RuntimeException('Could not save the organization settings.');
        }
        $this->audit('settings.updated', 'organization', $this->access->organization_id());
        return $this->organization() ?? [];
    }

    public function provider_secret(): array
    {
        return System_Settings::provider_config();
    }

    public function log_ai(string $transcript, array $parsed, float $confidence, array $unresolved, string $provider, string $model): void
    {
        global $wpdb;
        $wpdb->insert($this->table('ai_logs'), [
            'organization_id' => $this->access->organization_id(),
            'user_id' => get_current_user_id(),
            'transcript' => sanitize_textarea_field($transcript),
            'parsed_data' => wp_json_encode($parsed),
            'confidence' => $confidence,
            'unresolved_fields' => wp_json_encode($unresolved),
            'provider' => sanitize_text_field($provider),
            'model' => sanitize_text_field($model),
            'created_at' => $this->now(),
        ]);
    }

    public function audit(string $action, string $type, ?int $objectId = null, array $context = []): void
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        if (! $orgId) {
            return;
        }
        $wpdb->insert($this->table('audit_log'), [
            'organization_id' => $orgId,
            'user_id' => get_current_user_id(),
            'action' => sanitize_key($action),
            'object_type' => sanitize_key($type),
            'object_id' => $objectId,
            'context' => wp_json_encode($context),
            'created_at' => $this->now(),
        ]);
    }

    private function invoice_period_type(string $start, string $end): string
    {
        if ($start === $end) {
            return 'single_day';
        }
        $first = new \DateTimeImmutable($start);
        $last = new \DateTimeImmutable($end);
        if ($first->modify('+6 days')->format('Y-m-d') === $end) {
            return 'weekly';
        }
        if ($first->format('j') === '1' && $first->format('Y-m') === $last->format('Y-m') && $first->modify('last day of this month')->format('Y-m-d') === $end) {
            return 'monthly';
        }
        return 'custom';
    }

    /** @return array{time_entries:int,invoice_items:int,work_suggestions:int} */
    private function project_deletion_blockers(int $projectId): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        return [
            'time_entries' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table('time_entries')} WHERE organization_id=%d AND project_id=%d",
                $orgId,
                $projectId
            )),
            'invoice_items' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table('invoice_items')} WHERE organization_id=%d AND project_id=%d",
                $orgId,
                $projectId
            )),
            'work_suggestions' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table('work_suggestions')} WHERE organization_id=%d AND project_id=%d",
                $orgId,
                $projectId
            )),
        ];
    }

    private function ensure_unassigned_project(int $organizationId): int
    {
        global $wpdb;
        $existing = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->table('projects')} WHERE organization_id=%d AND code='__unassigned__' ORDER BY id LIMIT 1",
            $organizationId
        ));
        if ($existing) {
            return $existing;
        }
        $now = $this->now();
        if (! $wpdb->insert($this->table('projects'), [
            'organization_id' => $organizationId,
            'customer_id' => null,
            'name' => 'Unassigned',
            'normalized_name' => 'unassigned',
            'code' => '__unassigned__',
            'description' => 'Work retained from a deleted project.',
            'status' => 'active',
            'billing_type' => 'hourly',
            'default_hourly_rate' => null,
            'fixed_price' => null,
            'invoice_terms_override' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ])) {
            throw new RuntimeException('Could not create the Unassigned project.');
        }
        return (int) $wpdb->insert_id;
    }

    private function invoice_project(int $projectId, int $customerId): array
    {
        $project = $this->project($projectId);
        if (! $project || $project['status'] === 'archived') {
            throw new RuntimeException('Choose an available project.');
        }
        if ((int) ($project['customer_id'] ?? 0) !== $customerId) {
            throw new RuntimeException('Choose a project billed to this invoice customer.');
        }
        return $project;
    }

    /** @return array{before_total:float,after_total:float,entry_count:int} */
    private function refresh_invoice_from_time(int $invoiceId, array $invoice, string $now): array
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $entries = $wpdb->get_results($wpdb->prepare(
            "SELECT t.*,p.name project_name,p.billing_type,p.fixed_price FROM {$this->table('time_entries')} t
             JOIN {$this->table('projects')} p ON p.id=t.project_id AND p.organization_id=t.organization_id
             WHERE t.organization_id=%d AND t.invoice_id=%d AND t.deleted_at IS NULL
             ORDER BY t.entry_date,t.id FOR UPDATE",
            $orgId,
            $invoiceId
        ), ARRAY_A) ?: [];
        if (! $entries) {
            throw new RuntimeException('An invoice needs at least one work entry. Add replacement work before removing the final line.');
        }
        foreach ($entries as $entry) {
            if (($entry['billing_type'] ?? 'hourly') === 'hourly' && $entry['hourly_rate'] === null) {
                throw new RuntimeException('Set rates for every attached entry before finalizing the invoice.');
            }
        }
        if ($wpdb->delete($this->table('invoice_items'), ['invoice_id' => $invoiceId, 'organization_id' => $orgId]) === false) {
            throw new RuntimeException('Could not refresh the Draft lines.');
        }
        $allocatedFixedProjects = [];
        $subtotal = 0.0;
        foreach ($entries as $entry) {
            $billingType = ($entry['billing_type'] ?? 'hourly') === 'fixed' ? 'fixed' : 'hourly';
            $isFirstFixedLine = $billingType === 'fixed' && empty($allocatedFixedProjects[(int) $entry['project_id']]);
            if ($billingType === 'fixed') {
                $allocatedFixedProjects[(int) $entry['project_id']] = true;
            }
            $lineRate = $billingType === 'fixed' ? (float) ($entry['fixed_price'] ?? 0) : (float) $entry['hourly_rate'];
            $lineQuantity = $billingType === 'fixed' ? ($isFirstFixedLine ? 1 : 0) : round((int) $entry['duration_minutes'] / 60, 2);
            $lineAmount = $billingType === 'fixed' ? ($isFirstFixedLine ? $lineRate : 0) : (float) $entry['billable_amount'];
            $subtotal += $lineAmount;
            if (! $wpdb->insert($this->table('invoice_items'), [
                'organization_id' => $orgId,
                'invoice_id' => $invoiceId,
                'time_entry_id' => (int) $entry['id'],
                'service_start' => $entry['entry_date'],
                'service_end' => $entry['entry_date'],
                'duration_minutes' => (int) $entry['duration_minutes'],
                'project_id' => (int) $entry['project_id'],
                'project_name' => $entry['project_name'],
                'description' => $entry['description'] ?: $entry['project_name'],
                'billing_type' => $billingType,
                'quantity' => $lineQuantity,
                'rate' => $lineRate,
                'amount' => $lineAmount,
                'created_at' => $now,
            ])) {
                throw new RuntimeException('Could not retain every refreshed Draft line.');
            }
        }
        $this->replace_invoice_groups($invoiceId);
        $subtotal = round($subtotal, 2);
        $org = $this->organization() ?? [];
        $tax = round($subtotal * ((float) ($org['tax_rate'] ?? 0) / 100), 2);
        $total = $subtotal + $tax;
        $balance = max(0, $total - (float) ($invoice['amount_paid'] ?? 0));
        if ($wpdb->update($this->table('invoices'), [
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => $total,
            'balance_due' => $balance,
            'draft_dirty' => 0,
            'updated_at' => $now,
        ], ['id' => $invoiceId, 'organization_id' => $orgId]) === false) {
            throw new RuntimeException('Could not refresh the Draft totals.');
        }
        return [
            'before_total' => (float) ($invoice['total'] ?? 0),
            'after_total' => $total,
            'entry_count' => count($entries),
        ];
    }

    private function replace_invoice_groups(int $invoiceId): void
    {
        global $wpdb;
        $orgId = $this->access->organization_id();
        $existing = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table('invoice_groups')} WHERE invoice_id=%d AND organization_id=%d ORDER BY id",
            $invoiceId,
            $orgId
        ), ARRAY_A) ?: [];
        $manualByKey = [];
        $manualBySources = [];
        foreach ($existing as $saved) {
            if (($saved['summary_source'] ?? '') !== 'manual') {
                continue;
            }
            $manualByKey[(string) $saved['group_key']] = $saved;
            $sourceIds = json_decode((string) ($saved['source_entry_ids'] ?? ''), true);
            if (is_array($sourceIds)) {
                $manualBySources[$this->invoice_group_source_key($sourceIds, $saved)] = $saved;
            }
        }
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table('invoice_items')} WHERE invoice_id=%d AND organization_id=%d ORDER BY service_start,id",
            $invoiceId,
            $orgId
        ), ARRAY_A) ?: [];
        $invoice = $wpdb->get_row($wpdb->prepare(
            "SELECT period_start,period_end FROM {$this->table('invoices')} WHERE id=%d AND organization_id=%d",
            $invoiceId,
            $orgId
        ), ARRAY_A) ?: [];
        $groups = Invoice_Presenter::groups($items, $invoice['period_start'] ?? null, $invoice['period_end'] ?? null);
        if (! $groups) {
            throw new RuntimeException('Could not build the invoice service-period summaries.');
        }
        if ($wpdb->delete($this->table('invoice_groups'), ['invoice_id' => $invoiceId, 'organization_id' => $orgId]) === false) {
            throw new RuntimeException('Could not replace the invoice service-period summaries.');
        }
        $now = $this->now();
        foreach ($groups as $group) {
            $saved = $manualByKey[$group['group_key']] ?? $manualBySources[$this->invoice_group_source_key($group['source_entry_ids'], $group)] ?? null;
            if ($saved) {
                $group['summary'] = (string) $saved['summary'];
                $group['summary_source'] = 'manual';
                $group['needs_context'] = ! empty($saved['needs_context']);
            }
            if (! $wpdb->insert($this->table('invoice_groups'), [
                'organization_id' => $orgId,
                'invoice_id' => $invoiceId,
                'group_key' => $group['group_key'],
                'service_start' => $group['service_start'],
                'service_end' => $group['service_end'],
                'project_id' => $group['project_id'],
                'project_name' => $group['project_name'],
                'billing_type' => $group['billing_type'],
                'rate' => $group['rate'],
                'duration_minutes' => $group['duration_minutes'],
                'quantity' => $group['quantity'],
                'amount' => $group['amount'],
                'summary' => $group['summary'],
                'summary_source' => $group['summary_source'],
                'needs_context' => $group['needs_context'] ? 1 : 0,
                'entry_count' => $group['entry_count'],
                'source_entry_ids' => wp_json_encode($group['source_entry_ids']),
                'created_at' => $now,
                'updated_at' => $now,
            ])) {
                throw new RuntimeException('Could not retain every invoice service-period summary.');
            }
        }
    }

    /** @param array<int,mixed> $sourceIds */
    private function invoice_group_source_key(array $sourceIds, array $group): string
    {
        $sourceIds = array_values(array_filter(array_unique(array_map('intval', $sourceIds))));
        sort($sourceIds, SORT_NUMERIC);
        return implode('|', [
            implode(',', $sourceIds),
            (int) ($group['project_id'] ?? 0),
            (string) ($group['billing_type'] ?? 'hourly'),
            number_format((float) ($group['rate'] ?? 0), 2, '.', ''),
        ]);
    }

    private function append_invoice_event(int $invoiceId, string $type, ?int $artifactId = null, array $context = []): void
    {
        global $wpdb;
        if (! in_array($type, ['created', 'rebuilt', 'discarded', 'sent', 'paid', 'reopened', 'presentation_updated', 'period_updated', 'time_added', 'time_updated', 'time_returned', 'time_deleted'], true)) {
            throw new RuntimeException('Invalid invoice event.');
        }
        if (! $wpdb->insert($this->table('invoice_events'), [
            'organization_id' => $this->access->organization_id(),
            'invoice_id' => $invoiceId,
            'actor_user_id' => get_current_user_id() ?: null,
            'artifact_id' => $artifactId,
            'event_type' => $type,
            'context' => wp_json_encode($context),
            'created_at' => $this->now(),
        ])) {
            throw new RuntimeException('Could not record the invoice event.');
        }
    }

    private function valid_date(string $value, string $message): string
    {
        $clean = sanitize_text_field($value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $clean);
        if (! $date || $date->format('Y-m-d') !== $clean) {
            throw new RuntimeException($message);
        }
        return $clean;
    }

    private function normalize_identifier(string $value): string
    {
        $value = remove_accents(wp_strip_all_tags($value));
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? '';
        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    private function week_gaps(array $organization, int $userId): array
    {
        global $wpdb;
        $timezone = new \DateTimeZone(in_array($organization['timezone'] ?? '', timezone_identifiers_list(), true) ? $organization['timezone'] : 'UTC');
        $today = new \DateTimeImmutable('today', $timezone);
        $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
        $working = array_map('intval', (array) ($organization['working_days'] ?? [1, 2, 3, 4, 5]));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT entry_date,SUM(duration_minutes) minutes FROM {$this->table('time_entries')}
             WHERE organization_id=%d AND user_id=%d AND deleted_at IS NULL
             AND entry_date BETWEEN %s AND %s GROUP BY entry_date",
            $this->access->organization_id(),
            $userId,
            $monday->format('Y-m-d'),
            $monday->modify('+6 days')->format('Y-m-d')
        ), ARRAY_A) ?: [];
        $minutes = [];
        foreach ($rows as $row) {
            $minutes[$row['entry_date']] = (int) $row['minutes'];
        }
        $result = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $date = $monday->modify("+{$offset} days");
            $weekday = (int) $date->format('w');
            if (! in_array($weekday, $working, true)) {
                continue;
            }
            $value = $date->format('Y-m-d');
            $result[] = [
                'date' => $value,
                'label' => $date->format('D'),
                'minutes' => $minutes[$value] ?? 0,
                'missing' => $date <= $today && empty($minutes[$value]),
                'future' => $date > $today,
            ];
        }
        return $result;
    }

    private function format_organization(array $row): array
    {
        $row = $this->cast_money($row);
        $decoded = json_decode((string) ($row['working_days'] ?? ''), true);
        $row['working_days'] = is_array($decoded) ? array_values(array_map('intval', $decoded)) : [1, 2, 3, 4, 5];
        $row['daily_reminders_enabled'] = ! empty($row['daily_reminders_enabled']);
        $row['billing_reminders_enabled'] = ! empty($row['billing_reminders_enabled']);
        $settings = json_decode((string) ($row['settings'] ?? ''), true);
        $row['combine_profiles'] = ! empty($settings['combine_profiles']);
        $row['combine_user_id'] = empty($settings['combine_user_id']) ? null : (int) $settings['combine_user_id'];
        $row['invoice_payment_instructions'] = sanitize_textarea_field((string) ($settings['invoice_payment_instructions'] ?? ''));
        $row['invoice_custom_branding'] = ! empty($settings['invoice_custom_branding']);
        $row['invoice_brand_tagline'] = sanitize_text_field((string) ($settings['invoice_brand_tagline'] ?? ''));
        $row['logo_id'] = empty($row['logo_id']) ? null : (int) $row['logo_id'];
        $logoUrl = $row['logo_id'] ? wp_get_attachment_image_url($row['logo_id'], 'medium') : false;
        $row['logo_url'] = is_string($logoUrl) ? $logoUrl : '';
        unset($row['settings']);
        unset($row['invoice_prefix'], $row['next_invoice_number']);
        return $row;
    }

    private function store_image(array $file, string $title): int
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            throw new RuntimeException('Choose a JPEG, PNG, or WebP image.');
        }
        if ((int) ($file['size'] ?? 0) > 8 * MB_IN_BYTES) {
            throw new RuntimeException('Keep profile and logo images under 8 MB.');
        }
        $details = @getimagesize((string) $file['tmp_name']);
        if (! is_array($details) || ! in_array((string) ($details['mime'] ?? ''), ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('Choose a valid JPEG, PNG, or WebP image.');
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $uploaded = wp_handle_upload($file, [
            'test_form' => false,
            'mimes' => ['jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'],
        ]);
        if (! empty($uploaded['error']) || empty($uploaded['file'])) {
            throw new RuntimeException((string) ($uploaded['error'] ?? 'The image could not be uploaded.'));
        }
        $attachmentId = wp_insert_attachment([
            'post_mime_type' => (string) ($uploaded['type'] ?? $details['mime']),
            'post_title' => sanitize_text_field($title),
            'post_content' => '',
            'post_status' => 'inherit',
            'post_author' => get_current_user_id(),
        ], (string) $uploaded['file']);
        if (is_wp_error($attachmentId) || ! $attachmentId) {
            wp_delete_file((string) $uploaded['file']);
            throw new RuntimeException(is_wp_error($attachmentId) ? $attachmentId->get_error_message() : 'The image could not be retained.');
        }
        wp_update_attachment_metadata((int) $attachmentId, wp_generate_attachment_metadata((int) $attachmentId, (string) $uploaded['file']));
        return (int) $attachmentId;
    }

    private function pdf_logo_image(int $attachmentId): ?array
    {
        if (! $attachmentId || ! wp_attachment_is_image($attachmentId)) {
            return null;
        }
        $path = get_attached_file($attachmentId);
        if (! is_string($path) || ! is_readable($path)) {
            return null;
        }
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $editor = wp_get_image_editor($path);
        if (is_wp_error($editor)) {
            return null;
        }
        $editor->resize(600, 600, false);
        $temporary = wp_tempnam('gigtally-pdf-logo.jpg');
        if (! is_string($temporary) || $temporary === '') {
            return null;
        }
        $saved = $editor->save($temporary, 'image/jpeg');
        if (is_wp_error($saved) || empty($saved['path'])) {
            wp_delete_file($temporary);
            return null;
        }
        $bytes = file_get_contents((string) $saved['path']);
        $image = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        wp_delete_file((string) $saved['path']);
        if (! is_string($bytes) || ! is_array($image) || ($image['mime'] ?? '') !== 'image/jpeg') {
            return null;
        }
        return [
            'data' => $bytes,
            'width' => (int) $image[0],
            'height' => (int) $image[1],
            'components' => (int) ($image['channels'] ?? 3),
        ];
    }

    private function format_invoice(array $row): array
    {
        $row = $this->cast_money($row);
        $row['payment_terms_days'] = max(0, (int) ($row['payment_terms_days'] ?? 0));
        $row['payment_terms_label'] = $row['payment_terms_days'] === 0 ? 'Due on receipt' : 'Net ' . $row['payment_terms_days'];
        foreach (['draft_dirty', 'include_details'] as $key) {
            $row[$key] = ! empty($row[$key]);
        }
        foreach (['current_artifact_id', 'discarded_by'] as $key) {
            $row[$key] = empty($row[$key]) ? null : (int) $row[$key];
        }
        if ($row['status'] === 'sent' && (float) $row['balance_due'] > 0 && ! empty($row['due_date'])) {
            $organization = $this->organization() ?? [];
            $timezone = new \DateTimeZone(in_array($organization['timezone'] ?? '', timezone_identifiers_list(), true) ? $organization['timezone'] : 'UTC');
            $row['overdue'] = $row['due_date'] < (new \DateTimeImmutable('now', $timezone))->format('Y-m-d');
        } else {
            $row['overdue'] = false;
        }
        return $row;
    }

    private function format_invoice_item(array $row): array
    {
        $row = $this->cast_money($row);
        foreach (['id', 'organization_id', 'invoice_id', 'time_entry_id', 'project_id'] as $key) {
            $row[$key] = empty($row[$key]) ? null : (int) $row[$key];
        }
        $row['duration_minutes'] = (int) ($row['duration_minutes'] ?? 0);
        return $row;
    }

    private function format_invoice_group(array $row): array
    {
        $row = $this->cast_money($row);
        foreach (['id', 'organization_id', 'invoice_id', 'project_id', 'duration_minutes', 'entry_count'] as $key) {
            $row[$key] = empty($row[$key]) ? null : (int) $row[$key];
        }
        $row['duration_minutes'] = (int) ($row['duration_minutes'] ?? 0);
        $row['entry_count'] = (int) ($row['entry_count'] ?? 0);
        $row['needs_context'] = ! empty($row['needs_context']);
        $sourceIds = json_decode((string) ($row['source_entry_ids'] ?? ''), true);
        $row['source_entry_ids'] = is_array($sourceIds) ? array_values(array_map('intval', $sourceIds)) : [];
        return $row;
    }

    private function format_artifact(array $row): array
    {
        foreach (['id', 'invoice_id', 'revision_number', 'created_by'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        return $row;
    }

    public function format_entry(array $row): array
    {
        $row = $this->cast_money($row);
        $row['id'] = (int) $row['id'];
        $row['organization_id'] = (int) $row['organization_id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['project_id'] = (int) $row['project_id'];
        $row['duration_minutes'] = (int) $row['duration_minutes'];
        $row['billable'] = (bool) $row['billable'];
        $row['invoice_id'] = empty($row['invoice_id']) ? null : (int) $row['invoice_id'];
        $row['suggestion_id'] = empty($row['suggestion_id']) ? null : (int) $row['suggestion_id'];
        $row['confirmed_by'] = empty($row['confirmed_by']) ? null : (int) $row['confirmed_by'];
        return $row;
    }

    public function format_work_suggestion(array $row): array
    {
        foreach (['id', 'organization_id', 'user_id', 'project_id', 'suggested_duration_minutes', 'reviewed_by', 'accepted_entry_id'] as $key) {
            $row[$key] = empty($row[$key]) ? null : (int) $row[$key];
        }
        $row['id'] = (int) ($row['id'] ?? 0);
        $row['organization_id'] = (int) ($row['organization_id'] ?? 0);
        $row['user_id'] = (int) ($row['user_id'] ?? 0);
        $row['confidence'] = $row['confidence'] === null ? null : (float) $row['confidence'];
        $context = json_decode((string) ($row['source_context'] ?? ''), true);
        $row['source_context'] = is_array($context) ? $context : null;
        return $row;
    }

    public function format_customer(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['organization_id'] = (int) $row['organization_id'];
        $row['archived'] = (bool) $row['archived'];
        $row['billing_cadence_override'] = $row['billing_cadence_override'] ?: 'inherit';
        if (isset($row['project_count'])) {
            $row['project_count'] = (int) $row['project_count'];
        }
        return $row;
    }

    public function cast_money(array $row): array
    {
        foreach (['default_hourly_rate', 'fixed_price', 'hourly_rate', 'billable_amount', 'billable_value', 'uninvoiced_value', 'subtotal', 'tax', 'total', 'amount_paid', 'balance_due', 'rate', 'amount', 'quantity', 'tax_rate'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (float) $row[$key];
            }
        }
        foreach (['id', 'customer_id', 'project_id', 'total_minutes', 'billable_minutes'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = (int) $row[$key];
            }
        }
        return $row;
    }
}
