<?php

declare(strict_types=1);

namespace GigTally;

function remove_accents(string $value): string
{
    $converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    return $converted === false ? $value : $converted;
}

function wp_strip_all_tags(string $value): string
{
    return strip_tags($value);
}

function sanitize_key(string $value): string
{
    return strtolower(preg_replace('/[^a-z0-9_\-]/', '', $value) ?? '');
}

function sanitize_text_field(string $value): string
{
    return trim(strip_tags($value));
}

function get_current_user_id(): int
{
    return 7;
}

function wp_get_current_user(): object
{
    return (object) ['display_name' => 'Test Owner'];
}

require dirname(__DIR__) . '/includes/class-invoice-presenter.php';
require dirname(__DIR__) . '/includes/class-pdf.php';
require dirname(__DIR__) . '/includes/class-reminders.php';
require dirname(__DIR__) . '/includes/class-ai.php';
require dirname(__DIR__) . '/includes/class-app-shell.php';

$failures = [];
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (! $condition) {
        $failures[] = $message;
    }
};

$pdf = new PDF_Service();
$entries = [];
for ($index = 1; $index <= 120; $index++) {
    $entries[] = [
        'entry_date' => '2026-08-' . str_pad((string) (($index % 28) + 1), 2, '0', STR_PAD_LEFT),
        'project_name' => 'Project ' . $index,
        'worker_name' => 'Owner',
        'duration_minutes' => 60,
        'billable_amount' => 100,
        'description' => 'Verification row ' . $index,
    ];
}
$bytes = $pdf->report(['name' => 'Test Organization', 'currency' => 'USD'], [
    'totals' => ['minutes' => 7200, 'billable_minutes' => 7200, 'billable_value' => 12000],
    'entries' => $entries,
], '2026-08-01', '2026-08-31');
$assert(str_starts_with($bytes, '%PDF-1.4'), 'PDF output must have a PDF header.');
preg_match('/\/Count (\d+)/', $bytes, $pageMatch);
$assert((int) ($pageMatch[1] ?? 0) >= 3, 'A 120-entry report must span multiple pages.');
$assert(str_contains($bytes, 'Verification row 1'), 'The first report row must be retained.');
$assert(str_contains($bytes, 'Verification row 120'), 'The final report row must be retained.');

