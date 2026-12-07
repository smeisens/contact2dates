<?php
declare(strict_types=1);

// NEU (0.2.0) – zum Testen und für die Fehlersuche:
//   occ contact_to_dates:sync <uid>      einen Nutzer sofort abgleichen
//   occ contact_to_dates:sync --all      alle aktiven Nutzer
//   occ contact_to_dates:sync <uid> --status   nur Status anzeigen

namespace OCA\ContactToDates\Command;

use OCA\ContactToDates\Service\SafeLog;
use OCA\ContactToDates\Service\SettingsService;
use OCA\ContactToDates\Service\SyncService;
use OCP\IUser;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Sync extends Command {
	public function __construct(
		private SyncService $sync,
		private SettingsService $settings,
		private IUserManager $userManager,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('contact_to_dates:sync')
			->setDescription('Geburtstage & Jahrestage für Nutzer abgleichen')
			->addArgument('uid', InputArgument::OPTIONAL, 'Nutzer-ID')
			->addOption('all', null, InputOption::VALUE_NONE, 'alle aktiven Nutzer')
			->addOption('status', null, InputOption::VALUE_NONE, 'nur Status anzeigen');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uids = [];
		if ($input->getOption('all')) {
			$this->userManager->callForSeenUsers(function (IUser $u) use (&$uids): void {
				if ($this->settings->get($u->getUID())['enabled']) {
					$uids[] = $u->getUID();
				}
			});
		} elseif (is_string($uid = $input->getArgument('uid'))) {
			if (!$this->userManager->userExists($uid)) {
				$output->writeln('<error>Unbekannter Nutzer: ' . $uid . '</error>');
				return 1;
			}
			$uids[] = $uid;
		} else {
			$output->writeln('<error>Nutzer-ID oder --all angeben</error>');
			return 1;
		}

		$rc = 0;
		foreach ($uids as $uid) {
			try {
				$status = $input->getOption('status')
					? $this->settings->getStatus($uid)
					: $this->sync->syncUser($uid);
			} catch (\Throwable $e) {
				// 0.5.2: bei --all mit den übrigen Nutzern weitermachen
				// ohne Fehlertext: der kann vCard-Inhalte enthalten (wie SafeLog)
				$output->writeln('<error>' . $uid . ': ' . SafeLog::describe($e, 'sync') . ' – Details: ' . basename($e->getFile()) . ':' . $e->getLine() . '</error>');
				$rc = 1;
				continue;
			}
			if ($status === null) {
				$output->writeln($uid . ': gesperrt (läuft gerade) – Abgleich eingeplant');
				continue;
			}
			$output->writeln($uid . ': ' . json_encode($status, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
			if (($status['state'] ?? '') === 'partial') {
				$rc = 2;
			}
		}
		return $rc;
	}
}
