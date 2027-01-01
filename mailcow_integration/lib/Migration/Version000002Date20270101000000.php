<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000002Date20270101000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->createTable('mailcow_accounts');
        $table->addColumn('id', Types::STRING, ['length' => 64, 'notnull' => true]);
        $table->addColumn('target', Types::STRING, ['length' => 64, 'notnull' => true]);
        $table->addColumn('uid', Types::STRING, ['length' => 255, 'notnull' => true]);
        $table->addColumn('owner', Types::STRING, ['length' => 32, 'notnull' => true]);
        $table->addColumn('address', Types::STRING, ['length' => 254, 'notnull' => true]);
        $table->addColumn('mailbox_created', Types::STRING, ['length' => 64, 'notnull' => true, 'default' => '']);
        $table->addColumn('wanted', Types::SMALLINT, ['notnull' => true]);
        $table->addColumn('revision', Types::STRING, ['length' => 32, 'notnull' => true]);
        $table->addColumn('status', Types::STRING, ['length' => 24, 'notnull' => true]);
        $table->addColumn('due', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->addColumn('checked_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->addColumn('lease_until', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->addColumn('lease_token', Types::STRING, ['length' => 32, 'notnull' => true, 'default' => '']);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['due'], 'mailcow_due');
        return $schema;
    }
}