$invoiceItems = [];
for ($index = 1; $index <= 36; $index++) {
    $invoiceItems[] = [
        'id' => $index,
        'time_entry_id' => $index,
        'service_start' => '2026-08-' . str_pad((string) (($index % 28) + 1), 2, '0', STR_PAD_LEFT),
        'service_end' => '2026-08-' . str_pad((string) (($index % 28) + 1), 2, '0', STR_PAD_LEFT),
        'duration_minutes' => 90,
        'project_id' => 4,
        'project_name' => 'Example Project',
        'description' => 'Branded invoice verification line ' . $index,
        'quantity' => 1.5,
        'rate' => 100,
        'amount' => 150,
    ];
}
$invoiceGroups = Invoice_Presenter::groups($invoiceItems, '2026-08-01', '2026-08-28');
$invoiceBytes = $pdf->invoice(
    ['name' => 'Verification Company', 'address' => '123 Test Street', 'email' => 'billing@example.com', 'currency' => 'USD', '_logo_image' => ['data' => "\xFF\xD8\xFF\xD9", 'width' => 2, 'height' => 2, 'components' => 3]],
    [
        'invoice_number' => 'INV-2026-0042', 'invoice_date' => '2026-08-17', 'due_date' => '2026-09-16',
        'customer_company' => 'Example Customer', 'customer_name' => '', 'billing_address' => '456 Client Avenue', 'customer_email' => 'client@example.com',
        'items' => $invoiceItems, 'presentation_groups' => $invoiceGroups, 'service_from' => '2026-08-01', 'service_to' => '2026-08-28',
        'total_minutes' => 3240, 'include_details' => true, 'subtotal' => 5400, 'tax' => 324, 'total' => 5724, 'notes' => 'Make checks payable to Verification Company.',
    ]
);
$assert(str_starts_with($invoiceBytes, '%PDF-1.4'), 'Invoice output must have a PDF header.');
$assert(str_contains($invoiceBytes, 'GigTally') && str_contains($invoiceBytes, 'BY REVV SCIENCES') && str_contains($invoiceBytes, 'Just say your hours.'), 'Invoice PDFs must carry the approved GigTally by Revv Sciences branding and tagline.');
$assert(str_contains($invoiceBytes, '/Subtype /Image') && str_contains($invoiceBytes, '/Logo Do'), 'Invoice PDFs must embed the selected personal or company image.');
$assert(str_contains($invoiceBytes, 'SERVICE PERIOD') && str_contains($invoiceBytes, 'BILLING PERIOD') && str_contains($invoiceBytes, 'Total hours'), 'Invoice PDFs must show the authoritative billing period, service periods, and total hours.');
$assert(str_contains($invoiceBytes, 'Make checks payable to Verification Company.'), 'Invoice PDFs must retain the Draft payment instructions.');
$assert(str_contains($invoiceBytes, 'DETAILED ACTIVITY') && str_contains($invoiceBytes, 'Aug 2, 2026'), 'The optional detailed activity appendix must retain exact work dates.');
preg_match('/\/Count (\d+)/', $invoiceBytes, $invoicePageMatch);
$assert((int) ($invoicePageMatch[1] ?? 0) >= 3, 'A long branded invoice must paginate with continuation pages.');
$customInvoiceBytes = $pdf->invoice(
    ['name' => 'Verification Company', 'address' => '123 Test Street', 'email' => 'billing@example.com', 'currency' => 'USD', 'invoice_custom_branding' => true, 'invoice_brand_tagline' => 'Clear work. Clear billing.', '_logo_image' => ['data' => "\xFF\xD8\xFF\xD9", 'width' => 2, 'height' => 2, 'components' => 3]],
    [
        'invoice_number' => 'INV-2026-0043', 'invoice_date' => '2026-08-17', 'due_date' => '2026-09-16',
        'customer_company' => 'Example Customer', 'items' => [$invoiceItems[0]], 'service_from' => '2026-08-01', 'service_to' => '2026-08-28',
        'total_minutes' => 90, 'subtotal' => 150, 'tax' => 0, 'total' => 150,
    ]
);
$assert(str_contains($customInvoiceBytes, 'Verification Company') && str_contains($customInvoiceBytes, 'Clear work. Clear billing.'), 'Optional custom invoice branding must use the billing name and tagline.');
$assert(str_contains($customInvoiceBytes, 'Powered by GigTally') && ! str_contains($customInvoiceBytes, 'BY REVV SCIENCES'), 'Custom-branded invoices must retain subtle GigTally attribution without the default masthead.');

