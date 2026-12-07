<?php

declare(strict_types=1);

namespace GigTally;

final class PDF_Service
{
    public function invoice(array $organization, array $invoice): string
    {
        $currency = ($organization['currency'] ?? 'USD') === 'USD' ? '$' : (string) $organization['currency'] . ' ';
        $pages = [];
        $commands = $this->invoice_header($organization, $invoice, false);
        $y = 492.0;
        $rowIndex = 0;
        $groups = $this->invoice_groups($invoice);

        foreach ($groups as $group) {
            $descriptionLines = $this->wrap((string) ($group['summary'] ?? ''), 32, 5);
            if (! $descriptionLines) {
                $descriptionLines = ['Time and services'];
            }
            $rowHeight = max(48.0, 31.0 + count($descriptionLines) * 11.0);
            if ($y - $rowHeight < 142.0) {
                $pages[] = implode("\n", array_merge($commands, $this->invoice_footer($organization, count($pages) + 1)));
                $commands = $this->invoice_header($organization, $invoice, true);
                $y = 654.0;
                $rowIndex = 0;
            }

            if ($rowIndex % 2 === 0) {
                $commands[] = $this->rect(52, $y - $rowHeight, 508, $rowHeight, [0.973, 0.961, 0.929]);
            }
            $periodLines = $this->wrap($this->service_period((string) ($group['service_start'] ?? ''), (string) ($group['service_end'] ?? '')), 14, 2);
            $periodY = $y - 21.0;
            foreach ($periodLines as $line) {
                $commands[] = $this->text($line, 56, $periodY, 8, 'F2', [0.090, 0.220, 0.184]);
                $periodY -= 11.0;
            }
            $project = trim((string) ($group['project_name'] ?? ''));
            if ($project !== '') {
                $commands[] = $this->text($this->truncate($project, 32), 135, $y - 18, 7.5, 'F2', [0.914, 0.435, 0.318]);
            }
            $textY = $y - ($project !== '' ? 32.0 : 22.0);
            foreach ($descriptionLines as $line) {
                $commands[] = $this->text($line, 135, $textY, 8.5, 'F1', [0.090, 0.220, 0.184]);
                $textY -= 11.0;
            }
            $quantity = isset($group['quantity']) ? (float) $group['quantity'] : ((int) ($group['duration_minutes'] ?? 0) / 60);
            $commands[] = $this->right_text(number_format($quantity, 2), 412, $y - 22, 9, 'F1', [0.160, 0.270, 0.240]);
            $commands[] = $this->right_text($currency . number_format((float) ($group['rate'] ?? 0), 2), 486, $y - 22, 9, 'F1', [0.160, 0.270, 0.240]);
            $commands[] = $this->right_text($currency . number_format((float) ($group['amount'] ?? 0), 2), 556, $y - 22, 9, 'F2', [0.090, 0.220, 0.184]);
            $commands[] = $this->line(52, $y - $rowHeight, 560, $y - $rowHeight, 0.5, [0.870, 0.855, 0.815]);
            $y -= $rowHeight;
            $rowIndex++;
        }

        $summaryHeight = (float) ((float) ($invoice['tax'] ?? 0) > 0 ? 118 : 98);
        if ($y - $summaryHeight < 92.0) {
            $pages[] = implode("\n", array_merge($commands, $this->invoice_footer($organization, count($pages) + 1)));
            $commands = $this->invoice_header($organization, $invoice, true);
            $y = 654.0;
        }

        $summaryTop = $y - 24.0;
        $notes = $this->wrap((string) ($invoice['notes'] ?? ''), 47, 6);
        if ($notes) {
            $commands[] = $this->text('NOTES', 52, $summaryTop, 7, 'F2', [0.914, 0.435, 0.318]);
            $noteY = $summaryTop - 18;
            foreach ($notes as $line) {
                $commands[] = $this->text($line, 52, $noteY, 8.5, 'F1', [0.330, 0.410, 0.380]);
                $noteY -= 12;
            }
        }

        $commands[] = $this->rect(356, $summaryTop - $summaryHeight + 12, 204, $summaryHeight, [0.973, 0.961, 0.929]);
        $totalMinutes = isset($invoice['total_minutes']) ? (int) $invoice['total_minutes'] : array_sum(array_map(static fn (array $group): int => (int) ($group['duration_minutes'] ?? 0), $groups));
        $commands[] = $this->text('Total hours', 372, $summaryTop - 18, 9, 'F1', [0.330, 0.410, 0.380]);
        $commands[] = $this->right_text(number_format($totalMinutes / 60, 2), 544, $summaryTop - 18, 9, 'F2', [0.090, 0.220, 0.184]);
        $commands[] = $this->text('Subtotal', 372, $summaryTop - 38, 9, 'F1', [0.330, 0.410, 0.380]);
        $commands[] = $this->right_text($currency . number_format((float) ($invoice['subtotal'] ?? 0), 2), 544, $summaryTop - 38, 9, 'F2', [0.090, 0.220, 0.184]);
        $totalY = $summaryTop - 72;
        if ((float) ($invoice['tax'] ?? 0) > 0) {
            $commands[] = $this->text('Tax', 372, $summaryTop - 58, 9, 'F1', [0.330, 0.410, 0.380]);
            $commands[] = $this->right_text($currency . number_format((float) $invoice['tax'], 2), 544, $summaryTop - 58, 9, 'F2', [0.090, 0.220, 0.184]);
            $totalY = $summaryTop - 92;
        }
        $commands[] = $this->line(372, $totalY + 16, 544, $totalY + 16, 1.4, [0.914, 0.435, 0.318]);
        $commands[] = $this->text('TOTAL', 372, $totalY, 9, 'F2', [0.090, 0.220, 0.184]);
        $commands[] = $this->right_text($currency . number_format((float) ($invoice['total'] ?? 0), 2), 544, $totalY - 2, 15, 'F2', [0.090, 0.220, 0.184]);

        $pages[] = implode("\n", array_merge($commands, $this->invoice_footer($organization, count($pages) + 1)));
        if (! empty($invoice['include_details']) && ! empty($invoice['items'])) {
            $this->append_invoice_details($pages, $organization, $invoice);
        }
        return $this->styled_document($pages, $organization['_logo_image'] ?? null);
    }

