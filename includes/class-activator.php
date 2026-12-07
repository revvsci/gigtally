<?php

declare(strict_types=1);

namespace GigTally;

use RuntimeException;

final class Activator
{
    public const DB_VERSION = '1.5.0';

    /** @var list<string> */
    private const STEPS = [
        '100_preflight_snapshot',
        '110_expand_schema',
        '120_backfill_project_statuses',
        '130_backfill_project_resolution',
        '140_classify_rates',
        '150_seed_invoice_sequences',
        '160_backfill_invoice_lifecycle',
        '170_backfill_reminder_defaults',
        '180_validate_relationships',
        '190_enable_v1_invariants',
        '200_postflight_snapshot',
        '210_expand_invoice_presentation',
        '220_backfill_invoice_presentation',
        '230_validate_invoice_presentation',
        '240_expand_invoice_periods',
        '250_backfill_invoice_periods',
        '260_validate_invoice_periods',
        '270_expand_work_suggestions',
        '280_backfill_entry_provenance',
        '290_validate_work_suggestions',
        '300_add_suggestion_source_uniqueness',
        '310_validate_calendar_suggestions',
        '320_expand_project_billing',
        '330_backfill_project_billing',
        '340_validate_project_billing',
    ];

    private const STEP_VERSIONS = [
        '100_preflight_snapshot' => '1.0.0',
        '110_expand_schema' => '1.0.0',
        '120_backfill_project_statuses' => '1.0.0',
        '130_backfill_project_resolution' => '1.0.0',
        '140_classify_rates' => '1.0.0',
        '150_seed_invoice_sequences' => '1.0.0',
        '160_backfill_invoice_lifecycle' => '1.0.0',
        '170_backfill_reminder_defaults' => '1.0.0',
        '180_validate_relationships' => '1.0.0',
        '190_enable_v1_invariants' => '1.0.0',
        '200_postflight_snapshot' => '1.0.0',
        '210_expand_invoice_presentation' => '1.1.0',
        '220_backfill_invoice_presentation' => '1.1.0',
        '230_validate_invoice_presentation' => '1.1.0',
        '240_expand_invoice_periods' => '1.2.0',
        '250_backfill_invoice_periods' => '1.2.0',
        '260_validate_invoice_periods' => '1.2.0',
        '270_expand_work_suggestions' => '1.3.0',
        '280_backfill_entry_provenance' => '1.3.0',
        '290_validate_work_suggestions' => '1.3.0',
        '300_add_suggestion_source_uniqueness' => '1.4.0',
        '310_validate_calendar_suggestions' => '1.4.0',
        '320_expand_project_billing' => '1.5.0',
        '330_backfill_project_billing' => '1.5.0',
        '340_validate_project_billing' => '1.5.0',
    ];

    public static function activate(): void
    {
        self::migrate();
        flush_rewrite_rules();
    }

    public static function migrate(): void
    {
        self::ensure_ledger();

        foreach (self::STEPS as $step) {
            self::run_step($step);
        }

        update_option('gigtally_db_version', self::DB_VERSION, true);
        delete_option('gigtally_migration_error');
    }

    private static function run_step(string $step): void
    {
        global $wpdb;
        $ledger = $wpdb->prefix . 'gigtally_migrations';
        $checksum = hash('sha256', (self::STEP_VERSIONS[$step] ?? self::DB_VERSION) . ':' . $step);
        $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$ledger} WHERE migration=%s", $step), ARRAY_A);

        if ($existing && $existing['state'] === 'complete') {
            if (! hash_equals((string) $existing['checksum'], $checksum)) {
                throw new RuntimeException("Completed GigTally migration {$step} has changed. Restore the approved migration code before continuing.");
            }
            return;
        }

        $now = current_time('mysql', true);
        $row = [
            'migration' => $step,
            'checksum' => $checksum,
            'started_at' => $existing['started_at'] ?? $now,
            'completed_at' => null,
            'state' => 'running',
            'details' => null,
        ];
        $existing
            ? $wpdb->update($ledger, $row, ['migration' => $step])
            : $wpdb->insert($ledger, $row);