$weeklyItems = [
    ['id' => 1, 'time_entry_id' => 101, 'service_start' => '2026-08-17', 'service_end' => '2026-08-17', 'duration_minutes' => 15, 'project_id' => 9, 'project_name' => 'Renovation', 'description' => 'Texted the contractor about delivery timing', 'rate' => 20, 'amount' => 5],
    ['id' => 2, 'time_entry_id' => 102, 'service_start' => '2026-08-18', 'service_end' => '2026-08-18', 'duration_minutes' => 30, 'project_id' => 9, 'project_name' => 'Renovation', 'description' => 'Reviewed material quotes', 'rate' => 20, 'amount' => 10],
    ['id' => 3, 'time_entry_id' => 103, 'service_start' => '2026-08-21', 'service_end' => '2026-08-21', 'duration_minutes' => 20, 'project_id' => 9, 'project_name' => 'Renovation', 'description' => 'Coordinated site schedule', 'rate' => 20, 'amount' => 6.67],
];
$weeklyGroups = Invoice_Presenter::groups($weeklyItems);
$assert(count($weeklyGroups) === 1, 'Small entries for one project, rate, and week must consolidate into one invoice summary.');
$assert(($weeklyGroups[0]['service_start'] ?? '') === '2026-08-17' && ($weeklyGroups[0]['service_end'] ?? '') === '2026-08-23', 'Weekly summaries must use a Monday-through-Sunday service period.');
$assert((int) ($weeklyGroups[0]['duration_minutes'] ?? 0) === 65 && abs((float) ($weeklyGroups[0]['amount'] ?? 0) - 21.67) < 0.001, 'Weekly summaries must add exact stored minutes and amounts without re-rounding entries.');
$assert(str_contains((string) ($weeklyGroups[0]['summary'] ?? ''), 'communications') && str_contains((string) ($weeklyGroups[0]['summary'] ?? ''), 'quote'), 'Automatic weekly summaries must describe the actual categories of work.');
$rangeGroups = Invoice_Presenter::groups([['id' => 4, 'time_entry_id' => 104, 'service_start' => '2026-08-08', 'service_end' => '2026-08-08', 'duration_minutes' => 840, 'project_id' => 9, 'project_name' => 'Renovation', 'description' => 'Aug 8-19', 'rate' => 20, 'amount' => 280]]);
$assert(($rangeGroups[0]['service_start'] ?? '') === '2026-08-08' && ($rangeGroups[0]['service_end'] ?? '') === '2026-08-19', 'A clear multi-day phrase must become an explicit service period instead of an arbitrary invoice week.');
$assert(! empty($rangeGroups[0]['needs_context']), 'A date-only or generic description must be reviewed once before the invoice can be Sent.');
$edgeGroups = Invoice_Presenter::groups([['id' => 5, 'time_entry_id' => 105, 'service_start' => '2026-08-31', 'service_end' => '2026-08-31', 'duration_minutes' => 120, 'project_id' => 9, 'project_name' => 'Renovation', 'description' => 'Month-end project review', 'rate' => 20, 'amount' => 40]], '2026-08-01', '2026-08-31');
$assert(($edgeGroups[0]['service_start'] ?? '') === '2026-08-31' && ($edgeGroups[0]['service_end'] ?? '') === '2026-08-31', 'A weekly summary at month end must be clipped to the authoritative invoice period.');
$fixedGroups = Invoice_Presenter::groups([
    ['id' => 6, 'time_entry_id' => 106, 'service_start' => '2026-08-04', 'duration_minutes' => 90, 'project_id' => 12, 'project_name' => 'Fixed project', 'description' => 'Project planning', 'billing_type' => 'fixed', 'quantity' => 1, 'rate' => 200, 'amount' => 200],
    ['id' => 7, 'time_entry_id' => 107, 'service_start' => '2026-08-19', 'duration_minutes' => 45, 'project_id' => 12, 'project_name' => 'Fixed project', 'description' => 'Delivery coordination', 'billing_type' => 'fixed', 'quantity' => 0, 'rate' => 200, 'amount' => 0],
], '2026-08-01', '2026-08-31');
$assert(count($fixedGroups) === 1 && ($fixedGroups[0]['billing_type'] ?? '') === 'fixed', 'Fixed-price activity must consolidate into one project invoice line.');
$assert(abs((float) ($fixedGroups[0]['quantity'] ?? 0) - 1.0) < 0.001 && abs((float) ($fixedGroups[0]['amount'] ?? 0) - 200.0) < 0.001, 'A fixed-price project must invoice Qty 1 at the project price exactly once.');
$assert((int) ($fixedGroups[0]['duration_minutes'] ?? 0) === 135, 'A fixed-price invoice must retain the underlying tracked hours for review and detail.');
$fixedNoTimeGroups = Invoice_Presenter::groups([
    ['id' => 8, 'time_entry_id' => null, 'service_start' => '2026-10-01', 'service_end' => '2026-10-31', 'duration_minutes' => 0, 'project_id' => 13, 'project_name' => 'Set-price project', 'description' => 'Completed fixed-price service', 'billing_type' => 'fixed', 'quantity' => 1, 'rate' => 200, 'amount' => 200],
], '2026-10-01', '2026-10-31');
$assert(count($fixedNoTimeGroups) === 1 && (int) ($fixedNoTimeGroups[0]['duration_minutes'] ?? -1) === 0 && (float) ($fixedNoTimeGroups[0]['quantity'] ?? 0) === 1.0, 'A fixed-price invoice without time must retain zero tracked hours while billing Qty 1.');

$service = new Reminder_Service();
$method = new \ReflectionMethod($service, 'next_occurrence');
$method->setAccessible(true);
$zone = new \DateTimeZone('America/Detroit');
$occurrence = static fn (string $anchor, string $cadence, string $today): ?string => ($date = $method->invoke($service, $anchor, $cadence, new \DateTimeImmutable($today . ' 00:00:00', $zone))) ? $date->format('Y-m-d') : null;
$assert($occurrence('2024-01-31', 'monthly', '2024-02-01') === '2024-02-29', 'Monthly cadence must clamp January 31 to leap-day February.');
$assert($occurrence('2024-01-31', 'monthly', '2024-03-01') === '2024-03-31', 'Monthly cadence must return to the original anchor day after a clamp.');
$assert($occurrence('2026-08-03', 'weekly', '2026-08-04') === '2026-08-10', 'Weekly cadence must advance from its anchor.');
$assert($occurrence('2026-08-03', 'every_two_weeks', '2026-08-18') === '2026-08-31', 'Two-week cadence must advance in fourteen-day intervals.');
$assert($occurrence('2026-08-03', 'off', '2026-08-04') === null, 'Off cadence must not produce a reminder date.');

