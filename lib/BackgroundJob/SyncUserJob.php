<?php
declare(strict_types=1);

// NEU – einmaliger Voll-Abgleich nach Einstellungsänderung.
// Basisklasse QueuedJob ist VORHANDEN; läuft über cron.php.

namespace OCA\ContactToDates\BackgroundJob;

use OCA\ContactToDates\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

class SyncUserJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private SyncService $sync,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		$uid = is_array($argument) ? ($argument['uid'] ?? null) : null;
		if (!is_string($uid) || $uid === '') {
			$this->logger->warning('contact_to_dates: SyncUserJob with invalid argument');
			return;
		}
		$this->sync->syncUser($uid);   // prüft selbst, ob es den Nutzer gibt; bei Sperre neu eingeplant
	}
}
