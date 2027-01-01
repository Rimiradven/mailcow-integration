<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

final class MailboxReport {
    public const FILTERS = ['all', 'active', 'disabled', 'attention', 'missing', 'conflict', 'pending', 'sso', 'full'];
    public const SIZE = 25;

    public function __construct(private Accounts $accounts) {}

    public static function attention(array $row): bool {
        return $row['audit_issue'] !== 'ok' || (int)$row['due'] > 0
            || $row['status'] !== ((int)$row['wanted'] === Accounts::ACTIVE ? 'active' : 'disabled');
    }

    private function matches(array $row, string $filter): bool {
        return match ($filter) {
            'all' => true,
            'active' => in_array($row['status'], ['active', 'sso_mismatch'], true),
            'attention' => self::attention($row),
            'pending' => $row['status'] === 'pending' || (int)$row['due'] > 0,
            'sso' => (int)$row['sso'] === 1,
            'full' => (int)$row['limit_bytes'] > 0 && (int)$row['used_bytes'] >= 0.8 * (int)$row['limit_bytes'],
            default => $row['status'] === $filter,
        };
    }

    // One local pass. Never load an entire mailcow domain or retain all rows in PHP.
    public function read(int $page = 0, string $search = '', string $filter = 'all'): array {
        $summary = array_fill_keys(['total', 'active', 'disabled', 'attention', 'full', 'used', 'measured'], 0);
        $rows = [];
        $matches = 0;
        foreach ($this->accounts->reportRows() as $row) {
            ++$summary['total'];
            foreach (['active', 'disabled', 'attention', 'full'] as $name) {
                if ($this->matches($row, $name)) {
                    ++$summary[$name];
                }
            }
            if ((int)$row['used_bytes'] >= 0) {
                ++$summary['measured'];
                $summary['used'] += (int)$row['used_bytes'];
            }
            if (!$this->matches($row, $filter) || ($search !== ''
                && mb_stripos($row['address'], $search) === false && mb_stripos($row['uid'], $search) === false)) {
                continue;
            }
            if ($matches++ >= $page * self::SIZE && count($rows) < self::SIZE) {
                $rows[] = $row;
            }
        }
        return compact('summary', 'matches', 'rows');
    }
}