$ai = (new \ReflectionClass(AI_Service::class))->newInstanceWithoutConstructor();
$validate = new \ReflectionMethod(AI_Service::class, 'validate');
$validate->setAccessible(true);
$aiContext = [
    'today' => '2026-08-17',
    'projects' => [
        ['id' => 11, 'name' => 'Fulton', 'status' => 'active', 'rate' => 100],
        ['id' => 12, 'name' => 'Oakwood', 'status' => 'active', 'rate' => 125],
    ],
    'team' => [['user_id' => 7, 'name' => 'Test Owner', 'rate' => null]],
    'default_rate' => null,
];
$multi = $validate->invoke($ai, [
    'entries' => [
        ['project_id' => 11, 'user_id' => 7, 'entry_date' => '2026-08-17', 'duration_minutes' => 90, 'start_time' => null, 'end_time' => null, 'description' => 'Framing', 'billable' => true],
        ['project_id' => 12, 'user_id' => 7, 'entry_date' => '2026-08-17', 'duration_minutes' => 45, 'start_time' => null, 'end_time' => null, 'description' => 'Site review', 'billable' => true],
        ['project_id' => null, 'user_id' => 7, 'entry_date' => '2026-08-17', 'duration_minutes' => 0, 'start_time' => null, 'end_time' => null, 'description' => '', 'billable' => true],
    ],
    'confidence' => 0.94,
    'unresolved_fields' => [],
    'multiple_work_items' => true,
], $aiContext);
$assert(count($multi['entries']) === 2, 'Multi-item interpretation must retain each useful work item and discard a blank candidate.');
$assert($multi['multiple_work_items'] === true && $multi['parse_failed'] === false, 'Multi-item interpretation must be reviewable instead of rejected.');
$emptyInterpretation = $validate->invoke($ai, ['entries' => [], 'confidence' => 0.2, 'unresolved_fields' => [], 'multiple_work_items' => false], $aiContext);
$assert($emptyInterpretation['entries'] === [] && $emptyInterpretation['parse_failed'] === true, 'An empty interpretation must not manufacture a blank time entry.');

