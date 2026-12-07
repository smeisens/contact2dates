<?php
declare(strict_types=1);

// Aufräumschritt "install": nach dem (Wieder-)Aktivieren der App für alle
// Nutzer mit eingeschalteter App einen Abgleich einplanen, damit Kalender und
// Termine nicht erst beim nächtlichen Lauf zurückkommen (Gegenstück zu
// DeactivateAll). Bei einer Neuinstallation gibt es noch keine solchen Nutzer.

namespace OCA\ContactToDates\Migration;

use OCA\ContactToDates\Service\SettingsService;
use OCA\ContactToDates\Service\SyncService;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class QueueSyncAll implements IRepairStep {
	public function __construct(
		private SyncService $sync,
		private SettingsService $settings,
		private IUserManager $userManager,
	) {
	}

	public function getName(): string {
		return 'Contact2Dates: schedule synchronisation for users who enabled the app';
	}

	public function run(IOutput $output): void {
		$n = 0;
		$this->userManager->callForSeenUsers(function (IUser $user) use (&$n): void {
			if ($this->settings->get($user->getUID())['enabled']) {
				$this->sync->queueFullSync($user->getUID());
				$n++;
			}
		});
		$output->info("Contact2Dates: synchronisation scheduled for $n user(s)");
	}
}