    public function report(array $organization, array $report, string $from, string $to): string
    {
        $currency = ($organization['currency'] ?? 'USD') === 'USD' ? '$' : (string) $organization['currency'] . ' ';
        $lines = [
            ['TIME REPORT', 20, true],
            [(string) $organization['name'], 12, true],
            [$from . ' through ' . $to, 9, false],
            ['', 8, false],
            [sprintf('Total: %.2f hours    Billable: %.2f hours    Value: %s', $report['totals']['minutes'] / 60, $report['totals']['billable_minutes'] / 60, $currency . number_format((float) $report['totals']['billable_value'], 2)), 11, true],
            ['', 10, false],
            ['Date        Project                    Worker             Hours     Amount', 9, true],
            [str_repeat('-', 86), 8, false],
        ];
        foreach ($report['entries'] as $entry) {
            $lines[] = [sprintf('%-11s %-26s %-18s %6.2f   %10s', $entry['entry_date'], $this->truncate((string) $entry['project_name'], 26), $this->truncate((string) $entry['worker_name'], 18), $entry['duration_minutes'] / 60, $currency . number_format((float) $entry['billable_amount'], 2)), 8, false];
            if ($entry['description']) {
                $lines[] = ['  ' . $this->truncate((string) $entry['description'], 80), 8, false];
            }
        }
        return $this->document($lines);
    }

    /** @return array<int,array<string,mixed>> */
    private function invoice_groups(array $invoice): array
    {
        $groups = array_values(array_filter((array) ($invoice['presentation_groups'] ?? []), 'is_array'));
        if ($groups) {
            return $groups;
        }
        return array_map(static function (array $item) use ($invoice): array {
            $minutes = (int) ($item['duration_minutes'] ?? round((float) ($item['quantity'] ?? 0) * 60));
            return [
                'service_start' => $item['service_start'] ?? $invoice['invoice_date'] ?? '',
                'service_end' => $item['service_end'] ?? $item['service_start'] ?? $invoice['invoice_date'] ?? '',
                'project_name' => $item['project_name'] ?? $invoice['project_name'] ?? '',
                'summary' => $item['description'] ?? 'Time and services',
                'billing_type' => $item['billing_type'] ?? 'hourly',
                'duration_minutes' => $minutes,
                'quantity' => $item['quantity'] ?? ($minutes / 60),
                'rate' => $item['rate'] ?? 0,
                'amount' => $item['amount'] ?? 0,
            ];
        }, array_values(array_filter((array) ($invoice['items'] ?? []), 'is_array')));
    }

