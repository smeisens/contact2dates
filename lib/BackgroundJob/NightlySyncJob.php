<?php
declare(strict_types=1);

// NEU – Sicherheitsnetz: einmal täglich alle aktiven Nutzer neu abgleichen
// (falls ein Event verpasst wurde, z. B. bei DB-Ausfall wie am 02.12.).
// Basisklasse TimedJob ist VORHANDEN.

namespace OCA\ContactToDates\BackgroundJob;

use OCA\ContactToDates\Service\SafeLog;
use OCA\ContactToDates\Service\SettingsService;
use OCA\ContactToDates\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class NightlySyncJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private SyncService $sync,
		private SettingsService $settings,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);   // darf nachts laufen
	}

	protected function run($argument): void {
		$this->userManager->callForSeenUsers(function (IUser $user): void {
			// 0.5.2: Fehler bei einem Nutzer darf die übrigen nicht aufhalten
			try {
				if ($this->settings->get($user->getUID())['enabled']) {
					$this->sync->syncUser($user->getUID());
				}
			} catch (\Throwable $e) {
				$this->logger->warning('contact_to_dates: nightly sync failed for a user', SafeLog::context($e, 'user'));
			}
		});
	}
}
