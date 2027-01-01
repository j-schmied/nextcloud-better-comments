<?php

declare(strict_types=1);

namespace OCA\BetterComments\BackgroundJob;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Cache\IFileAccess;
use OCP\IDBConnection;

/**
 * Removes what belongs to deleted files, such as names of guests. There is no
 * event for it that also covers the files of deleted accounts.
 */
class Cleanup extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private IDBConnection $db,
		private IFileAccess $fileAccess,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		foreach (['better_comments_status', 'better_comments_done'] as $table) {
			$query = $this->db->getQueryBuilder();
			$result = $query->selectDistinct('file_id')->from($table)->executeQuery();
			$fileIds = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
			$result->closeCursor();
			// Databases limit the number of values in a query
			foreach (array_chunk($fileIds, 1000) as $chunk) {
				$gone = array_values(array_diff($chunk, array_keys($this->fileAccess->getByFileIds($chunk))));
				$query = $this->db->getQueryBuilder();
				$query->delete($table)
					->where($query->expr()->in('file_id', $query->createNamedParameter($gone, IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
			}
		}
	}
}