    private function append_invoice_details(array &$pages, array $organization, array $invoice): void
    {
        $commands = $this->invoice_header($organization, $invoice, true, true);
        $y = 654.0;
        $rowIndex = 0;
        foreach ((array) ($invoice['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $description = trim(implode(' - ', array_filter([
                (string) ($item['project_name'] ?? ''),
                (string) ($item['description'] ?? ''),
            ])));
            $lines = $this->wrap($description ?: 'Time and services', 63, 3);
            $rowHeight = max(34.0, 16.0 + count($lines) * 11.0);
            if ($y - $rowHeight < 80.0) {
                $pages[] = implode("\n", array_merge($commands, $this->invoice_footer($organization, count($pages) + 1)));
                $commands = $this->invoice_header($organization, $invoice, true, true);
                $y = 654.0;
                $rowIndex = 0;
            }
            if ($rowIndex % 2 === 0) {
                $commands[] = $this->rect(52, $y - $rowHeight, 508, $rowHeight, [0.973, 0.961, 0.929]);
            }
            $commands[] = $this->text($this->friendly_date((string) ($item['service_start'] ?? '')), 56, $y - 21, 8, 'F1', [0.090, 0.220, 0.184]);
            $lineY = $y - 20.0;
            foreach ($lines as $line) {
                $commands[] = $this->text($line, 135, $lineY, 8.5, 'F1', [0.090, 0.220, 0.184]);
                $lineY -= 11.0;
            }
            $minutes = (int) ($item['duration_minutes'] ?? round((float) ($item['quantity'] ?? 0) * 60));
            $commands[] = $this->right_text(number_format($minutes / 60, 2), 556, $y - 21, 9, 'F2', [0.090, 0.220, 0.184]);
            $commands[] = $this->line(52, $y - $rowHeight, 560, $y - $rowHeight, 0.5, [0.870, 0.855, 0.815]);
            $y -= $rowHeight;
            $rowIndex++;
        }
        $pages[] = implode("\n", array_merge($commands, $this->invoice_footer($organization, count($pages) + 1)));
    }

    private function friendly_date(string $value): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $date->format('M j, Y') : $value;
    }

    private function service_period(string $start, string $end): string
    {
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', $end ?: $start);
        if (! $first || ! $last) {
            return trim($start . ($end && $end !== $start ? ' - ' . $end : ''));
        }
        if ($first->format('Y-m-d') === $last->format('Y-m-d')) {
            return $first->format('M j, Y');
        }
        if ($first->format('Y-m') === $last->format('Y-m')) {
            return $first->format('M j') . '-' . $last->format('j, Y');
        }
        return $first->format('M j, Y') . ' - ' . $last->format('M j, Y');
    }

    private function invoice_header(array $organization, array $invoice, bool $continued, bool $details = false): array
    {
        $green = [0.090, 0.247, 0.208];
        $coral = [0.914, 0.435, 0.318];
        $muted = [0.330, 0.410, 0.380];
        $customBranding = ! empty($organization['invoice_custom_branding']);
        $hasLogo = ! empty($organization['_logo_image']['data']) && in_array((int) ($organization['_logo_image']['components'] ?? 3), [1, 3], true);
        $brandName = trim((string) ($organization['name'] ?? '')) ?: 'Your business';
        $brandTagline = trim((string) ($organization['invoice_brand_tagline'] ?? ''));
        $commands = [
            $this->rect(0, $continued ? 690 : 640, 612, $continued ? 102 : 152, [0.961, 0.945, 0.910]),
            $this->text($details ? 'DETAILED ACTIVITY' : ($continued ? 'INVOICE - CONTINUED' : 'INVOICE'), 430, $continued ? 750 : 744, 8, 'F2', $coral),
            $this->right_text($this->truncate((string) ($invoice['invoice_number'] ?? ''), 24), 560, $continued ? 727 : 720, 16, 'F2', $green),
        ];
        if ($customBranding) {
            $brandX = 52.0;
            if ($hasLogo) {
                $commands[] = $this->image_command('Logo', 52, $continued ? 710 : 696, 44, 56, $organization['_logo_image']);
                $brandX = 108.0;
            } else {
                $commands[] = $this->circle(72, $continued ? 742 : 724, 22, $green);
                $initial = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $brandName) ?: 'B', 0, 1));
                $commands[] = $this->text($initial, 65.5, $continued ? 734 : 716, 20, 'F3', [1, 1, 1]);
                $brandX = 104.0;
            }
            $commands[] = $this->text($this->truncate($brandName, 25), $brandX, $continued ? 741 : 732, 20, 'F3', $green);
            if ($brandTagline !== '') {
                $commands[] = $this->text($this->truncate($brandTagline, $hasLogo ? 43 : 46), $brandX, $continued ? 719 : 710, 9, 'F4', $coral);
            }
        } else {
            $commands[] = $this->circle(72, $continued ? 742 : 724, 22, $green);
            $commands[] = $this->text('S', 65.5, $continued ? 734 : 716, 20, 'F3', [1, 1, 1]);
            $commands[] = $this->text('GigTally', 104, $continued ? 747 : 738, 24, 'F3', $green);
            $commands[] = $this->text('BY REVV SCIENCES', 105, $continued ? 731 : 721, 7, 'F2', $muted);
            $commands[] = $this->text('Just say your hours.', 105, $continued ? 714 : 703, 9, 'F4', $coral);
        }

        if (! $continued) {
            $commands[] = $this->text('ISSUED', 430, 687, 7, 'F2', $muted);
            $commands[] = $this->text($this->friendly_date((string) ($invoice['invoice_date'] ?? '')), 430, 672, 9, 'F1', $green);
            $terms = strtoupper((string) ($invoice['payment_terms_label'] ?? ''));
            $commands[] = $this->text($this->truncate($terms === '' ? 'DUE' : 'DUE - ' . $terms, 18), 480, 687, 7, 'F2', $muted);
            $commands[] = $this->right_text($this->friendly_date((string) ($invoice['due_date'] ?? '')), 560, 672, 9, 'F1', $green);
            $commands[] = $this->text('BILLING PERIOD', 430, 650, 7, 'F2', $muted);
            $commands[] = $this->text($this->service_period((string) ($invoice['service_from'] ?? ''), (string) ($invoice['service_to'] ?? '')), 430, 637, 8, 'F1', $green);

            $commands[] = $this->text('FROM', 52, 612, 7, 'F2', $coral);
            $fromX = 52.0;
            $fromWidth = 43;
            if (! $customBranding && $hasLogo) {
                $commands[] = $this->image_command('Logo', 52, 544, 42, 48, $organization['_logo_image']);
                $fromX = 104.0;
                $fromWidth = 31;
            }
            $commands[] = $this->text($this->truncate((string) ($organization['name'] ?? 'Your business'), $fromWidth), $fromX, 592, 11, 'F2', $green);
            $fromLines = $this->wrap(trim(implode("\n", array_filter([
                (string) ($organization['address'] ?? ''),
                (string) ($organization['email'] ?? ''),
                (string) ($organization['phone'] ?? ''),
            ]))), $fromWidth, 4);
            $fromY = 576.0;
            foreach ($fromLines as $line) {
                $commands[] = $this->text($line, $fromX, $fromY, 8.5, 'F1', $muted);
                $fromY -= 12;
            }

            $commands[] = $this->text('BILL TO', 326, 612, 7, 'F2', $coral);
            $customer = (string) (($invoice['customer_company'] ?? '') ?: ($invoice['customer_name'] ?? 'Customer'));
            $commands[] = $this->text($this->truncate($customer, 35), 326, 592, 11, 'F2', $green);
            $billLines = $this->wrap(trim((string) ($invoice['billing_address'] ?? '') . "\n" . (string) ($invoice['customer_email'] ?? '')), 38, 4);
            $billY = 576.0;
            foreach ($billLines as $line) {
                $commands[] = $this->text($line, 326, $billY, 8.5, 'F1', $muted);
                $billY -= 12;
            }

            $tableY = 520.0;
        } else {
            $tableY = 682.0;
        }

        $commands[] = $this->rect(52, $tableY - 28, 508, 28, $green);
        if ($details) {
            $commands[] = $this->text('DATE', 56, $tableY - 18, 7.5, 'F2', [1, 1, 1]);
            $commands[] = $this->text('DETAILED ACTIVITY', 135, $tableY - 18, 7.5, 'F2', [1, 1, 1]);
            $commands[] = $this->right_text('HOURS', 556, $tableY - 18, 7.5, 'F2', [1, 1, 1]);
        } else {
            $commands[] = $this->text('SERVICE PERIOD', 56, $tableY - 18, 7.2, 'F2', [1, 1, 1]);
            $commands[] = $this->text('SUMMARY', 135, $tableY - 18, 7.5, 'F2', [1, 1, 1]);
            $commands[] = $this->right_text('QTY', 412, $tableY - 18, 7.5, 'F2', [1, 1, 1]);
            $commands[] = $this->right_text('RATE', 486, $tableY - 18, 7.5, 'F2', [1, 1, 1]);
            $commands[] = $this->text('AMOUNT', 510, $tableY - 18, 7.5, 'F2', [1, 1, 1]);
        }
        return $commands;
    }

    private function invoice_footer(array $organization, int $page): array
    {
        $brand = ! empty($organization['invoice_custom_branding'])
            ? 'Powered by GigTally | Just say your hours.'
            : 'GigTally by Revv Sciences | Just say your hours.';
        return [
            $this->line(52, 54, 560, 54, 0.7, [0.870, 0.855, 0.815]),
            $this->text($brand, 52, 35, 7.5, 'F1', [0.330, 0.410, 0.380]),
            $this->right_text('Page ' . $page, 560, 35, 7.5, 'F1', [0.330, 0.410, 0.380]),
        ];
    }

    private function text(string $value, float $x, float $y, float $size, string $font, array $color): string
    {
        return sprintf(
            'BT %.3F %.3F %.3F rg /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
            $color[0], $color[1], $color[2], $font, $size, $x, $y, $this->escape($value)
        );
    }

    private function right_text(string $value, float $right, float $y, float $size, string $font, array $color): string
    {
        $factor = in_array($font, ['F2', 'F3'], true) ? 0.56 : 0.51;
        $x = $right - strlen($this->escape($value)) * $size * $factor;
        return $this->text($value, $x, $y, $size, $font, $color);
    }

    private function rect(float $x, float $y, float $width, float $height, array $color): string
    {
        return sprintf('%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f', $color[0], $color[1], $color[2], $x, $y, $width, $height);
    }

    private function line(float $x1, float $y1, float $x2, float $y2, float $width, array $color): string
    {
        return sprintf('%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S', $color[0], $color[1], $color[2], $width, $x1, $y1, $x2, $y2);
    }

    private function circle(float $x, float $y, float $radius, array $color): string
    {
        $k = $radius * 0.5522847498;
        return sprintf(
            '%.3F %.3F %.3F rg %.2F %.2F m %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c f',
            $color[0], $color[1], $color[2],
            $x + $radius, $y,
            $x + $radius, $y + $k, $x + $k, $y + $radius, $x, $y + $radius,
            $x - $k, $y + $radius, $x - $radius, $y + $k, $x - $radius, $y,
            $x - $radius, $y - $k, $x - $k, $y - $radius, $x, $y - $radius,
            $x + $k, $y - $radius, $x + $radius, $y - $k, $x + $radius, $y
        );
    }

    private function wrap(string $value, int $limit, int $maximum = 0): array
    {
        $lines = [];
        foreach (preg_split('/\R/', trim($value)) ?: [] as $paragraph) {
            $paragraph = trim((string) preg_replace('/\s+/', ' ', $paragraph));
            if ($paragraph === '') {
                continue;
            }
            foreach (explode("\n", wordwrap($paragraph, $limit, "\n", true)) as $line) {
                $lines[] = $line;
            }
        }
        if ($maximum > 0 && count($lines) > $maximum) {
            $lines = array_slice($lines, 0, $maximum);
            $lines[$maximum - 1] = $this->truncate(rtrim($lines[$maximum - 1], '. ') . '...', $limit);
        }
        return $lines;
    }

    private function image_command(string $name, float $x, float $y, float $boxWidth, float $boxHeight, array $image): string
    {
        $width = max(1, (int) ($image['width'] ?? 1));
        $height = max(1, (int) ($image['height'] ?? 1));
        $scale = min($boxWidth / $width, $boxHeight / $height);
        $drawWidth = $width * $scale;
        $drawHeight = $height * $scale;
        $drawX = $x + ($boxWidth - $drawWidth) / 2;
        $drawY = $y + ($boxHeight - $drawHeight) / 2;
        return sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q', $drawWidth, $drawHeight, $drawX, $drawY, $name);
    }

    private function styled_document(array $pages, ?array $logoImage = null): string
    {
        $pageCount = count($pages);
        $fontRegularId = 3 + ($pageCount * 2);
        $fontBoldId = $fontRegularId + 1;
        $fontDisplayId = $fontRegularId + 2;
        $fontItalicId = $fontRegularId + 3;
        $hasLogo = is_array($logoImage) && ! empty($logoImage['data']) && ! empty($logoImage['width']) && ! empty($logoImage['height']) && in_array((int) ($logoImage['components'] ?? 3), [1, 3], true);
        $logoId = $fontItalicId + 1;
        $kids = [];
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => ''];
        foreach ($pages as $index => $stream) {
            $pageId = 3 + ($index * 2);
            $contentId = $pageId + 1;
            $kids[] = $pageId . ' 0 R';
            $xObjects = $hasLogo ? " /XObject << /Logo {$logoId} 0 R >>" : '';
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 {$fontRegularId} 0 R /F2 {$fontBoldId} 0 R /F3 {$fontDisplayId} 0 R /F4 {$fontItalicId} 0 R >>{$xObjects} >> /Contents {$contentId} 0 R >>";
            $objects[$contentId] = '<< /Length ' . strlen($stream) . ">>\nstream\n" . $stream . "\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pageCount . ' >>';
        $objects[$fontRegularId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[$fontBoldId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $objects[$fontDisplayId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Bold >>';
        $objects[$fontItalicId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique >>';
        if ($hasLogo) {
            $colorSpace = (int) ($logoImage['components'] ?? 3) === 1 ? '/DeviceGray' : '/DeviceRGB';
            $data = (string) $logoImage['data'];
            $objects[$logoId] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                (int) $logoImage['width'],
                (int) $logoImage['height'],
                $colorSpace,
                strlen($data),
                $data
            );
        }
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($id = 1; $id <= count($objects); $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
        return $pdf;
    }

    private function document(array $lines): string
    {
        $pages = [];
        $commands = ['BT', '/F1 10 Tf', '54 750 Td'];
        $y = 750;
        foreach ($lines as [$text, $size, $bold]) {
            $leading = max(12, (int) $size + 5);
            $parts = preg_split('/\R/', (string) $text) ?: [''];
            $required = $leading + max(0, count($parts) - 1) * 12;
            if ($y - $required < 55) {
                $commands[] = 'ET';
                $pages[] = implode("\n", $commands);
                $commands = ['BT', '/F1 10 Tf', '54 750 Td'];
                $y = 750;
            }
            $y -= $leading;
            $font = $bold ? 'F2' : 'F1';
            $commands[] = '/' . $font . ' ' . (int) $size . ' Tf';
            $commands[] = '0 -' . $leading . ' Td';
            if ($text !== '') {
                foreach ($parts as $index => $part) {
                    if ($index) {
                        $commands[] = '0 -12 Td';
                        $y -= 12;
                    }
                    $commands[] = '(' . $this->escape($part) . ') Tj';
                }
            }
        }
        $commands[] = 'ET';
        $pages[] = implode("\n", $commands);

        $pageCount = count($pages);
        $fontRegularId = 3 + ($pageCount * 2);
        $fontBoldId = $fontRegularId + 1;
        $kids = [];
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => ''];
        foreach ($pages as $index => $stream) {
            $pageId = 3 + ($index * 2);
            $contentId = $pageId + 1;
            $kids[] = $pageId . ' 0 R';
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 {$fontRegularId} 0 R /F2 {$fontBoldId} 0 R >> >> /Contents {$contentId} 0 R >>";
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pageCount . ' >>';
        $objects[$fontRegularId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[$fontBoldId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($id = 1; $id <= count($objects); $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
        return $pdf;
    }

    private function escape(string $text): string
    {
        $text = remove_accents(wp_strip_all_tags($text));
        $text = preg_replace('/[^\x20-\x7E]/', '', $text) ?? '';
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    private function truncate(string $text, int $length): string
    {
        return strlen($text) > $length ? substr($text, 0, max(1, $length - 3)) . '...' : $text;
    }
}
