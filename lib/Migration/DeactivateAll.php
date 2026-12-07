<?php
declare(strict_types=1);

// Aufräumschritt "uninstall": Nextcloud ruft ihn beim Deaktivieren UND beim
// Entfernen der App auf (beide Wege laufen über AppManager::disableApp()).
// Ohne ihn bliebe bei allen Nutzern der eingebaute Geburtstagskalender dauerhaft
// aus, und der App-Kalender würde nicht mehr aktualisiert.
//
// Pro Nutzer, der die App benutzt (eingeschaltet oder eingebauten Kalender
// ausgeschaltet hat): wie Ausschalten durch den Nutzer. Einstellungen bleiben.

namespace OCA\ContactToDates\Migration;

use OCA\ContactToDates\AppInfo\Application;
use OCA\ContactToDates\Service\SafeLog;
use OCA\ContactToDates\Service\SettingsService;
use OCA\ContactToDates\Service\SyncService;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

class DeactivateAll implements IRepairStep {
	public function __construct(
		private SyncService $sync,
		private SettingsService $settings,
		private IUserManager $userManager,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	public function getName(): string {
		return 'Contact2Dates: remove generated events and restore the built-in birthday calendar';
	}

	public function run(IOutput $output): void {
		$done = 0;
		$failed = 0;
		$this->userManager->callForSeenUsers(function (IUser $user) use (&$done, &$failed): void {
			$uid = $user->getUID();
			try {
				$used = $this->config->getUserValue($uid, Application::APP_ID, 'builtin_prev', '') !== ''
					|| $this->settings->get($uid)['enabled'];
				if (!$used) {
					return;
				}
				$this->sync->deactivateUser($uid);
				$done++;
			} catch (\Throwable $e) {
				// ein Nutzer darf das Deaktivieren der App nie verhindern
				$failed++;
				$this->logger->warning('contact_to_dates: cleanup failed for a user', SafeLog::context($e, 'user'));
			}
		});
		$output->info("Contact2Dates: cleaned up for $done user(s)" . ($failed > 0 ? ", $failed failed (see log)" : ''));
	}
}
