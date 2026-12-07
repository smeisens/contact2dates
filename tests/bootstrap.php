<?php
declare(strict_types=1);

/*
 * Test-Umgebung OHNE Nextcloud: minimale Schnittstellen + In-Memory-Nachbauten
 * der benutzten Nextcloud-Klassen. Getestet werden die echten Klassen
 * SyncService, SyncPlan und SettingsService.
 *
 * NICHT hier getestet (braucht sabre/vobject + echten BirthdayService):
 * EventBuilder → wird durch FakeEventBuilder ersetzt; Test auf dem Server
 * (siehe TESTPLAN.md).
 */

// ─── Schnittstellen-Stubs (Signaturen wie in Nextcloud, auf das Nötigste reduziert) ─

namespace Psr\Log {
	interface LoggerInterface {
		public function warning($message, array $context = []);
		public function info($message, array $context = []);
		public function error($message, array $context = []);
	}
}

namespace OCP {
	interface IConfig {
		public function getSystemValue($key, $default = '');
		public function getUserValue($userId, $appName, $key, $default = '');
		public function setUserValue($userId, $appName, $key, $value);
		public function deleteUserValue($userId, $appName, $key);
	}
	interface IUser {
		public function getUID();
	}
	interface IGroup {
		public function getUsers();
	}
	interface IGroupManager {
		public function get($gid);
	}
	interface IUserManager {
		public function userExists($uid);
		public function callForSeenUsers(\Closure $callback);
	}
}

namespace OCP\Migration {
	interface IOutput {
		public function info($message);
		public function warning($message);
	}
	interface IRepairStep {
		public function getName();
		public function run(IOutput $output);
	}
}
namespace OCP\Config {
	interface IUserConfig {
		public function getValueString(string $userId, string $app, string $key, string $default = '', bool $lazy = false): string;
		public function setValueString(string $userId, string $app, string $key, string $value, bool $lazy = false): bool;
	}
}

namespace OCP\BackgroundJob {
	interface IJobList {
		public function add($job, $argument = null): void;
	}
}

namespace OCP\Lock {
	interface ILockingProvider {
		public const LOCK_SHARED = 1;
		public const LOCK_EXCLUSIVE = 2;
		public function acquireLock(string $path, int $type, ?string $readablePath = null): void;
		public function releaseLock(string $path, int $type): void;
	}
	class LockedException extends \Exception {
	}
}

namespace OCA\ContactToDates\AppInfo {
	// echte Application erbt von OCP\AppFramework\App – für Tests reichen die Konstanten
	class Application {
		public const APP_ID = 'contact_to_dates';
		public const CALENDAR_URI = 'contact_to_dates';
	}
}

// ─── Nachbauten der DAV-Klassen ─────────────────────────────────────────────

namespace OCA\DAV\CalDAV {
	class BirthdayService {
		public const BIRTHDAY_CALENDAR_URI = 'contact_birthdays';
		public array $synced = [];
		public function syncUser(string $user): void {
			$this->synced[] = $user;
		}
	}

	class CalDavBackend {
		public const CALENDAR_TYPE_CALENDAR = 0;
		public array $calendars = [];   // id => [id, uri, principaluri]
		public array $objects = [];     // calId => [uri => ics]
		public int $writes = 0;
		public bool $failCreateCalendar = false;
		public bool $failDelete = false;
		private int $nextId = 1;

