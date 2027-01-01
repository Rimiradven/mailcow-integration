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

    public function enroll(string $id, array $fields): bool {
        return $this->db->insertIgnoreConflict(self::TABLE, [
            'id' => $id,
            'wanted' => self::ACTIVE, 'revision' => bin2hex(random_bytes(16)), 'status' => 'pending', 'due' => time(),
            ...$fields,
        ]) === 1;
    }

    public function signal(array $account, int $wanted): void {
        $query = $this->update($account['id'], [
            'wanted' => $wanted, 'revision' => bin2hex(random_bytes(16)), 'status' => 'pending', 'due' => time(),
        ]);
        $query->andWhere($query->expr()->neq('wanted', $query->createNamedParameter(self::RETIRED, IQueryBuilder::PARAM_INT)));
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

    public function complete(string $id, string $token, string $revision, string $status, bool $retry, bool $restored): bool {
        $fields = [
            'status' => $status, 'checked_at' => time(), 'due' => $retry ? time() + 60 : 0,
        ];
        if ($restored) {
            $fields['sso'] = 0;
        }
        $query = $this->leasedUpdate($id, $token, $fields);
        $query->andWhere($query->expr()->eq('revision', $query->createNamedParameter($revision)));
        return $query->executeStatement() === 1;
    }

    public function release(string $id, string $token): void {
        $this->leasedUpdate($id, $token, ['lease_until' => 0, 'lease_token' => ''])->executeStatement();
    }

    public function recordObservation(string $id, string $revision, string $status, int $checkedAt): void {
        $query = $this->update($id, ['status' => $status, 'checked_at' => $checkedAt]);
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
            'revision' => bin2hex(random_bytes(16)), 'status' => 'pending', 'due' => time(),
        ]);
        $query->andWhere($query->expr()->eq('revision', $query->createNamedParameter($account['revision'])))
            ->andWhere($query->expr()->eq('wanted', $query->createNamedParameter(self::DISABLED, IQueryBuilder::PARAM_INT)))
            ->andWhere($query->expr()->eq('due', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        $query->executeStatement();
    }

    public function page(int $page, int $size = 25): array {
        $query = $this->db->getQueryBuilder();
        $query->select('id', 'address', 'wanted', 'status', 'checked_at', 'sso')->from(self::TABLE)
            ->orderBy('address')->setFirstResult($page * $size)->setMaxResults($size + 1);
        return $query->executeQuery()->fetchAllAssociative();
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
