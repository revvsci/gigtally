<?php

declare(strict_types=1);

namespace GigTally;

final class Invoice_Presenter
{
    /**
     * Build customer-facing service groups without changing the underlying time entries.
     *
     * @param array<int,array<string,mixed>> $items
     * @return array<int,array<string,mixed>>
     */
    public static function groups(array $items, ?string $periodStart = null, ?string $periodEnd = null): array
    {
        $periodStart = self::valid_date((string) $periodStart);
        $periodEnd = self::valid_date((string) $periodEnd);
        if ($periodStart !== null && $periodEnd !== null && $periodStart > $periodEnd) {
            throw new \InvalidArgumentException('The invoice period start must not be after its end.');
        }
        usort($items, static function (array $left, array $right): int {
            $leftKey = (string) ($left['service_start'] ?? $left['entry_date'] ?? '') . ':' . (int) ($left['id'] ?? 0);
            $rightKey = (string) ($right['service_start'] ?? $right['entry_date'] ?? '') . ':' . (int) ($right['id'] ?? 0);
            return $leftKey <=> $rightKey;
        });

        $groups = [];
        foreach ($items as $item) {
            $start = self::valid_date((string) ($item['service_start'] ?? $item['entry_date'] ?? ''));
            if ($start === null) {
                continue;
            }
            $end = self::valid_date((string) ($item['service_end'] ?? '')) ?? $start;
            $billingType = ($item['billing_type'] ?? 'hourly') === 'fixed' ? 'fixed' : 'hourly';
            $explicitPeriod = self::explicit_period((string) ($item['description'] ?? ''), $start);
            if ($explicitPeriod !== null) {
                [$start, $end] = $explicitPeriod;
            }

            $periodItem = $end !== $start;
            if ($billingType === 'fixed' && $periodStart !== null && $periodEnd !== null) {
                $start = $periodStart;
                $end = $periodEnd;
                $periodItem = true;
            } elseif (! $periodItem) {
                $date = new \DateTimeImmutable($start);
                $start = $date->modify('-' . ((int) $date->format('N') - 1) . ' days')->format('Y-m-d');
                $end = (new \DateTimeImmutable($start))->modify('+6 days')->format('Y-m-d');
            }
            if ($periodStart !== null && $start < $periodStart) {
                $start = $periodStart;
            }
            if ($periodEnd !== null && $end > $periodEnd) {
                $end = $periodEnd;
            }
            if ($start > $end) {
                continue;
            }

            $projectId = (int) ($item['project_id'] ?? 0);
            $projectName = trim((string) ($item['project_name'] ?? ''));
            $rate = round((float) ($item['rate'] ?? 0), 2);
            $periodIdentity = $billingType === 'fixed' ? 'fixed' : ($periodItem ? 'period:' . (int) ($item['time_entry_id'] ?? $item['id'] ?? 0) : 'week');
            $identity = implode('|', [$periodIdentity, $start, $end, $projectId, $projectName, $billingType, number_format($rate, 2, '.', '')]);
            $key = hash('sha256', $identity);

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'group_key' => $key,
                    'service_start' => $start,
                    'service_end' => $end,
                    'project_id' => $projectId ?: null,
                    'project_name' => $projectName,
                    'billing_type' => $billingType,
                    'rate' => $rate,
                    'duration_minutes' => 0,
                    'quantity' => 0.0,
                    'amount' => 0.0,
                    'summary' => '',
                    'summary_source' => 'automatic',
                    'needs_context' => false,
                    'entry_count' => 0,
                    'source_entry_ids' => [],
                    'item_ids' => [],
                    '_descriptions' => [],
                ];
            }