		public function getCalendarByUri($principal, $uri) {
			foreach ($this->calendars as $c) {
				if ($c['principaluri'] === $principal && $c['uri'] === $uri) {
					return $c;
				}
			}
			return null;
		}
		public function createCalendar($principalUri, $calendarUri, array $properties) {
			if ($this->failCreateCalendar) {
				throw new \RuntimeException('DB down');
			}
			$id = $this->nextId++;
			$this->calendars[$id] = ['id' => $id, 'uri' => $calendarUri, 'principaluri' => $principalUri];
			$this->objects[$id] = [];
			return $id;
		}
		public function deleteCalendar($calendarId, bool $forceDeletePermanently = false) {
			if (!$forceDeletePermanently && isset($this->calendars[$calendarId])) {
				// wie Nextcloud: in den Papierkorb, Adresse bleibt belegt
				$this->calendars[$calendarId]['{http://nextcloud.com/ns}deleted-at'] = time();
				return;
			}
			unset($this->calendars[$calendarId], $this->objects[$calendarId]);
		}
		public function restoreCalendar(int $id): void {
			$this->calendars[$id]['{http://nextcloud.com/ns}deleted-at'] = null;
		}
		/** wie Nextcloud: Objekte im Papierkorb – unsichtbar für getCalendarObjects, Adresse belegt */
		public array $trash = [];
		public function getCalendarObject($calendarId, $objectUri, int $calendarType = self::CALENDAR_TYPE_CALENDAR) {
			$ics = $this->objects[$calendarId][$objectUri] ?? $this->trash[$calendarId][$objectUri] ?? null;
			return $ics === null ? null : ['uri' => $objectUri, 'calendardata' => $ics];
		}
		public function getCalendarObjects($calendarId, $calendarType = self::CALENDAR_TYPE_CALENDAR): array {
			$out = [];
			foreach ($this->objects[$calendarId] ?? [] as $uri => $ics) {
				$out[] = ['uri' => $uri, 'etag' => '"' . md5($ics) . '"'];
			}
			return $out;
		}
		/** Testhilfe: läuft vor jedem Anlegen (z. B. um einen parallelen Client zu simulieren) */
		public ?\Closure $beforeCreate = null;
		public function createCalendarObject($calendarId, $objectUri, $calendarData, $calendarType = self::CALENDAR_TYPE_CALENDAR) {
			if ($this->beforeCreate !== null) {
				($this->beforeCreate)($calendarId, $objectUri);
			}
			if (isset($this->trash[$calendarId][$objectUri])) {
				throw new \RuntimeException('Forbidden: URI belongs to a trashed object');
			}
			$uid = \OCA\ContactToDates\Service\SyncPlan::extractUid($calendarData);
			foreach ($this->objects[$calendarId] as $u => $ics) {
				if ($u === $objectUri || \OCA\ContactToDates\Service\SyncPlan::extractUid($ics) === $uid) {
					throw new \RuntimeException('UidConflict');   // wie OCA\DAV\Exception\UidConflict
				}
			}
			$this->objects[$calendarId][$objectUri] = $calendarData;
			$this->writes++;
		}
		public function updateCalendarObject($calendarId, $objectUri, $calendarData, $calendarType = self::CALENDAR_TYPE_CALENDAR) {
			$this->objects[$calendarId][$objectUri] = $calendarData;
			$this->writes++;
		}
		public function deleteCalendarObject($calendarId, $objectUri, $calendarType = self::CALENDAR_TYPE_CALENDAR, bool $forceDeletePermanently = false) {
			if ($this->failDelete) {
				throw new \RuntimeException('DB timeout');
			}
			if (!$forceDeletePermanently && isset($this->objects[$calendarId][$objectUri])) {
				$this->trash[$calendarId][$objectUri] = $this->objects[$calendarId][$objectUri];
			} else {
				unset($this->trash[$calendarId][$objectUri]);
			}
			unset($this->objects[$calendarId][$objectUri]);
			$this->writes++;
		}
		/** Hilfsfunktion für Tests */
		public function objectsOf(string $uid): array {
			$c = $this->getCalendarByUri('principals/users/' . $uid, 'contact_to_dates');
			return $c === null ? [] : $this->objects[$c['id']];
		}
	}
}

namespace OCA\DAV\CardDAV {
	class CardDavBackend {
		public array $books = [];    // id => [id, uri, principaluri, displayname]
		public array $shares = [];   // id => [principal, ...]
		public array $cards = [];    // id => [uri => data]
		public array $brokenBooks = [];

		public function addBook(int $id, string $owner, string $uri): void {
			$this->books[$id] = ['id' => $id, 'uri' => $uri, 'principaluri' => 'principals/users/' . $owner, '{DAV:}displayname' => $uri];
			$this->shares[$id] = [];
			$this->cards[$id] = [];
		}
		public function share(int $id, string $principal): void {
			$this->shares[$id][] = $principal;
		}
		public function unshare(int $id, string $principal): void {
			$this->shares[$id] = array_values(array_diff($this->shares[$id], [$principal]));
		}
		public function getAddressBookById(int $addressBookId): ?array {
			return $this->books[$addressBookId] ?? null;
		}
		public function getShares(int $addressBookId): array {
			return array_map(fn ($p) => [
				'href' => 'principal:' . $p,
				'{http://owncloud.org/ns}principal' => $p,
			], $this->shares[$addressBookId] ?? []);
		}
		public function getAddressBooksForUser($principalUri) {
			$out = [];
			foreach ($this->books as $id => $b) {
				if ($b['principaluri'] === $principalUri) {
					$out[] = $b;
				} elseif (in_array($principalUri, $this->shares[$id], true)) {
					// wie Nextcloud: geteilte Bücher haben beim Empfänger eine ANDERE URI
					$owner = substr($b['principaluri'], strlen('principals/users/'));
					$out[] = ['uri' => $b['uri'] . '_shared_by_' . $owner,
						'principaluri' => $principalUri,
						'{http://owncloud.org/ns}owner-principal' => $b['principaluri']] + $b;
				}
			}
			return $out;
		}
		public function getCards($addressbookId) {
			if (in_array($addressbookId, $this->brokenBooks, true)) {
				throw new \RuntimeException('read error');
			}
			$out = [];
			foreach ($this->cards[$addressbookId] ?? [] as $uri => $data) {
				$out[] = ['uri' => $uri, 'carddata' => $data];
			}
			return $out;
		}
	}
}

