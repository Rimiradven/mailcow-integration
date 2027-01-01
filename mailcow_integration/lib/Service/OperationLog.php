<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IDBConnection;
use OCP\DB\QueryBuilder\IQueryBuilder;

final class OperationLog {
    private const TABLE = 'mailcow_operations';

    public function __construct(private IDBConnection $db) {}

    public function record(string $id, string $origin, int $wanted, string $status, string $reason, int $at, int $nextAt): void {
        $query = $this->db->getQueryBuilder();
        $query->insert(self::TABLE);
        foreach ([
            'account_id' => $id,
            'origin' => $origin,
            'wanted' => $wanted,
            'outcome' => $status,
            'reason' => $reason,
            'attempted_at' => $at,
            'next_at' => $nextAt,
        ] as $column => $value) {
            $type = is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR;
            $query->setValue($column, $query->createNamedParameter($value, $type));
        }
        $query->executeStatement();
    }

    public function recent(string $id): array {
        $query = $this->db->getQueryBuilder();
        $query->select('origin', 'wanted', 'outcome', 'reason', 'attempted_at', 'next_at')
            ->from(self::TABLE)
            ->where($query->expr()->eq('account_id', $query->createNamedParameter($id)))
            ->orderBy('id', 'DESC')->setMaxResults(10);
        return $query->executeQuery()->fetchAllAssociative();
    }

    public function prune(): void {
        $query = $this->db->getQueryBuilder();
        $query->delete(self::TABLE)
            ->where($query->expr()->lt('attempted_at', $query->createNamedParameter(time() - 30 * 86400)));
        $query->executeStatement();
    }
}