        try {
            $details = match ($step) {
                '100_preflight_snapshot' => self::snapshot(),
                '110_expand_schema' => self::expand_schema(),
                '120_backfill_project_statuses' => self::backfill_project_statuses(),
                '130_backfill_project_resolution' => self::backfill_project_resolution(),
                '140_classify_rates' => self::classify_rates(),
                '150_seed_invoice_sequences' => self::seed_invoice_sequences(),
                '160_backfill_invoice_lifecycle' => self::backfill_invoice_lifecycle(),
                '170_backfill_reminder_defaults' => self::backfill_reminder_defaults(),
                '180_validate_relationships' => self::validate_relationships(),
                '190_enable_v1_invariants' => ['enabled' => true],
                '200_postflight_snapshot' => self::snapshot(),
                '210_expand_invoice_presentation' => self::expand_invoice_presentation(),
                '220_backfill_invoice_presentation' => self::backfill_invoice_presentation(),
                '230_validate_invoice_presentation' => self::validate_invoice_presentation(),
                '240_expand_invoice_periods' => self::expand_invoice_periods(),
                '250_backfill_invoice_periods' => self::backfill_invoice_periods(),
                '260_validate_invoice_periods' => self::validate_invoice_periods(),
                '270_expand_work_suggestions' => self::expand_work_suggestions(),
                '280_backfill_entry_provenance' => self::backfill_entry_provenance(),
                '290_validate_work_suggestions' => self::validate_work_suggestions(),
                '300_add_suggestion_source_uniqueness' => self::add_suggestion_source_uniqueness(),
                '310_validate_calendar_suggestions' => self::validate_calendar_suggestions(),
                '320_expand_project_billing' => self::expand_project_billing(),
                '330_backfill_project_billing' => self::backfill_project_billing(),
                '340_validate_project_billing' => self::validate_project_billing(),
                default => throw new RuntimeException("Unknown GigTally migration {$step}."),
            };
            $wpdb->update($ledger, [
                'state' => 'complete',
                'completed_at' => current_time('mysql', true),
                'details' => wp_json_encode($details),
            ], ['migration' => $step]);
        } catch (\Throwable $e) {
            $message = substr($e->getMessage(), 0, 1000);
            $wpdb->update($ledger, [
                'state' => 'failed',
                'details' => wp_json_encode(['error' => $message]),
            ], ['migration' => $step]);
            update_option('gigtally_migration_error', ['step' => $step, 'message' => $message, 'time' => $now], false);
            throw $e;
        }
    }

    private static function ensure_ledger(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $table = $wpdb->prefix . 'gigtally_migrations';
        dbDelta("CREATE TABLE {$table} (
            migration varchar(100) NOT NULL,
            checksum char(64) NOT NULL,
            started_at datetime NOT NULL,
            completed_at datetime NULL,
            state varchar(20) NOT NULL,
            details longtext NULL,
            PRIMARY KEY  (migration)
        ) {$charset}");
    }

    private static function expand_schema(): array
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix . 'gigtally_';
        $sql = [];

        $sql[] = "CREATE TABLE {$p}organizations (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            name varchar(190) NOT NULL,
            address text NULL,
            phone varchar(50) NULL,
            email varchar(190) NULL,
            logo_id bigint unsigned NULL,
            timezone varchar(64) NOT NULL DEFAULT 'UTC',
            currency char(3) NOT NULL DEFAULT 'USD',
            default_hourly_rate decimal(12,2) NULL DEFAULT NULL,
            invoice_prefix varchar(20) NOT NULL DEFAULT 'INV-',
            next_invoice_number int unsigned NOT NULL DEFAULT 1001,
            invoice_terms int unsigned NOT NULL DEFAULT 30,
            tax_rate decimal(7,4) NOT NULL DEFAULT 0,
            working_days varchar(32) NULL,
            billing_cadence varchar(32) NOT NULL DEFAULT 'monthly',
            billing_cadence_anchor date NULL,
            daily_reminders_enabled tinyint(1) NOT NULL DEFAULT 1,
            billing_reminders_enabled tinyint(1) NOT NULL DEFAULT 1,
            settings longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}organization_users (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            role varchar(32) NOT NULL DEFAULT 'worker',
            hourly_rate decimal(12,2) NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY org_user (organization_id,user_id),
            KEY user_id (user_id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}customers (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            name varchar(190) NOT NULL,
            company varchar(190) NULL,
            email varchar(190) NULL,
            phone varchar(50) NULL,
            billing_address text NULL,
            notes text NULL,
            billing_cadence_override varchar(32) NULL,
            billing_cadence_anchor date NULL,
            archived tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY org_name (organization_id,name)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}projects (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            customer_id bigint unsigned NULL,
            name varchar(190) NOT NULL,
            normalized_name varchar(190) NOT NULL DEFAULT '',
            code varchar(50) NULL,
            address text NULL,
            description text NULL,
            status varchar(32) NOT NULL DEFAULT 'active',
            default_hourly_rate decimal(12,2) NULL,
            start_date date NULL,
            completion_date date NULL,
            rate_prompt_shown_at datetime NULL,
            rate_prompt_dismissed_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY org_status (organization_id,status),
            KEY org_normalized (organization_id,normalized_name),
            KEY customer_id (customer_id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}project_aliases (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            project_id bigint unsigned NOT NULL,
            alias varchar(190) NOT NULL,
            normalized_alias varchar(190) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY project_alias (project_id,normalized_alias),
            KEY org_alias (organization_id,normalized_alias),
            KEY project_id (project_id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}time_entries (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            project_id bigint unsigned NOT NULL,
            entry_date date NOT NULL,
            start_time time NULL,
            end_time time NULL,
            duration_minutes int unsigned NOT NULL,
            description text NULL,
            hourly_rate decimal(12,2) NULL DEFAULT NULL,
            billable tinyint(1) NOT NULL DEFAULT 1,
            billable_amount decimal(12,2) NULL DEFAULT NULL,
            status varchar(32) NOT NULL DEFAULT 'confirmed',
            source varchar(32) NOT NULL DEFAULT 'manual',
            invoice_id bigint unsigned NULL,
            deleted_at datetime NULL,
            deleted_by bigint unsigned NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY org_date (organization_id,entry_date),
            KEY project_id (project_id),
            KEY invoice_id (invoice_id),
            KEY user_date (user_id,entry_date),
            KEY org_deleted (organization_id,deleted_at)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}invoices (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            customer_id bigint unsigned NOT NULL,
            project_id bigint unsigned NULL,
            invoice_number varchar(64) NOT NULL,
            invoice_date date NOT NULL,
            due_date date NOT NULL,
            period_start date NULL,
            period_end date NULL,
            period_type varchar(20) NOT NULL DEFAULT 'custom',
            subtotal decimal(12,2) NOT NULL DEFAULT 0,
            tax decimal(12,2) NOT NULL DEFAULT 0,
            total decimal(12,2) NOT NULL DEFAULT 0,
            amount_paid decimal(12,2) NOT NULL DEFAULT 0,
            balance_due decimal(12,2) NOT NULL DEFAULT 0,
            status varchar(32) NOT NULL DEFAULT 'draft',
            notes text NULL,
            pdf_location text NULL,
            discarded_at datetime NULL,
            discarded_by bigint unsigned NULL,
            draft_dirty tinyint(1) NOT NULL DEFAULT 0,
            current_artifact_id bigint unsigned NULL,
            sent_at datetime NULL,
            paid_at datetime NULL,
            legacy_status varchar(32) NULL,
            include_details tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY org_number (organization_id,invoice_number),
            KEY customer_id (customer_id),
            KEY customer_period (customer_id,period_end),
            KEY project_period (project_id,period_end),
            KEY current_artifact_id (current_artifact_id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}invoice_items (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            invoice_id bigint unsigned NOT NULL,
            time_entry_id bigint unsigned NULL,
            service_start date NULL,
            service_end date NULL,
            duration_minutes int unsigned NULL,
            project_id bigint unsigned NULL,
            project_name varchar(190) NULL,
            description text NOT NULL,
            quantity decimal(10,2) NOT NULL,
            rate decimal(12,2) NOT NULL,
            amount decimal(12,2) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY invoice_id (invoice_id),
            KEY time_entry_id (time_entry_id),
            KEY service_start (service_start),
            KEY project_id (project_id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}invoice_groups (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            invoice_id bigint unsigned NOT NULL,
            group_key char(64) NOT NULL,
            service_start date NOT NULL,
            service_end date NOT NULL,
            project_id bigint unsigned NULL,
            project_name varchar(190) NULL,
            rate decimal(12,2) NOT NULL,
            duration_minutes int unsigned NOT NULL,
            amount decimal(12,2) NOT NULL,
            summary text NOT NULL,
            summary_source varchar(32) NOT NULL DEFAULT 'automatic',
            needs_context tinyint(1) NOT NULL DEFAULT 0,
            entry_count int unsigned NOT NULL DEFAULT 0,
            source_entry_ids longtext NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY invoice_group (invoice_id,group_key),
            KEY org_invoice (organization_id,invoice_id),
            KEY service_start (service_start)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}invoice_artifacts (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            invoice_id bigint unsigned NOT NULL,
            revision_number int unsigned NOT NULL,
            sent_at datetime NOT NULL,
            pdf_sha256 char(64) NOT NULL,
            pdf_bytes longblob NOT NULL,
            frozen_snapshot longtext NOT NULL,
            created_by bigint unsigned NOT NULL,
            artifact_source varchar(32) NOT NULL DEFAULT 'native',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY invoice_revision (invoice_id,revision_number),
            KEY org_invoice (organization_id,invoice_id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}invoice_events (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            invoice_id bigint unsigned NOT NULL,
            actor_user_id bigint unsigned NULL,
            artifact_id bigint unsigned NULL,
            event_type varchar(32) NOT NULL,
            context longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY org_invoice_created (organization_id,invoice_id,created_at),
            KEY invoice_id (invoice_id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}invoice_sequences (
            organization_id bigint unsigned NOT NULL,
            sequence_year smallint unsigned NOT NULL,
            next_sequence int unsigned NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (organization_id,sequence_year)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}reminder_queue (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            reminder_type varchar(32) NOT NULL,
            target_date date NOT NULL,
            idempotency_key char(64) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempt_count int unsigned NOT NULL DEFAULT 0,
            next_attempt_at datetime NULL,
            sent_at datetime NULL,
            provider_message_id varchar(190) NULL,
            last_error text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY due_jobs (status,next_attempt_at),
            KEY org_target (organization_id,target_date)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}reminder_tokens (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            preference_type varchar(32) NOT NULL,
            token_digest char(64) NOT NULL,
            issued_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            consumed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_digest (token_digest),
            KEY org_user (organization_id,user_id)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}ai_logs (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            transcript text NOT NULL,
            parsed_data longtext NULL,
            confidence decimal(5,4) NULL,
            unresolved_fields longtext NULL,
            user_corrections longtext NULL,
            provider varchar(64) NULL,
            model varchar(100) NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY org_created (organization_id,created_at)
        ) {$charset}";
        $sql[] = "CREATE TABLE {$p}audit_log (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            action varchar(64) NOT NULL,
            object_type varchar(64) NOT NULL,
            object_id bigint unsigned NULL,
            context longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY org_created (organization_id,created_at)
        ) {$charset}";

        foreach ($sql as $statement) {
            dbDelta($statement);
        }

        $required = [
            'organizations' => ['working_days', 'billing_cadence', 'billing_cadence_anchor', 'daily_reminders_enabled', 'billing_reminders_enabled'],
            'customers' => ['billing_cadence_override', 'billing_cadence_anchor'],
            'projects' => ['normalized_name', 'rate_prompt_shown_at', 'rate_prompt_dismissed_at'],
            'time_entries' => ['deleted_at', 'deleted_by'],
            'invoices' => ['discarded_at', 'draft_dirty', 'current_artifact_id', 'sent_at', 'paid_at', 'include_details', 'period_start', 'period_end', 'period_type'],
            'invoice_items' => ['service_start', 'service_end', 'duration_minutes', 'project_id', 'project_name'],
            'invoice_groups' => ['group_key', 'service_start', 'duration_minutes', 'summary', 'needs_context'],
            'project_aliases' => ['id'],
            'invoice_artifacts' => ['pdf_bytes', 'frozen_snapshot'],
            'invoice_events' => ['event_type'],
            'invoice_sequences' => ['next_sequence'],
            'reminder_queue' => ['idempotency_key'],
            'reminder_tokens' => ['token_digest'],
        ];
        foreach ($required as $table => $columns) {
            $existing = $wpdb->get_col("SHOW COLUMNS FROM {$p}{$table}") ?: [];
            $missing = array_values(array_diff($columns, $existing));
            if ($missing) {
                throw new RuntimeException("Schema expansion failed for {$table}: missing " . implode(', ', $missing) . '.');
            }
        }

        return ['tables' => count($sql)];
    }

    private static function expand_invoice_presentation(): array
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix . 'gigtally_';

        dbDelta("CREATE TABLE {$p}invoices (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            customer_id bigint unsigned NOT NULL,
            project_id bigint unsigned NULL,
            invoice_number varchar(64) NOT NULL,
            invoice_date date NOT NULL,
            due_date date NOT NULL,
            period_start date NULL,
            period_end date NULL,
            period_type varchar(20) NOT NULL DEFAULT 'custom',
            subtotal decimal(12,2) NOT NULL DEFAULT 0,
            tax decimal(12,2) NOT NULL DEFAULT 0,
            total decimal(12,2) NOT NULL DEFAULT 0,
            amount_paid decimal(12,2) NOT NULL DEFAULT 0,
            balance_due decimal(12,2) NOT NULL DEFAULT 0,
            status varchar(32) NOT NULL DEFAULT 'draft',
            notes text NULL,
            pdf_location text NULL,
            discarded_at datetime NULL,
            discarded_by bigint unsigned NULL,
            draft_dirty tinyint(1) NOT NULL DEFAULT 0,
            current_artifact_id bigint unsigned NULL,
            sent_at datetime NULL,
            paid_at datetime NULL,
            legacy_status varchar(32) NULL,
            include_details tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY org_number (organization_id,invoice_number),
            KEY customer_id (customer_id),
            KEY customer_period (customer_id,period_end),
            KEY project_period (project_id,period_end),
            KEY current_artifact_id (current_artifact_id)
        ) {$charset}");
        dbDelta("CREATE TABLE {$p}invoice_items (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            invoice_id bigint unsigned NOT NULL,
            time_entry_id bigint unsigned NULL,
            service_start date NULL,
            service_end date NULL,
            duration_minutes int unsigned NULL,
            project_id bigint unsigned NULL,
            project_name varchar(190) NULL,
            description text NOT NULL,
            quantity decimal(10,2) NOT NULL,
            rate decimal(12,2) NOT NULL,
            amount decimal(12,2) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY invoice_id (invoice_id),
            KEY time_entry_id (time_entry_id),
            KEY service_start (service_start),
            KEY project_id (project_id)
        ) {$charset}");
        dbDelta("CREATE TABLE {$p}invoice_groups (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            invoice_id bigint unsigned NOT NULL,
            group_key char(64) NOT NULL,
            service_start date NOT NULL,
            service_end date NOT NULL,
            project_id bigint unsigned NULL,
            project_name varchar(190) NULL,
            rate decimal(12,2) NOT NULL,
            duration_minutes int unsigned NOT NULL,
            amount decimal(12,2) NOT NULL,
            summary text NOT NULL,
            summary_source varchar(32) NOT NULL DEFAULT 'automatic',
            needs_context tinyint(1) NOT NULL DEFAULT 0,
            entry_count int unsigned NOT NULL DEFAULT 0,
            source_entry_ids longtext NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY invoice_group (invoice_id,group_key),
            KEY org_invoice (organization_id,invoice_id),
            KEY service_start (service_start)
        ) {$charset}");

        $required = [
            'invoices' => ['include_details'],
            'invoice_items' => ['service_start', 'service_end', 'duration_minutes', 'project_id', 'project_name'],
            'invoice_groups' => ['group_key', 'summary', 'needs_context', 'source_entry_ids'],
        ];
        foreach ($required as $table => $columns) {
            $existing = $wpdb->get_col("SHOW COLUMNS FROM {$p}{$table}") ?: [];
            $missing = array_values(array_diff($columns, $existing));
            if ($missing) {
                throw new RuntimeException("Invoice presentation migration failed for {$table}: missing " . implode(', ', $missing) . '.');
            }
        }
        return ['tables' => array_keys($required)];
    }

    private static function backfill_invoice_presentation(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $now = current_time('mysql', true);
        $updated = $wpdb->query(
            "UPDATE {$p}invoice_items ii
             JOIN {$p}invoices i ON i.id=ii.invoice_id AND i.organization_id=ii.organization_id
             LEFT JOIN {$p}time_entries t ON t.id=ii.time_entry_id AND t.organization_id=ii.organization_id
             LEFT JOIN {$p}projects pr ON pr.id=t.project_id AND pr.organization_id=t.organization_id
             SET ii.service_start=COALESCE(ii.service_start,t.entry_date,i.invoice_date),
                 ii.service_end=COALESCE(ii.service_end,t.entry_date,i.invoice_date),
                 ii.duration_minutes=COALESCE(ii.duration_minutes,t.duration_minutes,ROUND(ii.quantity*60)),
                 ii.project_id=COALESCE(ii.project_id,t.project_id,i.project_id),
                 ii.project_name=COALESCE(NULLIF(ii.project_name,''),pr.name)"
        );
        if ($updated === false) {
            throw new RuntimeException('Could not backfill invoice service dates and durations.');
        }

        $invoiceIds = $wpdb->get_col(
            "SELECT id FROM {$p}invoices WHERE status='draft' AND discarded_at IS NULL ORDER BY id"
        ) ?: [];
        $created = 0;
        foreach ($invoiceIds as $invoiceId) {
            $invoiceId = (int) $invoiceId;
            $items = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$p}invoice_items WHERE invoice_id=%d ORDER BY service_start,id",
                $invoiceId
            ), ARRAY_A) ?: [];
            if (! $items) {
                continue;
            }
            $organizationId = (int) $items[0]['organization_id'];
            $wpdb->delete($p . 'invoice_groups', ['invoice_id' => $invoiceId, 'organization_id' => $organizationId]);
            foreach (Invoice_Presenter::groups($items) as $group) {
                if (! $wpdb->insert($p . 'invoice_groups', [
                    'organization_id' => $organizationId,
                    'invoice_id' => $invoiceId,
                    'group_key' => $group['group_key'],
                    'service_start' => $group['service_start'],
                    'service_end' => $group['service_end'],
                    'project_id' => $group['project_id'],
                    'project_name' => $group['project_name'],
                    'rate' => $group['rate'],
                    'duration_minutes' => $group['duration_minutes'],
                    'amount' => $group['amount'],
                    'summary' => $group['summary'],
                    'summary_source' => $group['summary_source'],
                    'needs_context' => $group['needs_context'] ? 1 : 0,
                    'entry_count' => $group['entry_count'],
                    'source_entry_ids' => wp_json_encode($group['source_entry_ids']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])) {
                    throw new RuntimeException("Could not create invoice presentation groups for Draft {$invoiceId}.");
                }
                $created++;
            }
        }
        return ['items_backfilled' => (int) $updated, 'drafts' => count($invoiceIds), 'groups' => $created];
    }

    private static function validate_invoice_presentation(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $missingContext = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}invoice_items ii
             JOIN {$p}invoices i ON i.id=ii.invoice_id AND i.organization_id=ii.organization_id
             WHERE i.status='draft' AND i.discarded_at IS NULL
             AND (ii.service_start IS NULL OR ii.service_end IS NULL OR ii.duration_minutes IS NULL)"
        );
        if ($missingContext > 0) {
            throw new RuntimeException("{$missingContext} Draft invoice lines are missing service-date context.");
        }
        $missingGroups = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}invoices i
             WHERE i.status='draft' AND i.discarded_at IS NULL
             AND EXISTS (SELECT 1 FROM {$p}invoice_items ii WHERE ii.invoice_id=i.id)
             AND NOT EXISTS (SELECT 1 FROM {$p}invoice_groups g WHERE g.invoice_id=i.id AND g.organization_id=i.organization_id)"
        );
        if ($missingGroups > 0) {
            throw new RuntimeException("{$missingGroups} Draft invoices are missing weekly presentation groups.");
        }
        $orphanGroups = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}invoice_groups g
             LEFT JOIN {$p}invoices i ON i.id=g.invoice_id AND i.organization_id=g.organization_id
             WHERE i.id IS NULL"
        );
        if ($orphanGroups > 0) {
            throw new RuntimeException("{$orphanGroups} invoice presentation groups are orphaned.");
        }
        return ['draft_context_missing' => 0, 'draft_groups_missing' => 0, 'orphan_groups' => 0];
    }

    private static function expand_invoice_periods(): array
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $table = $wpdb->prefix . 'gigtally_invoices';
        dbDelta("CREATE TABLE {$table} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            customer_id bigint unsigned NOT NULL,
            project_id bigint unsigned NULL,
            invoice_number varchar(64) NOT NULL,
            invoice_date date NOT NULL,
            due_date date NOT NULL,
            period_start date NULL,
            period_end date NULL,
            period_type varchar(20) NOT NULL DEFAULT 'custom',
            subtotal decimal(12,2) NOT NULL DEFAULT 0,
            tax decimal(12,2) NOT NULL DEFAULT 0,
            total decimal(12,2) NOT NULL DEFAULT 0,
            amount_paid decimal(12,2) NOT NULL DEFAULT 0,
            balance_due decimal(12,2) NOT NULL DEFAULT 0,
            status varchar(32) NOT NULL DEFAULT 'draft',
            notes text NULL,
            pdf_location text NULL,
            discarded_at datetime NULL,
            discarded_by bigint unsigned NULL,
            draft_dirty tinyint(1) NOT NULL DEFAULT 0,
            current_artifact_id bigint unsigned NULL,
            sent_at datetime NULL,
            paid_at datetime NULL,
            legacy_status varchar(32) NULL,
            include_details tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY org_number (organization_id,invoice_number),
            KEY customer_id (customer_id),
            KEY customer_period (customer_id,period_end),
            KEY project_period (project_id,period_end),
            KEY current_artifact_id (current_artifact_id)
        ) {$charset}");
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table}") ?: [];
        $missing = array_values(array_diff(['period_start', 'period_end', 'period_type'], $columns));
        if ($missing) {
            throw new RuntimeException('Invoice period expansion failed: missing ' . implode(', ', $missing) . '.');
        }
        return ['columns' => ['period_start', 'period_end', 'period_type']];
    }

    private static function backfill_invoice_periods(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $rows = $wpdb->get_results(
            "SELECT i.id,i.organization_id,i.invoice_date,i.period_start,i.period_end,i.period_type,
                    MIN(ii.service_start) first_service,MAX(ii.service_end) last_service
             FROM {$p}invoices i LEFT JOIN {$p}invoice_items ii ON ii.invoice_id=i.id AND ii.organization_id=i.organization_id
             GROUP BY i.id ORDER BY i.id",
            ARRAY_A
        ) ?: [];
        $updated = 0;
        foreach ($rows as $row) {
            if (! empty($row['period_start']) && ! empty($row['period_end'])) {
                continue;
            }
            $start = (string) (($row['first_service'] ?? '') ?: $row['invoice_date']);
            $end = (string) (($row['last_service'] ?? '') ?: $row['invoice_date']);
            $invoiceDate = new \DateTimeImmutable((string) $row['invoice_date']);
            $month = $invoiceDate->format('Y-m');
            $spanDays = (new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days;
            if (
                $invoiceDate->format('Y-m-d') === $invoiceDate->modify('last day of this month')->format('Y-m-d')
                && substr($start, 0, 7) === $month
                && substr($end, 0, 7) === $month
                && is_int($spanDays)
                && $spanDays >= 7
            ) {
                $start = $invoiceDate->modify('first day of this month')->format('Y-m-d');
                $end = $invoiceDate->modify('last day of this month')->format('Y-m-d');
            }
            if ($wpdb->update($p . 'invoices', [
                'period_start' => $start,
                'period_end' => $end,
                'period_type' => self::period_type($start, $end),
            ], ['id' => (int) $row['id'], 'organization_id' => (int) $row['organization_id']]) === false) {
                throw new RuntimeException('Could not backfill invoice billing period ' . (int) $row['id'] . '.');
            }
            $updated++;
        }

        $drafts = $wpdb->get_results(
            "SELECT id,organization_id,period_start,period_end FROM {$p}invoices WHERE status='draft' AND discarded_at IS NULL ORDER BY id",
            ARRAY_A
        ) ?: [];
        $groupsCreated = 0;
        $now = current_time('mysql', true);
        foreach ($drafts as $invoice) {
            $existing = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$p}invoice_groups WHERE invoice_id=%d AND organization_id=%d ORDER BY id",
                (int) $invoice['id'],
                (int) $invoice['organization_id']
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
                    $manualBySources[self::group_source_key($sourceIds, $saved)] = $saved;
                }
            }
            $items = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$p}invoice_items WHERE invoice_id=%d AND organization_id=%d ORDER BY service_start,id",
                (int) $invoice['id'],
                (int) $invoice['organization_id']
            ), ARRAY_A) ?: [];
            if (! $items) {
                continue;
            }
            if ($wpdb->delete($p . 'invoice_groups', ['invoice_id' => (int) $invoice['id'], 'organization_id' => (int) $invoice['organization_id']]) === false) {
                throw new RuntimeException('Could not replace Draft billing-period groups.');
            }
            foreach (Invoice_Presenter::groups($items, (string) $invoice['period_start'], (string) $invoice['period_end']) as $group) {
                $saved = $manualByKey[$group['group_key']] ?? $manualBySources[self::group_source_key($group['source_entry_ids'], $group)] ?? null;
                if ($saved) {
                    $group['summary'] = (string) $saved['summary'];
                    $group['summary_source'] = 'manual';
                    $group['needs_context'] = ! empty($saved['needs_context']);
                }
                if (! $wpdb->insert($p . 'invoice_groups', [
                    'organization_id' => (int) $invoice['organization_id'],
                    'invoice_id' => (int) $invoice['id'],
                    'group_key' => $group['group_key'],
                    'service_start' => $group['service_start'],
                    'service_end' => $group['service_end'],
                    'project_id' => $group['project_id'],
                    'project_name' => $group['project_name'],
                    'rate' => $group['rate'],
                    'duration_minutes' => $group['duration_minutes'],
                    'amount' => $group['amount'],
                    'summary' => $group['summary'],
                    'summary_source' => $group['summary_source'],
                    'needs_context' => $group['needs_context'] ? 1 : 0,
                    'entry_count' => $group['entry_count'],
                    'source_entry_ids' => wp_json_encode($group['source_entry_ids']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])) {
                    throw new RuntimeException('Could not retain every clipped Draft billing-period group.');
                }
                $groupsCreated++;
            }
        }
        return ['periods_backfilled' => $updated, 'drafts_rebuilt' => count($drafts), 'groups_created' => $groupsCreated];
    }

    /** @param array<int,mixed> $sourceIds */
    private static function group_source_key(array $sourceIds, array $group): string
    {
        $sourceIds = array_values(array_filter(array_unique(array_map('intval', $sourceIds))));
        sort($sourceIds, SORT_NUMERIC);
        return implode('|', [
            implode(',', $sourceIds),
            (int) ($group['project_id'] ?? 0),
            number_format((float) ($group['rate'] ?? 0), 2, '.', ''),
        ]);
    }

    private static function validate_invoice_periods(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $invalid = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}invoices WHERE period_start IS NULL OR period_end IS NULL OR period_start>period_end OR period_type NOT IN ('single_day','weekly','monthly','custom')"
        );
        if ($invalid > 0) {
            throw new RuntimeException("{$invalid} invoices have invalid billing periods.");
        }
        $outsideWork = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}time_entries t JOIN {$p}invoices i ON i.id=t.invoice_id AND i.organization_id=t.organization_id
             WHERE t.deleted_at IS NULL AND (t.entry_date<i.period_start OR t.entry_date>i.period_end)"
        );
        if ($outsideWork > 0) {
            throw new RuntimeException("{$outsideWork} attached time entries fall outside their invoice billing period.");
        }
        $outsideGroups = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}invoice_groups g JOIN {$p}invoices i ON i.id=g.invoice_id AND i.organization_id=g.organization_id
             WHERE i.status='draft' AND i.discarded_at IS NULL AND (g.service_start<i.period_start OR g.service_end>i.period_end)"
        );
        if ($outsideGroups > 0) {
            throw new RuntimeException("{$outsideGroups} Draft summary groups extend outside their billing period.");
        }
        return ['invalid_periods' => 0, 'outside_work' => 0, 'outside_draft_groups' => 0];
    }

    private static function expand_work_suggestions(): array
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $entries = $wpdb->prefix . 'gigtally_time_entries';
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$entries}") ?: [];
        $additions = [
            'source_actor' => "ALTER TABLE {$entries} ADD source_actor varchar(20) NOT NULL DEFAULT 'human' AFTER source",
            'source_reference' => "ALTER TABLE {$entries} ADD source_reference varchar(255) NULL AFTER source_actor",
            'suggestion_id' => "ALTER TABLE {$entries} ADD suggestion_id bigint unsigned NULL AFTER source_reference",
            'confirmed_by' => "ALTER TABLE {$entries} ADD confirmed_by bigint unsigned NULL AFTER suggestion_id",
            'confirmed_at' => "ALTER TABLE {$entries} ADD confirmed_at datetime NULL AFTER confirmed_by",
        ];
        foreach ($additions as $column => $statement) {
            if (! in_array($column, $columns, true) && $wpdb->query($statement) === false) {
                throw new RuntimeException("Could not add work-entry provenance column {$column}.");
            }
        }
        $indexes = $wpdb->get_col("SHOW INDEX FROM {$entries}", 2) ?: [];
        if (! in_array('suggestion_id', $indexes, true) && $wpdb->query("ALTER TABLE {$entries} ADD KEY suggestion_id (suggestion_id)") === false) {
            throw new RuntimeException('Could not add the work-entry suggestion index.');
        }

        $suggestions = $wpdb->prefix . 'gigtally_work_suggestions';
        dbDelta("CREATE TABLE {$suggestions} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            organization_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            project_id bigint unsigned NULL,
            suggested_entry_date date NULL,
            suggested_duration_minutes int unsigned NULL,
            description text NOT NULL,
            source varchar(32) NOT NULL DEFAULT 'manual',
            source_actor varchar(20) NOT NULL DEFAULT 'human',
            source_reference varchar(255) NULL,
            source_context longtext NULL,
            confidence decimal(5,4) NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            reviewed_by bigint unsigned NULL,
            reviewed_at datetime NULL,
            accepted_entry_id bigint unsigned NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY org_user_status (organization_id,user_id,status),
            KEY project_id (project_id),
            KEY accepted_entry_id (accepted_entry_id)
        ) {$charset}");

        $entryColumns = $wpdb->get_col("SHOW COLUMNS FROM {$entries}") ?: [];
        $suggestionColumns = $wpdb->get_col("SHOW COLUMNS FROM {$suggestions}") ?: [];
        $missingEntries = array_values(array_diff(array_keys($additions), $entryColumns));
        $missingSuggestions = array_values(array_diff(['id', 'organization_id', 'user_id', 'description', 'source_actor', 'status', 'accepted_entry_id'], $suggestionColumns));
        if ($missingEntries || $missingSuggestions) {
            throw new RuntimeException('Work-suggestion schema expansion did not complete.');
        }
        return ['entry_columns' => array_keys($additions), 'table' => 'work_suggestions'];
    }

    private static function backfill_entry_provenance(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_time_entries';
        $updated = $wpdb->query(
            "UPDATE {$table}
             SET source_actor='human',confirmed_by=COALESCE(confirmed_by,user_id),confirmed_at=COALESCE(confirmed_at,created_at)
             WHERE source_actor='' OR source_actor IS NULL OR confirmed_by IS NULL OR confirmed_at IS NULL"
        );
        if ($updated === false) {
            throw new RuntimeException('Could not backfill work-entry provenance.');
        }
        return ['entries_backfilled' => (int) $updated];
    }

    private static function validate_work_suggestions(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $invalidEntries = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}time_entries WHERE source_actor NOT IN ('human','agent','integration') OR confirmed_by IS NULL OR confirmed_at IS NULL"
        );
        if ($invalidEntries > 0) {
            throw new RuntimeException("{$invalidEntries} time entries are missing confirmation provenance.");
        }
        $invalidSuggestions = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}work_suggestions WHERE status NOT IN ('pending','accepted','dismissed') OR source_actor NOT IN ('human','agent','integration')"
        );
        if ($invalidSuggestions > 0) {
            throw new RuntimeException("{$invalidSuggestions} work suggestions have invalid review state.");
        }
        $orphaned = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}work_suggestions s
             LEFT JOIN {$p}time_entries t ON t.id=s.accepted_entry_id AND t.organization_id=s.organization_id
             WHERE s.status='accepted' AND (s.accepted_entry_id IS NULL OR t.id IS NULL)"
        );
        if ($orphaned > 0) {
            throw new RuntimeException("{$orphaned} accepted work suggestions are missing their confirmed time entry.");
        }
        return ['invalid_entries' => 0, 'invalid_suggestions' => 0, 'orphaned_acceptances' => 0];
    }

    private static function add_suggestion_source_uniqueness(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_work_suggestions';
        $duplicates = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM (
                SELECT organization_id,user_id,source_actor,source_reference
                FROM {$table}
                WHERE source_reference IS NOT NULL AND source_reference<>''
                GROUP BY organization_id,user_id,source_actor,source_reference
                HAVING COUNT(*)>1
            ) duplicate_sources"
        );
        if ($duplicates > 0) {
            throw new RuntimeException("{$duplicates} duplicate suggestion sources require review before Calendar sync can be enabled.");
        }
        $indexes = $wpdb->get_results("SHOW INDEX FROM {$table}", ARRAY_A) ?: [];
        $hasIndex = false;
        foreach ($indexes as $index) {
            if (($index['Key_name'] ?? '') === 'suggestion_source') {
                $hasIndex = true;
                break;
            }
        }
        if (! $hasIndex && $wpdb->query(
            "ALTER TABLE {$table} ADD UNIQUE KEY suggestion_source (organization_id,user_id,source_actor,source_reference)"
        ) === false) {
            throw new RuntimeException('Could not add Calendar suggestion deduplication.');
        }
        return ['duplicate_sources' => 0, 'unique_index' => 'suggestion_source'];
    }

    private static function validate_calendar_suggestions(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_work_suggestions';
        $invalid = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table}
             WHERE source='calendar' AND (
                source_actor<>'integration'
                OR source_reference IS NULL
                OR source_reference NOT LIKE 'google_calendar:%'
                OR suggested_entry_date IS NULL
                OR suggested_duration_minutes IS NULL
             )"
        );
        if ($invalid > 0) {
            throw new RuntimeException("{$invalid} Calendar suggestions are missing integration provenance.");
        }
        return ['invalid_calendar_suggestions' => 0];
    }

    private static function expand_project_billing(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $tables = [
            'projects' => [
                'billing_type' => "ALTER TABLE {$p}projects ADD billing_type varchar(20) NOT NULL DEFAULT 'hourly' AFTER status",
                'fixed_price' => "ALTER TABLE {$p}projects ADD fixed_price decimal(12,2) NULL AFTER default_hourly_rate",
                'invoice_terms_override' => "ALTER TABLE {$p}projects ADD invoice_terms_override int unsigned NULL AFTER fixed_price",
            ],
            'invoices' => [
                'payment_terms_days' => "ALTER TABLE {$p}invoices ADD payment_terms_days int unsigned NOT NULL DEFAULT 30 AFTER due_date",
            ],
            'invoice_items' => [
                'billing_type' => "ALTER TABLE {$p}invoice_items ADD billing_type varchar(20) NOT NULL DEFAULT 'hourly' AFTER description",
            ],
            'invoice_groups' => [
                'billing_type' => "ALTER TABLE {$p}invoice_groups ADD billing_type varchar(20) NOT NULL DEFAULT 'hourly' AFTER project_name",
                'quantity' => "ALTER TABLE {$p}invoice_groups ADD quantity decimal(10,2) NOT NULL DEFAULT 0 AFTER duration_minutes",
            ],
        ];
        foreach ($tables as $table => $additions) {
            $columns = $wpdb->get_col("SHOW COLUMNS FROM {$p}{$table}") ?: [];
            foreach ($additions as $column => $statement) {
                if (! in_array($column, $columns, true) && $wpdb->query($statement) === false) {
                    throw new RuntimeException("Could not add project billing column {$table}.{$column}.");
                }
            }
        }
        return ['tables' => array_keys($tables)];
    }

    private static function backfill_project_billing(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $wpdb->query("UPDATE {$p}projects SET billing_type='hourly' WHERE billing_type='' OR billing_type IS NULL");
        $wpdb->query("UPDATE {$p}invoice_items SET billing_type='hourly' WHERE billing_type='' OR billing_type IS NULL");
        $wpdb->query("UPDATE {$p}invoice_groups SET billing_type='hourly',quantity=ROUND(duration_minutes/60,2) WHERE billing_type='' OR billing_type IS NULL OR quantity=0");
        $updated = $wpdb->query(
            "UPDATE {$p}invoices SET payment_terms_days=GREATEST(0,DATEDIFF(due_date,invoice_date))"
        );
        if ($updated === false) {
            throw new RuntimeException('Could not preserve existing invoice payment terms.');
        }
        return ['invoices' => (int) $updated, 'existing_billing_type' => 'hourly'];
    }

    private static function validate_project_billing(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $invalidProjects = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}projects WHERE billing_type NOT IN ('hourly','fixed') OR (billing_type='fixed' AND (fixed_price IS NULL OR fixed_price<0)) OR invoice_terms_override>365"
        );
        $invalidLines = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}invoice_items WHERE billing_type NOT IN ('hourly','fixed')"
        );
        $invalidGroups = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$p}invoice_groups WHERE billing_type NOT IN ('hourly','fixed') OR quantity<0"
        );
        if ($invalidProjects + $invalidLines + $invalidGroups > 0) {
            throw new RuntimeException('Project billing migration found invalid projects or invoice lines.');
        }
        return ['invalid_projects' => 0, 'invalid_lines' => 0, 'invalid_groups' => 0];
    }

    private static function period_type(string $start, string $end): string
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

    private static function backfill_project_statuses(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_projects';
        $changed = (int) $wpdb->query("UPDATE {$table} SET status='active' WHERE status='on_hold'");
        $invalid = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status NOT IN ('active','completed','archived')");
        if ($invalid > 0) {
            throw new RuntimeException("{$invalid} project rows have unsupported statuses.");
        }
        return ['on_hold_to_active' => $changed];
    }

    private static function backfill_project_resolution(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_projects';
        $rows = $wpdb->get_results("SELECT id,organization_id,name,status FROM {$table} ORDER BY id", ARRAY_A) ?: [];
        $active = [];
        foreach ($rows as $row) {
            $normalized = self::normalize_identifier((string) $row['name']);
            if ($normalized === '') {
                throw new RuntimeException('A project has an empty normalized name.');
            }
            if ($row['status'] === 'active') {
                $key = (int) $row['organization_id'] . ':' . $normalized;
                if (isset($active[$key])) {
                    throw new RuntimeException("Active projects {$active[$key]} and {$row['id']} have colliding normalized names.");
                }
                $active[$key] = (int) $row['id'];
            }
            $wpdb->update($table, ['normalized_name' => $normalized], ['id' => (int) $row['id']]);
        }
        return ['projects' => count($rows)];
    }

    private static function classify_rates(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $ambiguousEntries = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}time_entries WHERE billable=1 AND hourly_rate=0 AND billable_amount=0");
        $ambiguousProjects = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}projects WHERE default_hourly_rate=0");
        $ambiguousOrganizations = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}organizations WHERE default_hourly_rate=0");
        if ($ambiguousEntries + $ambiguousProjects + $ambiguousOrganizations > 0) {
            throw new RuntimeException(sprintf(
                'Ambiguous legacy zero rates block migration (%d entries, %d projects, %d organizations). Classify each as unrated or intentionally free.',
                $ambiguousEntries,
                $ambiguousProjects,
                $ambiguousOrganizations
            ));
        }
        $wpdb->query("UPDATE {$p}time_entries SET billable_amount=NULL WHERE hourly_rate IS NULL AND billable=1");
        return ['ambiguous' => 0];
    }

    private static function seed_invoice_sequences(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $organizations = $wpdb->get_results("SELECT id,timezone FROM {$p}organizations ORDER BY id", ARRAY_A) ?: [];
        $seeded = 0;
        foreach ($organizations as $organization) {
            $timezone = in_array($organization['timezone'], timezone_identifiers_list(), true) ? $organization['timezone'] : 'UTC';
            $year = (int) wp_date('Y', null, new \DateTimeZone($timezone));
            $numbers = $wpdb->get_col($wpdb->prepare(
                "SELECT invoice_number FROM {$p}invoices WHERE organization_id=%d",
                (int) $organization['id']
            )) ?: [];
            $max = 0;
            foreach ($numbers as $number) {
                if (preg_match('/^' . preg_quote((string) $year, '/') . '-(\d+)$/', (string) $number, $match)) {
                    $max = max($max, (int) $match[1]);
                }
            }
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$p}invoice_sequences (organization_id,sequence_year,next_sequence,updated_at)
                 VALUES (%d,%d,%d,%s) ON DUPLICATE KEY UPDATE next_sequence=GREATEST(next_sequence,VALUES(next_sequence)),updated_at=VALUES(updated_at)",
                (int) $organization['id'],
                $year,
                $max + 1,
                current_time('mysql', true)
            ));
            $seeded++;
        }
        return ['organizations' => $seeded];
    }

    private static function backfill_invoice_lifecycle(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_invoices';
        $ready = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status='ready'");
        $void = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status='void'");
        if ($ready || $void) {
            throw new RuntimeException("Legacy invoice review is required before migration ({$ready} Ready, {$void} Void).");
        }
        $invalid = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status NOT IN ('draft','sent','paid')");
        if ($invalid) {
            throw new RuntimeException("{$invalid} invoices have unsupported statuses.");
        }
        $historic = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('sent','paid') AND current_artifact_id IS NULL");
        if ($historic) {
            throw new RuntimeException("{$historic} historic Sent/Paid invoices need artifact reconstruction review before migration.");
        }
        return ['historic_artifacts_required' => 0];
    }

    private static function backfill_reminder_defaults(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'gigtally_organizations';
        $working = wp_json_encode([1, 2, 3, 4, 5]);
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET working_days=%s WHERE working_days IS NULL OR working_days=''", $working));
        $wpdb->query("UPDATE {$table} SET billing_cadence='monthly',billing_cadence_anchor=NULL WHERE billing_cadence IS NULL OR billing_cadence='' OR billing_cadence NOT IN ('weekly','every_two_weeks','monthly','off')");
        return ['working_days_default' => [1, 2, 3, 4, 5], 'existing_anchors' => 'user_required'];
    }

    private static function validate_relationships(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'gigtally_';
        $checks = [
            'membership organization' => "SELECT COUNT(*) FROM {$p}organization_users x LEFT JOIN {$p}organizations o ON o.id=x.organization_id WHERE o.id IS NULL",
            'project organization' => "SELECT COUNT(*) FROM {$p}projects x LEFT JOIN {$p}organizations o ON o.id=x.organization_id WHERE o.id IS NULL",
            'project customer' => "SELECT COUNT(*) FROM {$p}projects x LEFT JOIN {$p}customers c ON c.id=x.customer_id AND c.organization_id=x.organization_id WHERE x.customer_id IS NOT NULL AND c.id IS NULL",
            'time project' => "SELECT COUNT(*) FROM {$p}time_entries x LEFT JOIN {$p}projects p ON p.id=x.project_id AND p.organization_id=x.organization_id WHERE p.id IS NULL",
            'time invoice' => "SELECT COUNT(*) FROM {$p}time_entries x LEFT JOIN {$p}invoices i ON i.id=x.invoice_id AND i.organization_id=x.organization_id WHERE x.invoice_id IS NOT NULL AND i.id IS NULL",
            'invoice customer' => "SELECT COUNT(*) FROM {$p}invoices x LEFT JOIN {$p}customers c ON c.id=x.customer_id AND c.organization_id=x.organization_id WHERE c.id IS NULL",
            'invoice item' => "SELECT COUNT(*) FROM {$p}invoice_items x LEFT JOIN {$p}invoices i ON i.id=x.invoice_id AND i.organization_id=x.organization_id WHERE i.id IS NULL",
        ];
        foreach ($checks as $label => $sql) {
            $count = (int) $wpdb->get_var($sql);
            if ($count > 0) {
                throw new RuntimeException("Relationship validation failed for {$label}: {$count} rows.");
            }
        }
        return ['checks' => count($checks)];
    }

    private static function snapshot(): array
    {
        global $wpdb;
        $counts = [];
        foreach (['organizations', 'organization_users', 'customers', 'projects', 'time_entries', 'invoices', 'invoice_items', 'ai_logs', 'audit_log'] as $name) {
            $table = $wpdb->prefix . 'gigtally_' . $name;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
                $counts[$name] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
            }
        }
        return ['counts' => $counts, 'captured_at' => current_time('mysql', true)];
    }

    private static function normalize_identifier(string $value): string
    {
        $value = remove_accents(wp_strip_all_tags($value));
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? '';
        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }
}
