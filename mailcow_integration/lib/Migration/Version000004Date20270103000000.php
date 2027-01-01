<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000004Date20270103000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $accounts = $schema->getTable('mailcow_accounts');
        $accounts->addColumn('failure_since', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $accounts->addColumn('alerted_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $accounts->addColumn('quota_mib', Types::INTEGER, ['notnull' => true, 'default' => 5120]);
        $accounts->addIndex(['failure_since', 'alerted_at'], 'mailcow_failures');
        $accounts->addUniqueIndex(['target', 'uid'], 'mailcow_target_uid');
        $table = $schema->createTable('mailcow_operations');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('account_id', Types::STRING, ['length' => 64, 'notnull' => true]);
        $table->addColumn('origin', Types::STRING, ['length' => 16, 'notnull' => true]);
        $table->addColumn('wanted', Types::SMALLINT, ['notnull' => true]);
        $table->addColumn('outcome', Types::STRING, ['length' => 24, 'notnull' => true]);
        $table->addColumn('reason', Types::STRING, ['length' => 32, 'notnull' => true]);
        $table->addColumn('attempted_at', Types::BIGINT, ['notnull' => true]);
        $table->addColumn('next_at', Types::BIGINT, ['notnull' => true]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['account_id', 'id'], 'mailcow_op_account');
        $table->addIndex(['attempted_at'], 'mailcow_op_date');
        return $schema;
    }
}