// ─── Fakes für OCP-Dienste ─────────────────────────────────────────────────

namespace Test {
	class Logger implements \Psr\Log\LoggerInterface {
		public array $lines = [];
		public function warning($m, array $c = []) { $this->lines[] = ['warning', $m, $c]; }
		public function info($m, array $c = []) { $this->lines[] = ['info', $m, $c]; }
		public function error($m, array $c = []) { $this->lines[] = ['error', $m, $c]; }
	}
	class Config implements \OCP\IConfig {
		public array $v = [];
		public array $system = [];
		public function getSystemValue($k, $d = '') { return $this->system[$k] ?? $d; }
		public function getUserValue($u, $a, $k, $d = '') { return $this->v["$u/$a/$k"] ?? $d; }
		public function setUserValue($u, $a, $k, $val) { $this->v["$u/$a/$k"] = $val; }
		public function deleteUserValue($u, $a, $k) { unset($this->v["$u/$a/$k"]); }
	}
	class UserConfig implements \OCP\Config\IUserConfig {
		public array $v = [];
		public function getValueString(string $u, string $a, string $k, string $d = '', bool $l = false): string { return $this->v["$u/$a/$k"] ?? $d; }
		public function setValueString(string $u, string $a, string $k, string $val, bool $l = false): bool { $this->v["$u/$a/$k"] = $val; return true; }
	}
	class JobList implements \OCP\BackgroundJob\IJobList {
		public array $jobs = [];
		public function add($job, $argument = null): void {
			$key = $job . json_encode($argument);
			$this->jobs[$key] = [$job, $argument];   // gleiche Argumente → kein Duplikat (wie NC)
		}
		public function uids(): array { return array_values(array_map(fn ($j) => $j[1]['uid'], $this->jobs)); }
		public function clear(): void { $this->jobs = []; }
	}
	class User implements \OCP\IUser {
		public function __construct(private string $uid) {}
		public function getUID() { return $this->uid; }
	}
	class Group implements \OCP\IGroup {
		public function __construct(private array $uids) {}
		public function getUsers() { return array_map(fn ($u) => new User($u), $this->uids); }
	}
	class GroupManager implements \OCP\IGroupManager {
		public array $groups = [];
		public function get($gid) { return isset($this->groups[$gid]) ? new Group($this->groups[$gid]) : null; }
	}
	class UserManager implements \OCP\IUserManager {
		public function __construct(public array $uids) {}
		public function userExists($uid) { return in_array($uid, $this->uids, true); }
		public function callForSeenUsers(\Closure $cb) { foreach ($this->uids as $u) { $cb(new User($u)); } }
	}
	class Locking implements \OCP\Lock\ILockingProvider {
		public array $held = [];
		public function acquireLock(string $path, int $type, ?string $readablePath = null): void {
			if (isset($this->held[$path])) {
				throw new \OCP\Lock\LockedException($path);
			}
			$this->held[$path] = true;
		}
		public function releaseLock(string $path, int $type): void { unset($this->held[$path]); }
	}
}

// Ersatz für EventBuilder (echter braucht sabre/vobject + BirthdayService).
// Testkarten: "UID:x;BDAY:1980-01-01;NAME:Max" – enthält sie FAIL, wirft build().
namespace OCA\ContactToDates\Service {
	class EventBuilder {
		public function build(string $cardData, array $settings, string $prefix): array {
			if (str_contains($cardData, 'FAIL')) {
				throw new \RuntimeException('broken vCard: ' . $cardData);   // Meldung MIT Kontaktdaten
			}
			parse_str(str_replace(';', '&', str_replace(':', '=', $cardData)), $f);
			$uid = $f['UID'] ?? ('contact_to_dates-' . $prefix);
			$out = [];
			if (!empty($settings['types']['BDAY']['enabled']) && isset($f['BDAY'])) {
				$out[$prefix . '.ics'] = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTART:{$f['BDAY']}\r\nSUMMARY:{$f['NAME']}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
			}
			return $out;
		}
	}
}

namespace {
	require __DIR__ . '/../lib/Service/SyncPlan.php';
	require __DIR__ . '/../lib/Service/SafeLog.php';
	require __DIR__ . '/../lib/Service/VCardUid.php';
	require __DIR__ . '/../lib/Service/TitleRenderer.php';
	require __DIR__ . '/../lib/Service/DateParts.php';
	require __DIR__ . '/../lib/Service/Defaults.php';
	require __DIR__ . '/../lib/Service/LabelMap.php';
	require __DIR__ . '/../lib/Service/DateMerge.php';
	require __DIR__ . '/../lib/Service/SettingsService.php';
	require __DIR__ . '/../lib/Service/SyncService.php';
	require __DIR__ . '/../lib/Migration/DeactivateAll.php';
	require __DIR__ . '/../lib/Migration/QueueSyncAll.php';
}
