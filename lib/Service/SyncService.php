<?php
declare(strict_types=1);

// Kern der App. Benutzt VORHANDENE DAV-Backends, Logik ist NEU bzw. ADAPTIERT.
//
// 0.2.0:
//  - Fehler pro Karte isoliert; vorhandene Termine fehlerhafter Karten bleiben
//    erhalten (SyncPlan::compute mit $protected) und werden beim nächsten Lauf
//    erneut versucht.
//  - Sperre pro Nutzer (ILockingProvider). Ist sie belegt, wird ein Voll-Abgleich
//    eingeplant statt zu warten.
//  - Feste UID-Konfliktregel: kleinere Adressbuch-ID gewinnt.
//  - Strukturänderungen (Adressbuch gelöscht, Freigabe geändert, Kontakt
//    verschoben) → Voll-Abgleich der betroffenen Nutzer. Ein einziger Weg, der
//    Termine anlegt oder löscht, statt Sonderlogik pro Fall.
//  - Status pro Nutzer.

namespace OCA\ContactToDates\Service;

use OCA\ContactToDates\AppInfo\Application;
use OCA\ContactToDates\BackgroundJob\SyncUserJob;
use OCA\DAV\CalDAV\BirthdayService;   // VORHANDEN – nur für Ein/Aus des eingebauten Kalenders
use OCA\DAV\CalDAV\CalDavBackend;     // VORHANDEN (intern)
use OCA\DAV\CardDAV\CardDavBackend;   // VORHANDEN (intern)
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;        // VORHANDEN (DB oder Redis; Sperren verfallen nach TTL)
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

class SyncService {
	public function __construct(
		private CalDavBackend $calDav,
		private CardDavBackend $cardDav,
		private BirthdayService $birthdayService,
		private SettingsService $settings,
		private EventBuilder $builder,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private IConfig $config,
		private ILockingProvider $locking,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
	}

	// ─── Live: eine Karte geändert ─────────────────────────────────────────

	public function onCardChanged(int $addressBookId, string $cardUri, string $cardData): void {
		$book = $this->cardDav->getAddressBookById($addressBookId);
		if ($book === null) {
			return;
		}
		$prefix = SyncPlan::prefix($addressBookId, $cardUri);

		foreach ($this->usersOf($book['principaluri'], $this->cardDav->getShares($addressBookId)) as $uid) {
			if (!$this->settings->isActiveFor($uid, $addressBookId)) {
				continue;
			}
			$this->withLock($uid, function () use ($uid, $cardData, $prefix): void {
				try {
					$wanted = $this->builder->build($cardData, $this->settingsWithLang($uid), $prefix);
				} catch (\Throwable $e) {
					// Karte nicht verarbeitbar → vorhandene Termine NICHT anfassen
					$this->logger->warning('contact_to_dates: card could not be processed', SafeLog::context($e, $prefix));
					// 0.2.1: Fehler auch im Status sichtbar machen
					$this->settings->setStatus($uid, [
						'state' => 'partial',
						'lastAttempt' => time(),
						'lastError' => SafeLog::describe($e, $prefix),
					]);
					return;
				}
				$failures = $this->apply($this->ensureCalendar($uid), $wanted, $prefix, []);
				if ($failures > 0) {
					// z. B. UID-Konflikt mit gleichem Kontakt aus anderem Adressbuch:
					// der Voll-Abgleich wendet die Regel "kleinere ID gewinnt" an
					$this->queueFullSync($uid);
				}
			});
		}
	}

	public function onCardDeleted(int $addressBookId, string $cardUri): void {
		$book = $this->cardDav->getAddressBookById($addressBookId);
		if ($book === null) {
			return;
		}
		$prefix = SyncPlan::prefix($addressBookId, $cardUri);

		foreach ($this->usersOf($book['principaluri'], $this->cardDav->getShares($addressBookId)) as $uid) {
			$this->withLock($uid, function () use ($uid, $prefix): void {
				$cal = $this->getOwnCalendar($uid);
				$failures = $cal !== null ? $this->apply((int)$cal['id'], [], $prefix, []) : 0;
				$s = $this->settings->get($uid);
				// Löschen fehlgeschlagen (0.2.1) → erneut versuchen.
				// Oder: War der gelöschte Kontakt "Gewinner" eines UID-Konflikts, soll
				// jetzt der andere erscheinen (nur bei ≥ 2 gewählten Adressbüchern).
				if ($s['enabled'] && ($failures > 0 || count($s['addressbooks']) > 1)) {
					$this->queueFullSync($uid);
				}
			});
		}
	}

