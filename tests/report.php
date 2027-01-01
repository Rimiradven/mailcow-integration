<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

require __DIR__ . '/../mailcow_integration/lib/Service/MailboxReport.php';

// Standalone fixture, without Nextcloud or mailcow.
final class Accounts {
    public const ACTIVE = 1;

    public function reportRows(): \Generator {
        for ($i = 1; $i <= 55; ++$i) {
            yield [
                'uid' => $i === 52 ? 'Test_%' : 'user' . $i,
                'address' => sprintf('box%02d@example.org', $i),
                'status' => $i === 2 ? 'disabled' : 'active',
                'audit_issue' => $i === 3 ? 'quota_changed' : 'ok',
                'wanted' => $i === 2 ? 0 : self::ACTIVE,
                'sso' => $i % 2, 'due' => $i === 4 ? 1 : 0,
                'used_bytes' => match ($i) { 1 => -1, 2 => 100, 3 => 80, 4 => 79, default => 0 },
                'limit_bytes' => $i === 2 ? 0 : 100,
            ];
        }
    }
}

function check(bool $value, string $test): void {
    if (!$value) {
        throw new \RuntimeException($test);
    }
}

$report = new MailboxReport(new Accounts());
$last = $report->read(2, 'EXAMPLE.ORG');
check($last['matches'] === 55 && count($last['rows']) === 5 && $last['rows'][0]['uid'] === 'user51', 'last page');
check($last['summary'] === [
    'total' => 55, 'active' => 54, 'disabled' => 1, 'attention' => 2,
    'full' => 1, 'used' => 259, 'measured' => 54,
], 'totals, unknown usage, unlimited and threshold');
check($report->read(3)['rows'] === [], 'past last page');
check($report->read(0, 'tEST_%')['matches'] === 1, 'literal search');
check($report->read(0, 'BOX0', 'attention')['matches'] === 2, 'combined filter');
check($report->read(0, '', 'full')['rows'][0]['uid'] === 'user3', 'exact 80 percent');
$sso = $report->read(1, '', 'sso');
check(count($sso['rows']) === 3 && $sso['matches'] === 28 && $sso['summary'] === $last['summary'], 'filtered pagination');
echo "PASS report totals, search, thresholds and pagination\n";
