<?php

declare(strict_types=1);

namespace OCA\BetterComments\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * One row per comment that is done. Not in the comment's metadata, because
 * Nextcloud notifies everyone mentioned in a comment again when it is saved.
 */
class Version000200Date20261230220000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('better_comments_done')) {
			return null;
		}
		$table = $schema->createTable('better_comments_done');
		$table->addColumn('comment_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['comment_id'], 'better_comments_done_pk');
		$table->addIndex(['file_id'], 'better_comments_done_file');
		return $schema;
	}
}
