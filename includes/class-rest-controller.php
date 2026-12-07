<?php

declare(strict_types=1);

namespace GigTally;

use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class REST_Controller
{
    private const NS = 'gigtally/v1';

    public function __construct(
        private readonly Repository $repository,
        private readonly Access $access,
        private readonly AI_Service $ai,
        private readonly Google_Calendar $calendar,
        private readonly PDF_Service $pdf
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public function routes(): void
    {
        $this->route('/dashboard', 'GET', fn () => $this->repository->dashboard(), 'view_or_onboard');
        $this->route('/onboarding', 'POST', fn (WP_REST_Request $r) => $this->repository->onboard($r->get_json_params() ?: []), 'view_or_onboard');

        $this->route('/customers', 'GET', fn () => $this->repository->customers(), 'view');
        $this->route('/customers', 'POST', fn (WP_REST_Request $r) => $this->repository->save_customer($r->get_json_params() ?: []), 'manage_customers');
        $this->route('/customers/(?P<id>\d+)', 'PUT', fn (WP_REST_Request $r) => $this->repository->save_customer($r->get_json_params() ?: [], (int) $r['id']), 'manage_customers');

        $this->route('/projects', 'GET', fn (WP_REST_Request $r) => $this->repository->projects(['status' => $r->get_param('status')]), 'view');
        $this->route('/projects', 'POST', fn (WP_REST_Request $r) => $this->repository->save_project($r->get_json_params() ?: []), 'manage_projects');
        $this->route('/projects/(?P<id>\d+)', 'GET', fn (WP_REST_Request $r) => $this->repository->project((int) $r['id']) ?: new WP_Error('not_found', 'Project not found.', ['status' => 404]), 'view');
        $this->route('/projects/(?P<id>\d+)', 'PUT', fn (WP_REST_Request $r) => $this->repository->save_project($r->get_json_params() ?: [], (int) $r['id']), 'manage_projects');
        $this->route('/projects/(?P<id>\d+)', 'DELETE', fn (WP_REST_Request $r) => $this->repository->delete_project((int) $r['id']), 'manage_projects');
        $this->route('/projects/(?P<id>\d+)/rate-prompt', 'POST', fn (WP_REST_Request $r) => $this->repository->resolve_rate_prompt((int) $r['id'], $r->get_json_params() ?: []), 'manage_projects');

        $this->route('/time-entries', 'GET', fn (WP_REST_Request $r) => $this->repository->time_entries($this->filters($r)), 'view');
        $this->route('/time-entries', 'POST', fn (WP_REST_Request $r) => $this->repository->save_time_entry($r->get_json_params() ?: []), 'record');
        $this->route('/time-entries/batch', 'POST', fn (WP_REST_Request $r) => $this->repository->save_time_entries((array) (($r->get_json_params() ?: [])['entries'] ?? [])), 'record');
        $this->route('/time-entries/(?P<id>\d+)', 'PUT', fn (WP_REST_Request $r) => $this->repository->save_time_entry($r->get_json_params() ?: [], (int) $r['id']), 'edit_own');
        $this->route('/time-entries/(?P<id>\d+)', 'DELETE', fn (WP_REST_Request $r) => $this->repository->delete_time_entry((int) $r['id']), 'edit_own');
        $this->route('/time-entries/(?P<id>\d+)/approve', 'POST', fn (WP_REST_Request $r) => $this->repository->approve_time_entry((int) $r['id']), 'approve');
        $this->route('/time-entries/approve-period', 'POST', fn (WP_REST_Request $r) => $this->repository->approve_time_period($r->get_json_params() ?: []), 'approve');

        $this->route('/work-suggestions', 'GET', fn (WP_REST_Request $r) => $this->repository->work_suggestions(sanitize_key((string) ($r->get_param('status') ?: 'pending'))), 'record');
        $this->route('/work-suggestions', 'POST', fn (WP_REST_Request $r) => $this->repository->save_work_suggestion($r->get_json_params() ?: []), 'record');
        $this->route('/work-suggestions/batch', 'POST', fn (WP_REST_Request $r) => $this->repository->save_work_suggestions((array) (($r->get_json_params() ?: [])['suggestions'] ?? [])), 'record');
        $this->route('/work-suggestions/(?P<id>\d+)/accept', 'POST', fn (WP_REST_Request $r) => $this->repository->accept_work_suggestion((int) $r['id'], $r->get_json_params() ?: []), 'record');
        $this->route('/work-suggestions/(?P<id>\d+)/dismiss', 'POST', fn (WP_REST_Request $r) => $this->repository->dismiss_work_suggestion((int) $r['id']), 'record');

        $this->route('/integrations/google-calendar', 'GET', fn () => $this->calendar->status(), 'record');
        $this->route('/integrations/google-calendar/sync', 'POST', fn () => [
            'sync' => $this->calendar->sync_current_user(),
            'status' => $this->calendar->status(),
        ], 'record');
        $this->route('/integrations/google-calendar/disconnect', 'POST', fn () => $this->calendar->disconnect_current_user(), 'record');

        $this->route('/transcribe', 'POST', fn () => $this->ai->transcribe($_FILES['audio'] ?? []), 'record');
        $this->route('/interpret', 'POST', fn (WP_REST_Request $r) => $this->ai->interpret((string) ($r->get_json_params()['text'] ?? '')), 'record');

        $this->route('/profile', 'GET', fn () => $this->repository->personal_profile(), 'view');
        $this->route('/profile', 'PUT', fn (WP_REST_Request $r) => $this->repository->update_personal_profile($r->get_json_params() ?: []), 'view');
        $this->route('/profile/photo', 'POST', fn () => $this->repository->upload_profile_photo($_FILES['image'] ?? []), 'view');
        $this->route('/profile/photo', 'DELETE', fn () => $this->repository->remove_profile_photo(), 'view');

        $this->route('/reports', 'GET', fn (WP_REST_Request $r) => $this->repository->report($this->filters($r)), 'reports');
        register_rest_route(self::NS, '/reports/export', [
            'methods' => 'GET',
            'callback' => [$this, 'export_report'],
            'permission_callback' => fn () => $this->access->rest('reports'),
        ]);

        $this->route('/invoices', 'GET', fn () => $this->repository->invoices(), 'invoices');
        $this->route('/invoices', 'POST', fn (WP_REST_Request $r) => $this->repository->create_invoice($r->get_json_params() ?: []), 'invoices');
        $this->route('/invoices/period-suggestion', 'GET', fn (WP_REST_Request $r) => $this->repository->invoice_period_suggestion((int) $r->get_param('customer_id'), (int) $r->get_param('project_id')), 'invoices');
        $this->route('/invoices/(?P<id>\d+)', 'GET', fn (WP_REST_Request $r) => $this->repository->invoice((int) $r['id']) ?: new WP_Error('not_found', 'Invoice not found.', ['status' => 404]), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/status', 'POST', fn (WP_REST_Request $r) => $this->repository->update_invoice_status((int) $r['id'], sanitize_key((string) ($r->get_json_params()['status'] ?? ''))), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/discard', 'POST', fn (WP_REST_Request $r) => $this->repository->discard_invoice((int) $r['id']), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/rebuild', 'POST', fn (WP_REST_Request $r) => $this->repository->rebuild_invoice((int) $r['id']), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/reopen', 'POST', fn (WP_REST_Request $r) => $this->repository->reopen_invoice((int) $r['id']), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/mark-sent', 'POST', fn (WP_REST_Request $r) => $this->repository->mark_invoice_sent((int) $r['id']), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/mark-paid', 'POST', fn (WP_REST_Request $r) => $this->repository->mark_invoice_paid((int) $r['id']), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/presentation', 'PUT', fn (WP_REST_Request $r) => $this->repository->update_invoice_presentation((int) $r['id'], $r->get_json_params() ?: []), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/notes', 'PUT', fn (WP_REST_Request $r) => $this->repository->update_invoice_notes((int) $r['id'], $r->get_json_params() ?: []), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/period', 'PUT', fn (WP_REST_Request $r) => $this->repository->update_invoice_period((int) $r['id'], $r->get_json_params() ?: []), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/groups/(?P<group_id>\d+)', 'PUT', fn (WP_REST_Request $r) => $this->repository->update_invoice_group((int) $r['id'], (int) $r['group_id'], $r->get_json_params() ?: []), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/time-entries', 'POST', fn (WP_REST_Request $r) => $this->repository->add_invoice_time((int) $r['id'], $r->get_json_params() ?: []), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/time-entries/(?P<entry_id>\d+)', 'PUT', fn (WP_REST_Request $r) => $this->repository->correct_invoice_time((int) $r['id'], (int) $r['entry_id'], $r->get_json_params() ?: []), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/time-entries/(?P<entry_id>\d+)', 'DELETE', fn (WP_REST_Request $r) => $this->repository->correct_invoice_time((int) $r['id'], (int) $r['entry_id'], [], true), 'invoices');
        $this->route('/invoices/(?P<id>\d+)/time-entries/(?P<entry_id>\d+)/return', 'POST', fn (WP_REST_Request $r) => $this->repository->return_invoice_time((int) $r['id'], (int) $r['entry_id']), 'invoices');
        register_rest_route(self::NS, '/invoices/(?P<id>\d+)/pdf', [
            'methods' => 'GET',
            'callback' => [$this, 'invoice_pdf'],
            'permission_callback' => fn () => $this->access->rest('invoices'),
        ]);
        $this->route('/settings', 'GET', fn () => ['organization' => $this->repository->organization(), 'profile' => $this->repository->personal_profile()], 'settings');
        $this->route('/settings', 'PUT', fn (WP_REST_Request $r) => $this->repository->update_settings($r->get_json_params() ?: []), 'settings');
        $this->route('/settings/logo', 'POST', fn () => $this->repository->upload_company_logo($_FILES['image'] ?? []), 'settings');
        $this->route('/settings/logo', 'DELETE', fn () => $this->repository->remove_company_logo(), 'settings');
    }

    private function route(string $path, string $methods, callable|array $callback, string $capability): void
    {
        register_rest_route(self::NS, $path, [
            'methods' => $methods,
            'callback' => function (WP_REST_Request $request) use ($callback) {
                try {
                    $result = call_user_func($callback, $request);
                    if (is_wp_error($result)) {
                        return $result;
                    }
                    return new WP_REST_Response(['data' => $result, 'meta' => ['version' => GIGTALLY_VERSION]], 200);
                } catch (RuntimeException $e) {
                    return new WP_Error('gigtally_invalid', $e->getMessage(), ['status' => 422]);
                } catch (\Throwable $e) {
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        error_log('[GigTally] ' . $e->getMessage());
                    }
                    return new WP_Error('gigtally_error', 'GigTally could not complete that request.', ['status' => 500]);
                }
            },
            'permission_callback' => function () use ($capability) {
                if ($capability === 'view_or_onboard') {
                    return is_user_logged_in();
                }
                return $this->access->rest($capability);
            },
        ]);
    }

    private function filters(WP_REST_Request $request): array
    {
        return array_filter([
            'from' => $request->get_param('from'),
            'to' => $request->get_param('to'),
            'project_id' => $request->get_param('project_id'),
            'customer_id' => $request->get_param('customer_id'),
            'user_id' => $request->get_param('user_id'),
            'billable' => $request->get_param('billable'),
            'status' => $request->get_param('status'),
            'uninvoiced' => $request->get_param('uninvoiced'),
            'limit' => $request->get_param('limit'),
            'per_page' => $request->get_param('per_page'),
            'page' => $request->get_param('page'),
        ], static fn ($v) => $v !== null && $v !== '');
    }

    public function export_report(WP_REST_Request $request)
    {
        $report = $this->repository->report($this->filters($request));
        $format = sanitize_key((string) ($request->get_param('format') ?: 'csv'));
        $from = sanitize_text_field((string) ($request->get_param('from') ?: 'All time'));
        $to = sanitize_text_field((string) ($request->get_param('to') ?: wp_date('Y-m-d')));
        nocache_headers();
        if ($format === 'pdf') {
            $body = $this->pdf->report($this->repository->billing_organization(), $report, $from, $to);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="gigtally-report.pdf"');
            echo $body;
            exit;
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="gigtally-report.csv"');
        $out = fopen('php://output', 'wb');
        fputcsv($out, ['Date', 'Project', 'Customer', 'Worker', 'Hours', 'Description', 'Billable', 'Rate', 'Amount', 'Status']);
        foreach ($report['entries'] as $entry) {
            fputcsv($out, array_map([$this, 'safe_csv_cell'], [$entry['entry_date'], $entry['project_name'], $entry['customer_name'], $entry['worker_name'], round($entry['duration_minutes'] / 60, 2), $entry['description'], $entry['billable'] ? 'Yes' : 'No', $entry['hourly_rate'], $entry['billable_amount'], $entry['status']]));
        }
        fclose($out);
        exit;
    }

    public function invoice_pdf(WP_REST_Request $request)
    {
        $invoice = $this->repository->invoice((int) $request['id']);
        if (! $invoice) {
            return new WP_Error('not_found', 'Invoice not found.', ['status' => 404]);
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="GigTally-' . sanitize_file_name((string) $invoice['invoice_number']) . '.pdf"');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow', true);
        $bytes = $this->repository->invoice_pdf_bytes((int) $request['id']);
        if ($bytes === null) {
            return new WP_Error('artifact_missing', 'The retained invoice PDF is unavailable.', ['status' => 409]);
        }
        echo $bytes;
        exit;
    }

    private function safe_csv_cell(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        return preg_match('/^[=+\-@]/', ltrim($value)) ? "'" . $value : $value;
    }
}