            $description = trim((string) ($item['description'] ?? ''));
            $minutes = (int) ($item['duration_minutes'] ?? 0);
            if ($minutes < 1 && $billingType !== 'fixed') {
                $minutes = max(1, (int) round((float) ($item['quantity'] ?? 0) * 60));
            }
            $groups[$key]['duration_minutes'] += $minutes;
            $groups[$key]['quantity'] += (float) ($item['quantity'] ?? ($minutes / 60));
            $groups[$key]['amount'] += (float) ($item['amount'] ?? 0);
            $groups[$key]['entry_count']++;
            $groups[$key]['needs_context'] = $groups[$key]['needs_context'] || self::needs_context($description);
            $groups[$key]['source_entry_ids'][] = (int) ($item['time_entry_id'] ?? 0);
            $groups[$key]['item_ids'][] = (int) ($item['id'] ?? 0);
            if ($description !== '') {
                $groups[$key]['_descriptions'][] = $description;
            }
        }

        $result = [];
        foreach ($groups as $group) {
            $group['amount'] = round((float) $group['amount'], 2);
            $group['quantity'] = round((float) $group['quantity'], 2);
            $group['source_entry_ids'] = array_values(array_filter(array_unique(array_map('intval', $group['source_entry_ids']))));
            $group['item_ids'] = array_values(array_filter(array_unique(array_map('intval', $group['item_ids']))));
            $group['summary'] = self::automatic_summary((array) $group['_descriptions']);
            unset($group['_descriptions']);
            $result[] = $group;
        }

        usort($result, static fn (array $left, array $right): int => (
            (string) $left['service_start'] . ':' . (string) $left['project_name'] . ':' . number_format((float) $left['rate'], 2, '.', '')
        ) <=> (
            (string) $right['service_start'] . ':' . (string) $right['project_name'] . ':' . number_format((float) $right['rate'], 2, '.', '')
        ));
        return $result;
    }

    public static function needs_context(string $description): bool
    {
        $value = strtolower(trim((string) preg_replace('/\s+/', ' ', $description)));
        if ($value === '') {
            return true;
        }
        if (preg_match('/^(work(?: on .+)?|work session|miscellaneous(?: tasks?)?|general(?: project)? work|general tasks?|various tasks?|project work|admin(?:istration)?|time)[.!]?$/i', $value)) {
            return true;
        }
        return (bool) preg_match('/^(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\s+\d{1,2}\s*(?:-|to|through)\s*(?:(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\s+)?\d{1,2}(?:,?\s+\d{4})?$/i', $value);
    }

    /** @return array{0:string,1:string}|null */
    private static function explicit_period(string $description, string $fallbackDate): ?array
    {
        $months = '(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';
        if (! preg_match('/\b' . $months . '\s+(\d{1,2})\s*(?:-|to|through)\s*(?:' . $months . '\s+)?(\d{1,2})(?:,?\s+(\d{4}))?\b/i', $description, $match)) {
            return null;
        }
        $fallback = new \DateTimeImmutable($fallbackDate);
        $startMonth = self::month_number((string) $match[1]);
        $startDay = (int) $match[2];
        $endMonth = ! empty($match[3]) ? self::month_number((string) $match[3]) : $startMonth;
        $endDay = (int) $match[4];
        $year = ! empty($match[5]) ? (int) $match[5] : (int) $fallback->format('Y');
        if (! checkdate($startMonth, $startDay, $year) || ! checkdate($endMonth, $endDay, $year)) {
            return null;
        }
        $start = sprintf('%04d-%02d-%02d', $year, $startMonth, $startDay);
        $end = sprintf('%04d-%02d-%02d', $year, $endMonth, $endDay);
        if ($end < $start) {
            $endYear = $year + 1;
            if (! checkdate($endMonth, $endDay, $endYear)) {
                return null;
            }
            $end = sprintf('%04d-%02d-%02d', $endYear, $endMonth, $endDay);
        }
        return [$start, $end];
    }

    /** @param array<int,string> $descriptions */
    private static function automatic_summary(array $descriptions): string
    {
        $meaningful = array_values(array_unique(array_filter(array_map(static function (string $description): string {
            $description = trim((string) preg_replace('/\s+/', ' ', $description));
            return self::needs_context($description) ? '' : rtrim($description, ". \t\n\r\0\x0B");
        }, $descriptions))));
        if (! $meaningful) {
            return 'General project work - add context before sending.';
        }

        $text = strtolower(implode(' ', $meaningful));
        $categories = [
            '/quote|estimate|bid/' => 'Vendor quote gathering',
            '/email|text|call|communicat|contact|follow.?up/' => 'Project communications and follow-up',
            '/schedule|planning|coordinate|coordination/' => 'Scheduling and project coordination',
            '/site visit|measure|inspection|walkthrough/' => 'Site review and field measurements',
            '/meeting|\bmeet\b/' => 'Project meetings and stakeholder coordination',
            '/deliver|material|drywall|supply/' => 'Material and delivery coordination',
            '/cleanup|cleaner/' => 'Property cleanup and site coordination',
            '/admin|document|report|budget/' => 'Project administration and documentation',
            '/review|research|requirement|design/' => 'Project review and planning',
        ];
        $phrases = [];
        foreach ($categories as $pattern => $phrase) {
            if (preg_match($pattern, $text)) {
                $phrases[] = $phrase;
            }
        }
        if ($phrases) {
            return self::join_phrases(array_slice($phrases, 0, 3)) . '.';
        }
        $fallback = array_slice($meaningful, 0, 3);
        return ucfirst(self::join_phrases($fallback)) . '.';
    }

    /** @param array<int,string> $phrases */
    private static function join_phrases(array $phrases): string
    {
        if (count($phrases) < 2) {
            return (string) ($phrases[0] ?? '');
        }
        $last = array_pop($phrases);
        return implode(', ', $phrases) . ' and ' . $last;
    }

    private static function valid_date(string $value): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    private static function month_number(string $month): int
    {
        $date = \DateTimeImmutable::createFromFormat('!M', substr($month, 0, 3));
        return $date ? (int) $date->format('n') : 0;
    }
}
