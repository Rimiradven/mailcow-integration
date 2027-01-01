<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class Accounts {
    public const ACTIVE = 1;
    public const DISABLED = 0;
    public const RETIRED = -1;
    private const TABLE = 'mailcow_accounts';

    public function __construct(private IDBConnection $db) {}

    public function get(string $id): ?array {
        $query = $this->db->getQueryBuilder();
        $query->select('*')->from(self::TABLE)->where($query->expr()->eq('id', $query->createNamedParameter($id)));
        return $query->executeQuery()->fetchAssociative() ?: null;
    }

    public function forUser(string $uid, string $target): ?array {
        $query = $this->db->getQueryBuilder();
        $query->select('*')->from(self::TABLE)
            ->where($query->expr()->eq('uid', $query->createNamedParameter($uid)))
            ->andWhere($query->expr()->eq('target', $query->createNamedParameter($target)));
        return $query->executeQuery()->fetchAssociative() ?: null;
    }

    public function enroll(string $id, array $fields): bool {
        return $this->db->insertIgnoreConflict(self::TABLE, [
            'id' => $id,
            'wanted' => self::ACTIVE, 'revision' => bin2hex(random_bytes(16)), 'status' => 'pending', 'due' => time(),
            ...$fields,
        ]) === 1;
    }

    public function signal(array $account, int $wanted, ?string $lease = null): void {
        $fields = [
            'wanted' => $wanted, 'revision' => bin2hex(random_bytes(16)), 'status' => 'pending', 'due' => time(),
        ];
        if ($wanted !== (int)$account['wanted']) {
            $fields['failure_since'] = 0;
        }
        $query = $this->update($account['id'], $fields);
        $query->andWhere($query->expr()->neq('wanted', $query->createNamedParameter(self::RETIRED, IQueryBuilder::PARAM_INT)));
        if ($lease !== null) {
            $query->andWhere($query->expr()->eq('lease_token', $query->createNamedParameter($lease)))
                ->andWhere($query->expr()->eq('revision', $query->createNamedParameter($account['revision'])));
        }
        $query->executeStatement();
    }

    public function requestSso(string $id, bool $enable): bool {
        $query = $this->update($id, [
            'sso' => $enable ? 1 : -1, 'revision' => bin2hex(random_bytes(16)), 'status' => 'pending', 'due' => time(),
        ]);
        $query->andWhere($query->expr()->eq('wanted', $query->createNamedParameter(self::ACTIVE, IQueryBuilder::PARAM_INT)));
        return $query->executeStatement() === 1;
    }

    public function hasSso(): bool {
        $query = $this->db->getQueryBuilder();
        $expr = $query->expr();
        $query->select('id')->from(self::TABLE)
            ->where($expr->neq('sso', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($expr->neq('wanted', $query->createNamedParameter(self::RETIRED, IQueryBuilder::PARAM_INT)))
            ->andWhere($expr->orX(
                $expr->neq('mailbox_created', $query->createNamedParameter('')),
                $expr->gt('due', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
            ))
            ->setMaxResults(1);
        return $query->executeQuery()->fetchOne() !== false;
    }

    public function claim(string $id, string $token): bool {
        $query = $this->update($id, ['lease_until' => time() + 180, 'lease_token' => $token]);
        $query->andWhere($query->expr()->lte('lease_until', $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT)));
        return $query->executeStatement() === 1;
    }

    public function bind(string $id, string $token, string $created): bool {
        return $this->leasedUpdate($id, $token, ['mailbox_created' => $created])->executeStatement() === 1;
    }

    public function complete(array $account, string $token, string $status, int $at, int $nextAt, bool $restored): bool {
        $failed = !in_array($status, ['active', 'disabled', 'missing', 'pending'], true);
        $fields = [
            'status' => $status, 'checked_at' => $at, 'due' => $nextAt,
            'limit_bytes' => -1, 'used_bytes' => -1, 'audit_issue' => 'ok',
            'failure_since' => $failed ? ((int)$account['failure_since'] ?: $at) : 0,
        ];
        if ($restored) {
            $fields['sso'] = 0;
        }
        $query = $this->leasedUpdate($account['id'], $token, $fields);
        $query->andWhere($query->expr()->eq('revision', $query->createNamedParameter($account['revision'])));
        return $query->executeStatement() === 1;
    }

    public function release(string $id, string $token): void {
        $this->leasedUpdate($id, $token, ['lease_until' => 0, 'lease_token' => ''])->executeStatement();
    }

    public function queueRetry(array $account): bool {
        $now = time();
        $query = $this->update($account['id'], ['due' => $now]);
        $query->andWhere($query->expr()->eq('revision', $query->createNamedParameter($account['revision'])))
            ->andWhere($query->expr()->eq('checked_at', $query->createNamedParameter((int)$account['checked_at'])))
            ->andWhere($query->expr()->lte('lease_until', $query->createNamedParameter($now)));
        return $query->executeStatement() === 1;
    }

    public function needsAlert(int $before): array {
        $query = $this->db->getQueryBuilder();
        $query->select('id', 'address', 'failure_since')->from(self::TABLE)
            ->where($query->expr()->lte('wanted', $query->createNamedParameter(self::DISABLED)))
            ->andWhere($query->expr()->gt('failure_since', $query->createNamedParameter(0)))
            ->andWhere($query->expr()->lte('failure_since', $query->createNamedParameter($before)))
            ->andWhere($query->expr()->eq('alerted_at', $query->createNamedParameter(0)))
            ->orderBy('failure_since')->setMaxResults(25);
        return $query->executeQuery()->fetchAllAssociative();
    }

    public function resolvedAlerts(): array {
        $query = $this->db->getQueryBuilder();
        $query->select('id', 'failure_since')->from(self::TABLE)
            ->where($query->expr()->eq('failure_since', $query->createNamedParameter(0)))
            ->andWhere($query->expr()->gt('alerted_at', $query->createNamedParameter(0)))
            ->setMaxResults(25);
        return $query->executeQuery()->fetchAllAssociative();
    }

    public function setAlert(array $account, int $at): bool {
        $query = $this->update($account['id'], ['alerted_at' => $at]);
        $query->andWhere($query->expr()->eq('failure_since', $query->createNamedParameter((int)$account['failure_since'])));
        $expected = $at === 0 ? $query->expr()->gt('alerted_at', $query->createNamedParameter(0))
            : $query->expr()->eq('alerted_at', $query->createNamedParameter(0));
        $query->andWhere($expected);
        return $query->executeStatement() === 1;
    }

    public function recordObservation(string $id, string $revision, string $status, int $checkedAt, array $metrics): void {
        // A failed read must not disable personal settings for a previously active mailbox.
        $fields = in_array($status, ['api_error', 'target_changed'], true)
            ? ['audit_issue' => $status]
            : [
                'status' => $status, 'checked_at' => $checkedAt,
                'used_bytes' => $metrics['used'], 'limit_bytes' => $metrics['limit'], 'audit_issue' => $metrics['issue'],
            ];
        $query = $this->update($id, $fields);
        $query->andWhere($query->expr()->eq('revision', $query->createNamedParameter($revision)))
            ->andWhere($query->expr()->eq('due', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($query->expr()->lte('lease_until', $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT)));
        $query->executeStatement();
    }

    public function pending(): array {
        $query = $this->db->getQueryBuilder();
        $query->select('id')->from(self::TABLE)
            ->where($query->expr()->gt('due', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($query->expr()->lte('due', $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT)))
            ->andWhere($query->expr()->lte('lease_until', $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT)))
            ->orderBy('due')->setMaxResults(4);
        return array_column($query->executeQuery()->fetchAllAssociative(), 'id');
    }

    public function queueImportedDisable(array $account): void {
        $query = $this->update($account['id'], [
            'wanted' => self::DISABLED, 'revision' => bin2hex(random_bytes(16)), 'status' => 'pending', 'due' => time(),
        ]);
        $query->andWhere($query->expr()->eq('revision', $query->createNamedParameter($account['revision'])))
            ->andWhere($query->expr()->neq('wanted', $query->createNamedParameter(self::RETIRED, IQueryBuilder::PARAM_INT)))
            ->andWhere($query->expr()->orX(
                $query->expr()->eq('wanted', $query->createNamedParameter(self::ACTIVE, IQueryBuilder::PARAM_INT)),
                $query->expr()->eq('due', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
            ));
        $query->executeStatement();
    }

    public function saveQuota(array $account, string $token, int $mib, int $used): bool {
        $query = $this->leasedUpdate($account['id'], $token, [
            'quota_mib' => $mib, 'limit_bytes' => $mib * 1048576, 'used_bytes' => $used,
            'checked_at' => time(), 'revision' => bin2hex(random_bytes(16)), 'audit_issue' => 'ok',
        ]);
        $query->andWhere($query->expr()->eq('revision', $query->createNamedParameter($account['revision'])));
        return $query->executeStatement() === 1;
    }

    public function reportRows(): \Generator {
        $query = $this->db->getQueryBuilder();
        $query->select('id', 'address', 'uid', 'wanted', 'status', 'checked_at', 'sso', 'due',
            'used_bytes', 'limit_bytes', 'audit_issue', 'quota_mib')->from(self::TABLE)->orderBy('address');
        $cursor = $query->executeQuery();
        try {
            while ($row = $cursor->fetchAssociative()) {
                yield $row;
            }
        } finally {
            $cursor->closeCursor();
        }
    }

    public function checkIds(string $after): array {
        $query = $this->db->getQueryBuilder();
        $query->select('id')->from(self::TABLE)
            ->where($query->expr()->gt('id', $query->createNamedParameter($after)))
            ->orderBy('id')->setMaxResults(50);
        return array_column($query->executeQuery()->fetchAllAssociative(), 'id');
    }

    private function leasedUpdate(string $id, string $token, array $fields): IQueryBuilder {
        $query = $this->update($id, $fields);
        return $query->andWhere($query->expr()->eq('lease_token', $query->createNamedParameter($token)));
    }

    private function update(string $id, array $fields): IQueryBuilder {
        $query = $this->db->getQueryBuilder();
        $query->update(self::TABLE)->where($query->expr()->eq('id', $query->createNamedParameter($id)));
        foreach ($fields as $field => $value) {
            $type = is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR;
            $query->set($field, $query->createNamedParameter($value, $type));
        }
        return $query;
    }
}
