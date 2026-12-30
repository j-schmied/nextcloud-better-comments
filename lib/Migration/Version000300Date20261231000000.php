<?php

declare(strict_types=1);

namespace OCA\BetterComments\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * One row per file that was approved or needs changes: the latest decision.
 */
class Version000300Date20261231000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('better_comments_status')) {
			return null;
		}
		$table = $schema->createTable('better_comments_status');
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('decision_id', Types::STRING, ['notnull' => true, 'length' => 32]);
		$table->addColumn('version', Types::STRING, ['notnull' => true, 'length' => 40]);
		$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 32]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
		$table->addColumn('guest', Types::STRING, ['notnull' => false, 'length' => 255]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['file_id'], 'better_comments_status_pk');
		return $schema;
	}
}