	// ─── Strukturänderungen → Voll-Abgleich der Betroffenen ─────────────────

	/**
	 * @param int[]   $addressBookIds  betroffene Adressbücher (soweit bekannt)
	 * @param array[] $principalSources weitere Freigabelisten/Principals aus dem
	 *                                  Event (z. B. entzogene Freigaben, Shares
	 *                                  eines bereits gelöschten Buchs)
	 */
	public function onStructureChanged(array $addressBookIds, array $principalSources): void {
		$uids = [];
		foreach ($principalSources as $source) {
			array_push($uids, ...$this->usersOf(null, $source));
		}
		foreach ($addressBookIds as $id) {
			$book = $this->cardDav->getAddressBookById($id);
			if ($book !== null) {
				array_push($uids, ...$this->usersOf($book['principaluri'], $this->cardDav->getShares($id)));
			}
		}
		$uids = array_unique($uids);

		if ($uids === []) {
			// Event lieferte nichts Verwertbares → sicherheitshalber alle aktiven Nutzer
			$this->userManager->callForSeenUsers(function ($user) use (&$uids): void {
				$uids[] = $user->getUID();
			});
		}
		foreach ($uids as $uid) {
			if ($this->settings->get($uid)['enabled']) {
				$this->queueFullSync($uid);
			}
		}
	}

	// ─── Voll-Abgleich eines Nutzers ─────────────────────────────────────

	/** @return array|null Status, oder null wenn gesperrt (dann neu eingeplant) */
	public function syncUser(string $uid): ?array {
		if (!$this->userManager->userExists($uid)) {
			return null;
		}
		return $this->withLock($uid, function () use ($uid): array {
			$s = $this->settingsWithLang($uid);
			if (!$s['enabled']) {
				[$kept, $failures] = $this->disableForUser($uid);
				if ($failures > 0) {
					$this->queueFullSync($uid);                  // Löschen später erneut versuchen
				}
				return $this->settings->setStatus($uid, [
					'state' => 'disabled',
					'calendarKept' => $kept,
					'writeFailures' => $failures,
				]);
			}

			$this->switchBuiltinOff($uid);
			$calId = $this->ensureCalendar($uid);

			$books = array_filter(
				$this->cardDav->getAddressBooksForUser('principals/users/' . $uid),   // inkl. geteilter
				fn (array $b): bool => in_array((int)$b['id'], $s['addressbooks'], true),
			);
			usort($books, fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);   // Regel: kleinere ID gewinnt

			$wanted = [];
			$protected = [];
			$ok = 0;
			$failed = 0;
			$lastError = null;

			foreach ($books as $book) {
				$bookId = (int)$book['id'];
				try {
					$cards = $this->cardDav->getCards($bookId);
				} catch (\Throwable $e) {
					$protected[] = SyncPlan::bookPrefix($bookId);   // ganzes Buch schützen
					$failed++;
					$lastError = SafeLog::describe($e, 'addressbook ' . $bookId);
					$this->logger->warning('contact_to_dates: address book could not be read', SafeLog::context($e, 'addressbook ' . $bookId));
					continue;
				}
				foreach ($cards as $card) {
					$prefix = SyncPlan::prefix($bookId, $card['uri']);
					try {
						$wanted += $this->builder->build($card['carddata'], $s, $prefix);
						$ok++;
					} catch (\Throwable $e) {
						$protected[] = $prefix;                   // letzter guter Stand bleibt
						$failed++;
						$lastError = SafeLog::describe($e, $prefix);
						$this->logger->warning('contact_to_dates: card could not be processed', SafeLog::context($e, $prefix));
					}
				}
			}

			$deduped = SyncPlan::dedupeByUid($wanted);
			$writeFailures = $this->apply($calId, $deduped, '', $protected);

			$clean = ($failed === 0 && $writeFailures === 0);
			return $this->settings->setStatus($uid, [
				'state' => $clean ? 'ok' : 'partial',
				'lastAttempt' => time(),
				'lastSuccess' => $clean ? time() : null,   // null = alten Wert behalten
				'contactsOk' => $ok,
				'contactsFailed' => $failed,
				'writeFailures' => $writeFailures,
				'events' => count($deduped),             // gewünschte Termine nach UID-Bereinigung
				'lastError' => $lastError,
				'calendarKept' => false,
			]);
		});
	}