$root = dirname(__DIR__);
$app = file_get_contents($root . '/assets/app.js') ?: '';
$rest = file_get_contents($root . '/includes/class-rest-controller.php') ?: '';
$auth = file_get_contents($root . '/includes/class-auth.php') ?: '';
$reminders = file_get_contents($root . '/includes/class-reminders.php') ?: '';
$repository = file_get_contents($root . '/includes/class-repository.php') ?: '';
$system = file_get_contents($root . '/includes/class-system-settings.php') ?: '';
$aiSource = file_get_contents($root . '/includes/class-ai.php') ?: '';
$pdfSource = file_get_contents($root . '/includes/class-pdf.php') ?: '';
$activator = file_get_contents($root . '/includes/class-activator.php') ?: '';
$calendarSource = file_get_contents($root . '/includes/class-google-calendar.php') ?: '';
$assert(! str_contains($app, 'function TimerSheet'), 'The timer must not be present in the Version 1 UI.');
$assert(! str_contains($rest, '/email'), 'Invoice email must not be exposed as a Version 1 REST route.');
$assert(str_contains($app, 'indexedDB.open'), 'Offline audio must use IndexedDB.');
$assert(str_contains($app, 'organizationId') && str_contains($app, 'userId'), 'Offline audio must be bound to user and organization identity.');
$assert(str_contains($auth, '<span>Email address</span>') && ! str_contains($auth, '<span>Email or username</span>'), 'Branded login and recovery must be email-only.');
$assert(str_contains($reminders, "REQUEST_METHOD'] === 'POST'"), 'Reminder preference mutation must require POST.');
$assert(str_contains($reminders, 'TOKEN_DAYS = 30'), 'Reminder tokens must expire after 30 days.');
$assert(! str_contains($app, 'openai_api_key'), 'Tenant application JavaScript must not contain an OpenAI key field.');
$assert(! str_contains($repository, "get_option('gigtally_provider_settings'"), 'The repository must not read organization-level OpenAI keys.');
$assert(str_contains($system, "defined('GIGTALLY_OPENAI_API_KEY')") && str_contains($system, "getenv('OPENAI_API_KEY')"), 'The deployment credential must support server-controlled configuration.');
$assert(str_contains($system, "add_options_page('GigTally System'") && str_contains($system, "'manage_options'"), 'Only WordPress administrators may access OpenAI configuration.');
$assert(str_contains($system, 'count($keys) === 1') && str_contains($system, 'Multiple different account-level keys'), 'Legacy key migration must promote only one unique key and flag ambiguity.');
$assert(substr_count($app, "step: 'any'") >= 3 && ! str_contains($app, "min: '.02', max: '24', step: '.25'"), 'Hour inputs must accept normal decimals such as 1.5 without an offset step mismatch.');
$assert(str_contains($aiSource, "'maxItems' => 10") && str_contains($aiSource, 'Return one entry for each distinct work item'), 'Voice interpretation must authorize multiple work items in one recording.');
$assert(str_contains($rest, "'/time-entries/batch'") && str_contains($repository, "START TRANSACTION") && str_contains($repository, "ROLLBACK"), 'Multi-entry saving must use the atomic batch endpoint.');
$assert(str_contains($app, "'aria-label': `Remove entry") && str_contains($app, 'const remove = index'), 'Each generated work entry must expose a remove control during review.');
$assert(str_contains($app, 'No blank entry has been created.'), 'Failed interpretation must explain that no blank entry was created.');
$assert(str_contains($rest, "'/profile/photo'") && str_contains($rest, "'/settings/logo'") && substr_count($rest, "'DELETE'") >= 3, 'Personal photos and company logos must support upload and removal endpoints.');
$assert(str_contains($repository, "8 * MB_IN_BYTES") && str_contains($repository, "'image/jpeg', 'image/png', 'image/webp'") && str_contains($repository, 'wp_handle_upload'), 'Profile image storage must enforce size and image-type validation.');
$assert(str_contains($repository, 'function billing_organization') && str_contains($repository, "'combine_user_id'") && str_contains($repository, "'gigtally_profile_photo_id'") && str_contains($repository, "unset(\$snapshotOrganization['_logo_image'])"), 'Combined billing identity must stay bound to one personal profile without placing image bytes in the invoice snapshot JSON.');
$assert(str_contains($app, "capture: 'user'") && str_contains($app, 'PERSONAL PROFILE') && str_contains($app, 'COMPANY PROFILE') && str_contains($app, 'Use my personal profile for the company'), 'Settings must separate personal and company profiles and offer a selfie/combine flow.');
$shell = file_get_contents($root . '/includes/class-app-shell.php') ?: '';
$assert(str_contains($shell, "'gigtally' =>") && str_contains($shell, 'default => null') && ! str_contains($shell, 'HTTP_HOST'), 'The app must handle its own route on any hostname and leave other WordPress pages alone.');
$assert(! str_contains($auth, "'login_init'") && ! str_contains($auth, 'protect_admin'), 'WordPress login and administration must keep their normal behavior.');
$assert(str_contains($shell, "'gigtally/sw.js'") && str_contains($shell, 'key.startsWith(CACHE_PREFIX)') && ! str_contains($shell, 'Service-Worker-Allowed'), 'The PWA worker and cache cleanup must stay scoped to GigTally.');
$assert(str_contains($auth, "apple-touch-icon.png") && str_contains($auth, "gigtally/manifest.webmanifest") && str_contains($shell, "icon-512.png") && str_contains($shell, "'purpose' => 'maskable'"), 'Authenticated and logged-out screens must expose the branded install icon and PWA manifest.');
$assert(str_contains($activator, "DB_VERSION = '1.5.0'") && str_contains($activator, "'100_preflight_snapshot' => '1.0.0'") && str_contains($activator, "'210_expand_invoice_presentation' => '1.1.0'") && str_contains($activator, "'240_expand_invoice_periods' => '1.2.0'") && str_contains($activator, "'270_expand_work_suggestions' => '1.3.0'") && str_contains($activator, '300_add_suggestion_source_uniqueness') && str_contains($activator, '320_expand_project_billing'), 'The billing migration must preserve completed migration checksums and append project billing changes.');
$assert(str_contains($rest, "'/invoices/(?P<id>\\d+)/presentation'") && str_contains($rest, "'/invoices/(?P<id>\\d+)/groups/(?P<group_id>\\d+)'"), 'Draft invoice presentation and service-period summaries must have scoped update routes.');
$assert(str_contains($rest, "'/projects/(?P<id>\\d+)', 'DELETE'") && str_contains($repository, 'function delete_project') && str_contains($repository, 'ensure_unassigned_project') && str_contains($repository, "'reassigned_time_entries'"), 'Project deletion must move retained work to the protected Unassigned project while preserving invoice snapshots.');
$assert(str_contains($app, 'SwipeProjectCard') && str_contains($app, 'distance < -45') && str_contains($app, 'Historical invoices will keep their original wording.'), 'Project cards must expose guarded swipe-left Edit and Delete actions with clear reassignment wording.');
$assert(str_contains($repository, 'existingFixedInvoice') && str_contains($repository, "'time_entry_id' => null") && str_contains($app, 'Logged activity is optional.'), 'A fixed-price project must be invoiceable once without a fabricated time entry.');
$assert(str_contains($app, 'New project for customer') && str_contains($app, 'initialCustomerId'), 'A customer detail view must be able to start a pre-associated project.');
$assert(str_contains($rest, "'/time-entries/approve-period'") && str_contains($repository, 'function approve_time_period') && str_contains($app, 'Approve all ('), 'Managers must be able to approve all confirmed time in the selected report period.');
$assert(str_contains($app, 'weekly invoice summary') && str_contains($app, 'Include detailed activity') && str_contains($app, 'Total hours'), 'The invoice review must expose weekly summaries, exact totals, and optional detailed activity.');
$assert(str_contains($rest, "'/invoices/(?P<id>\\d+)/time-entries'") && str_contains($rest, "/return'") && str_contains($repository, 'function add_invoice_time') && str_contains($repository, 'function return_invoice_time'), 'Draft finalization must support adding missed work and returning attached work to Unbilled.');
$assert(str_contains($repository, 'refresh_invoice_from_time') && str_contains($repository, "'time_added'") && str_contains($repository, "'time_updated'") && str_contains($repository, "'time_returned'") && str_contains($repository, "'time_deleted'"), 'Every Draft time change must refresh lines, groups, totals, and append an invoice event transactionally.');
$assert(str_contains($app, 'Finalize hours') && str_contains($app, 'Add missed work') && str_contains($app, 'Save & refresh invoice') && str_contains($app, 'Return “'), 'The Draft invoice must be the final hours review workspace without prompt-based correction.');
$assert(str_contains($rest, "'/invoices/period-suggestion'") && str_contains($rest, "/period'") && str_contains($repository, 'function invoice_period_suggestion') && str_contains($repository, 'function update_invoice_period'), 'Invoice creation and Draft review must expose stored-period suggestions and editing.');
$assert(str_contains($app, 'Suggested next period:') && str_contains($app, 'Edit billing period') && str_contains($app, 'Billing period saved and summaries refreshed'), 'The invoice UI must remember, suggest, and edit authoritative billing periods.');
$assert(str_contains($app, "'X-WP-Nonce': cfg.nonce") && str_contains($app, 'navigator.share({ files: [file]') && str_contains($app, "'Share PDF'"), 'Invoice sharing must pass a PDF file through the native share interface.');
$assert(! preg_match('/invoices\/\$\{invoice\.id\}\/pdf`,\s*\{\s*_wpnonce/', $app), 'Invoice PDF links must not place the WordPress nonce in a shareable query string.');
$assert(str_contains($rest, 'Content-Disposition: attachment; filename="GigTally-') && str_contains($rest, 'Referrer-Policy: no-referrer'), 'Invoice PDF responses must download safely without referral leakage.');
$assert(str_contains($rest, "'/invoices/(?P<id>\\d+)/notes'") && str_contains($repository, 'function update_invoice_notes') && str_contains($repository, "invoice['status'] !== 'draft'"), 'Payment instructions must be editable only through an active Draft route.');
$assert(str_contains($repository, "'invoice_payment_instructions'") && str_contains($app, 'Default payment instructions') && str_contains($app, 'Payment instructions / invoice note') && str_contains($app, 'Edit payment instructions'), 'Company defaults and per-Draft payment instructions must be exposed in the invoice workflow.');
$assert(str_contains($repository, "'invoice_custom_branding'") && str_contains($repository, "'invoice_brand_tagline'") && str_contains($app, 'Use my branding on invoices') && str_contains($app, 'Powered by GigTally footer'), 'Company Settings must expose bounded optional invoice branding while retaining GigTally attribution.');
$assert(str_contains($rest, "'/work-suggestions'") && str_contains($rest, "/accept'") && str_contains($rest, "/dismiss'"), 'Work suggestions must expose scoped capture, acceptance, and dismissal routes.');
$assert(str_contains($repository, 'function accept_work_suggestion') && str_contains($repository, "'suggestion_id' => \$id") && str_contains($repository, "'confirmed_by'"), 'Suggestion acceptance must create a confirmed time entry with source and human-confirmation provenance.');
$assert(str_contains($activator, 'gigtally_work_suggestions') && str_contains($activator, "status NOT IN ('pending','accepted','dismissed')"), 'Work suggestions must use an additive table with validated review states.');
$assert(str_contains($app, 'A holding place—not billable time.') && str_contains($app, 'Save for later') && str_contains($app, 'Nothing is billable yet.') && str_contains($app, 'Accept as time'), 'The UI must make the suggestion review boundary explicit before time is created.');
$assert(str_contains($rest, "'/integrations/google-calendar'") && str_contains($rest, "/sync'") && str_contains($rest, "/disconnect'"), 'Google activity must expose scoped status, manual sync, and disconnect routes.');
$assert(str_contains($calendarSource, 'calendar.events.owned.readonly') && str_contains($calendarSource, 'gmail.metadata') && ! str_contains($calendarSource, 'gmail.readonly'), 'The pilot must request owned-Calendar and Gmail metadata-only access in one separately authorized connection.');
$assert(str_contains($calendarSource, 'aes-256-gcm') && str_contains($calendarSource, "wp_salt('auth')") && str_contains($calendarSource, 'refresh_token'), 'Google OAuth credentials must be encrypted with deployment secrets and support offline refresh.');
$assert(str_contains($calendarSource, "time() + 5 * MINUTE_IN_SECONDS, 'hourly'") && str_contains($calendarSource, "modify('-7 days')") && str_contains($calendarSource, "'labelIds' => 'SENT'") && str_contains($calendarSource, '7 * DAY_IN_SECONDS'), 'Google suggestions must support hourly checks with a bounded seven-day Calendar and Sent-mail lookback.');
$assert(str_contains($repository, "'source' => 'calendar'") && str_contains($repository, "'source_actor' => 'integration'") && str_contains($repository, 'function save_calendar_suggestion'), 'Calendar events must enter the integration-authored Work Suggestions boundary.');
$assert(str_contains($repository, "'calendar_id'") && str_contains($repository, "'event_start'") && str_contains($repository, "'event_end'") && ! str_contains($repository, "'attendees' =>"), 'Calendar suggestion storage must exclude attendee lists and event notes.');
$assert(str_contains($repository, 'function save_email_suggestion') && str_contains($repository, "'source' => 'email'") && str_contains($repository, "'thread_key'") && str_contains($repository, "'message_count'"), 'Sent-mail activity must enter the integration-authored Work Suggestions boundary with minimal thread metadata.');
$assert(str_contains($calendarSource, "'metadataHeaders' => 'Subject'") && str_contains($calendarSource, "in_array('SENT'") && ! str_contains($calendarSource, "'metadataHeaders' => 'To'") && ! str_contains($calendarSource, "['snippet']"), 'Gmail sync must request Sent-message subjects without bodies, snippets, or recipients.');
$assert(str_contains($calendarSource, 'min(60, 10 + max(0, $count - 1) * 5)') && str_contains($calendarSource, "'google_gmail:'") && str_contains($calendarSource, "'thread_key' => hash('sha256'"), 'Gmail suggestions must use the bounded editable estimate and hashed thread deduplication.');
$assert(str_contains($app, 'Activity access is separate from sign-in.') && str_contains($app, 'Connect Gmail & Calendar') && str_contains($app, 'never becomes billable until you accept it'), 'Settings must present Gmail and Calendar as one separate optional connection with an explicit review boundary.');
$assert(str_contains($auth, 'google_client_secret') && str_contains($auth, 'Google activity OAuth callback'), 'The administrator settings must accept the Google OAuth secret and display the exact callback URL.');

if ($failures) {
    fwrite(STDERR, "GigTally verification failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "GigTally verification passed.\n";
