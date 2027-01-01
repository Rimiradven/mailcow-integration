<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000003Date20270102000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $schema->getTable('mailcow_accounts')->addColumn('sso', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        return $schema;
    }
}