	/**
	 * Die App wird vom Admin deaktiviert (Aufräumschritt, siehe
	 * Migration\DeactivateAll): wie Ausschalten durch den Nutzer – App-Termine
	 * weg, leerer Kalender in den Papierkorb, eingebauter Geburtstagskalender
	 * zurück. Die Einstellungen bleiben, damit beim Wiederaktivieren alles wie
	 * vorher ist (Migration\QueueSyncAll plant dann den Abgleich ein).
	 */
	public function deactivateUser(string $uid): void {
		$this->withLock($uid, function () use ($uid): void {
			[$kept, $failures] = $this->disableForUser($uid);
			$this->settings->setStatus($uid, [
				'state' => 'disabled',
				'calendarKept' => $kept,
				'writeFailures' => $failures,
			]);
		});
	}

	// ─── Plan ausführen ────────────────────────────────────────────────

	/** @return int Anzahl fehlgeschlagener Schreibvorgänge */
	private function apply(int $calId, array $wanted, string $scope, array $protected): int {
		$existing = [];
		foreach ($this->calDav->getCalendarObjects($calId) as $obj) {
			$existing[$obj['uri']] = trim((string)$obj['etag'], '"');   // ETag = md5(ICS), am Server bestätigt (2. Lauf schreibt nichts)
		}
		$plan = SyncPlan::compute($existing, $wanted, $scope, $protected);

		$failures = 0;
		foreach ($plan['delete'] as $uri) {            // zuerst: macht UIDs frei
			try {
				$this->calDav->deleteCalendarObject($calId, $uri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
			} catch (\Throwable $e) {
				$failures++;
				$this->logger->warning('contact_to_dates: delete failed', SafeLog::context($e, $uri));
			}
		}
		foreach ($plan['update'] as $uri => $ics) {
			try {
				$this->calDav->updateCalendarObject($calId, $uri, $ics);
			} catch (\Throwable $e) {
				$failures++;
				$this->logger->warning('contact_to_dates: update failed', SafeLog::context($e, $uri));
			}
		}
		foreach ($plan['create'] as $uri => $ics) {
			try {
				$this->createObject($calId, $uri, $ics);
			} catch (\Throwable $e) {
				$failures++;
				$this->logger->warning('contact_to_dates: create failed', SafeLog::context($e, $uri));
			}
		}
		return $failures;
	}

	/**
	 * Anlegen mit Papierkorb-Fall: Hat der Nutzer einen App-Termin gelöscht, liegt
	 * er im Papierkorb. getCalendarObjects() zeigt ihn nicht, die Adresse ist aber
	 * belegt und createCalendarObject() wirft Forbidden – bei jedem Abgleich wieder.
	 * Nur wenn das Anlegen scheitert (keine Zusatzabfrage im Normalfall) und das
	 * Objekt NACHWEISLICH im Papierkorb liegt, wird es endgültig gelöscht und genau
	 * einmal erneut angelegt. "Im Papierkorb" heißt: getCalendarObject() findet es
	 * (sieht auch den Papierkorb), die Liste der sichtbaren Objekte enthält es aber
	 * nicht. 0.6.1: Diese zweite Prüfung schließt das Zeitfenster, in dem ein
	 * anderer Client zwischen dem Lesen der Liste und dem Anlegen ein sichtbares
	 * Objekt unter derselben Adresse anlegt – das wird nie gelöscht.
	 */
	private function createObject(int $calId, string $uri, string $ics): void {
		try {
			$this->calDav->createCalendarObject($calId, $uri, $ics);
		} catch (\Throwable $e) {
			if (!SyncPlan::isOwned($uri)
				|| $this->calDav->getCalendarObject($calId, $uri) === null
				|| $this->isVisible($calId, $uri)) {
				throw $e;                                         // kein Papierkorb-Fall: nichts löschen
			}
			$this->calDav->deleteCalendarObject($calId, $uri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
			$this->calDav->createCalendarObject($calId, $uri, $ics);
		}
	}

	/** Ist das Objekt sichtbar (nicht im Papierkorb)? getCalendarObjects() blendet den Papierkorb aus. */
	private function isVisible(int $calId, string $uri): bool {
		foreach ($this->calDav->getCalendarObjects($calId) as $obj) {
			if (($obj['uri'] ?? null) === $uri) {
				return true;
			}
		}
		return false;
	}

	// ─── Sperre ────────────────────────────────────────────────────────

	/**
	 * Führt $fn exklusiv pro Nutzer aus. Ist die Sperre belegt, wird ein
	 * Voll-Abgleich eingeplant (der läuft nach dem aktuellen und sieht den
	 * neuesten Stand). Die Sperre wird auch bei Exceptions freigegeben.
	 */
	private function withLock(string $uid, callable $fn): mixed {
		$path = 'contact_to_dates/sync/' . $uid;
		try {
			$this->locking->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE, 'contact_to_dates sync ' . $uid);
		} catch (LockedException) {
			$this->queueFullSync($uid);
			return null;
		}
		try {
			return $fn();
		} finally {
			$this->locking->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function settingsWithLang(string $uid): array {
		return $this->settings->get($uid) + ['_lang' => $this->settings->language($uid)];
	}

	public function queueFullSync(string $uid): void {
		$this->jobList->add(SyncUserJob::class, ['uid' => $uid]);   // gleiche Argumente → kein Duplikat
	}

	// ─── Kalender ─────────────────────────────────────────────────────

	/** Eigenschaft, unter der CalDavBackend den Papierkorb-Zeitpunkt liefert */
	private const DELETED_AT = '{http://nextcloud.com/ns}deleted-at';

	private function getOwnCalendar(string $uid): ?array {
		$principal = 'principals/users/' . $uid;
		$cal = $this->calDav->getCalendarByUri($principal, Application::CALENDAR_URI);
		// doppelte Absicherung: nur unser eigener Kalender dieses Nutzers
		if ($cal === null || ($cal['principaluri'] ?? null) !== $principal || ($cal['uri'] ?? null) !== Application::CALENDAR_URI) {
			return null;
		}
		return $cal;
	}

	private function ensureCalendar(string $uid): int {
		$cal = $this->getOwnCalendar($uid);
		// Hat der Nutzer den Kalender in der Kalender-App gelöscht, liegt er im
		// Papierkorb: getCalendarByUri() liefert ihn trotzdem (keine Prüfung auf
		// deleted_at), die Adresse bleibt belegt. Ohne diese Prüfung schriebe die App
		// unsichtbar in den Papierkorb. Solange die App an ist, wird er deshalb
		// wiederhergestellt (nichts geht verloren); entfernen = App ausschalten.
		if ($cal !== null && !empty($cal[self::DELETED_AT])) {
			$this->calDav->restoreCalendar((int)$cal['id']);
			$this->logger->info('contact_to_dates: calendar restored from trash bin');
			$cal = $this->getOwnCalendar($uid);
		}
		if ($cal === null) {
			try {
				// gleiche Eigenschaften wie BirthdayService::ensureCalendarExists()
				$this->calDav->createCalendar('principals/users/' . $uid, Application::CALENDAR_URI, [
					'{DAV:}displayname' => Defaults::calendarName($this->settings->language($uid)),
					'{http://apple.com/ns/ical/}calendar-color' => '#E9D859',
					'components' => 'VEVENT',
				]);
			} catch (\Throwable $e) {
				// evtl. hat ein paralleler Prozess ihn gerade angelegt → unten erneut lesen
				$this->logger->info('contact_to_dates: createCalendar failed, re-reading', SafeLog::context($e, Application::CALENDAR_URI));
			}
			$cal = $this->getOwnCalendar($uid);
		}
		if ($cal === null || !isset($cal['id']) || !empty($cal[self::DELETED_AT])) {
			throw new \RuntimeException('contact_to_dates: calendar could not be created or restored');
		}
		return (int)$cal['id'];
	}

	/** Eingebauten Geburtstagskalender NUR für diesen Nutzer aus, vorherigen Wert merken. */
	private function switchBuiltinOff(string $uid): void {
		if ($this->config->getUserValue($uid, Application::APP_ID, 'builtin_prev', '') !== '') {
			return;
		}
		$prev = $this->config->getUserValue($uid, 'dav', 'generateBirthdayCalendar', 'yes');
		$this->config->setUserValue($uid, Application::APP_ID, 'builtin_prev', $prev);
		$this->config->setUserValue($uid, 'dav', 'generateBirthdayCalendar', 'no');
		$principal = 'principals/users/' . $uid;
		$builtin = $this->calDav->getCalendarByUri($principal, BirthdayService::BIRTHDAY_CALENDAR_URI);
		if ($builtin !== null && ($builtin['principaluri'] ?? null) === $principal) {
			$this->calDav->deleteCalendar((int)$builtin['id'], true);
		}
	}

	/**
	 * App für Nutzer aus, vorherigen Zustand des eingebauten Kalenders wiederherstellen.
	 *
	 * 0.5.2: Gelöscht werden NUR die von der App erzeugten Termine (gleiche
	 * Eigentumsprüfung wie beim Abgleich). Der Kalender selbst wird nur gelöscht,
	 * wenn danach nichts mehr darin ist (in den Papierkorb, siehe unten; beim
	 * Wiedereinschalten holt ensureCalendar() ihn zurück). Händisch eingetragene Termine bleiben
	 * damit erhalten; beim Wiedereinschalten wird der Kalender weiterverwendet.
	 *
	 * @return array{0:bool,1:int}  [Kalender behalten?, fehlgeschlagene Löschungen]
	 */
	private function disableForUser(string $uid): array {
		$kept = false;
		$failures = 0;
		$cal = $this->getOwnCalendar($uid);
		if ($cal !== null) {
			$calId = (int)$cal['id'];
			$failures = $this->apply($calId, [], '', []);
			if ($failures === 0 && $this->calDav->getCalendarObjects($calId) === []) {
				// in den Papierkorb, nicht endgültig: getCalendarObjects() sieht keine
				// Termine im Papierkorb, darunter evtl. selbst eingetragene
				$this->calDav->deleteCalendar($calId, false);
			} else {
				$kept = true;                                    // eigene Einträge (oder Löschfehler)
			}
		}
		$prev = $this->config->getUserValue($uid, Application::APP_ID, 'builtin_prev', '');
		if ($prev === '') {
			return [$kept, $failures];
		}
		$this->config->deleteUserValue($uid, Application::APP_ID, 'builtin_prev');
		$this->config->setUserValue($uid, 'dav', 'generateBirthdayCalendar', $prev);
		if ($prev === 'yes') {
			$this->birthdayService->syncUser($uid);                    // VORHANDEN
		}
		return [$kept, $failures];
	}

	// ─── Betroffene Nutzer ───────────────────────────────────────────────

	/**
	 * Owner + Freigabe-Empfänger als User-IDs (Gruppen aufgelöst).
	 * ADAPTIERT nach BirthdayService::getAllAffectedPrincipals().
	 * Akzeptiert Share-Arrays (Schlüssel {http://owncloud.org/ns}principal oder
	 * href "principal:…") und reine Principal-Strings.
	 *
	 * @return string[]
	 */
	private function usersOf(?string $ownerPrincipal, array $shares): array {
		$principals = $ownerPrincipal !== null ? [$ownerPrincipal] : [];
		foreach ($shares as $share) {
			if (is_string($share)) {
				$principals[] = $share;
			} elseif (is_array($share)) {
				$principals[] = $share['{http://owncloud.org/ns}principal'] ?? ($share['href'] ?? '');
			}
		}
		$uids = [];
		foreach ($principals as $p) {
			$p = preg_replace('/^principal:/', '', (string)$p);
			if (str_starts_with($p, 'principals/users/')) {
				$uids[] = urldecode(substr($p, strlen('principals/users/')));
			} elseif (str_starts_with($p, 'principals/groups/')) {
				$group = $this->groupManager->get(urldecode(substr($p, strlen('principals/groups/'))));
				foreach ($group?->getUsers() ?? [] as $user) {     // gelöschte Gruppe → nichts
					$uids[] = $user->getUID();
				}
			}
		}
		return array_values(array_unique($uids));
	}

}
