<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000005Date20270104000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $accounts = $schema->getTable('mailcow_accounts');
        // Unknown usage is distinct from an empty mailbox or an unlimited quota.
        foreach (['used_bytes', 'limit_bytes'] as $name) {
            $accounts->addColumn($name, Types::BIGINT, ['notnull' => true, 'default' => -1]);
        }
        $accounts->addColumn('audit_issue', Types::STRING, ['length' => 24, 'notnull' => true, 'default' => 'ok']);
        return $schema;
    }
}
