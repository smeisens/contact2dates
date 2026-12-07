<?php
declare(strict_types=1);

// Einstellungen und Status pro Nutzer als JSON in IUserConfig (VORHANDEN, ab NC 31).
//
// 0.3.0: Schema pro Datumsart:
//   types[BDAY|ANNIVERSARY|DEATHDATE|X-ABDATE] = {enabled, mode, template}
//   mode: 'recurring' (ein wiederkehrender Termin) | 'yearly' (Einzeltermine je Jahr, mit Alter)
//   yearsAhead: wie viele Jahre Einzeltermine im Voraus (1–5)
// 0.4.0: labels[<etikett>] = {type, asTitle} – Zuordnung von iPhone-Etiketten
// zu Datumsarten (siehe LabelMap).
// 0.4.1: mergeExactDates – "Eigenes Datum" vom iPhone mit exakt gleichem
// Nextcloud-Datum zusammenführen (Standard: an).

namespace OCA\ContactToDates\Service;

use OCA\ContactToDates\AppInfo\Application;
use OCA\ContactToDates\BackgroundJob\SyncUserJob;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\IConfig;

class SettingsService {
	public const MODES = ['recurring', 'yearly'];
	public const ALLOWED_REMINDERS = [null, 'PT9H', '-PT15H', '-P6DT15H'];
	private const MAX_ADDRESSBOOKS = 500;
	private const DEFAULT_ENABLED = ['BDAY' => true, 'ANNIVERSARY' => true, 'DEATHDATE' => false, 'X-ABDATE' => true];

	private const STATUS_DEFAULTS = [
		'state' => 'never',            // never | ok | partial | disabled
		'lastAttempt' => null,
		'lastSuccess' => null,
		'contactsOk' => 0,
		'contactsFailed' => 0,
		'writeFailures' => 0,
		'events' => 0,
		'lastError' => null,
		'calendarKept' => false,       // 0.5.2: beim Ausschalten blieb der Kalender wegen eigener Einträge
	];

	public function __construct(
		private IUserConfig $userConfig,
		private IJobList $jobList,
		private IConfig $config,
	) {
	}

	/**
	 * Sprache für Standardvorlagen, Ordnungszahlen, Beispiel und Kalendername.
	 * Gleiche Reihenfolge wie Nextcloud bei der Oberfläche (0.3.1):
	 *   force_language → Nutzersprache → Server-Standardsprache → Englisch,
	 * jeweils nur, wenn die App diese Sprache kann. So passt der Inhalt zur
	 * Oberfläche, z. B. französischer Nutzer auf deutschem Server → Deutsch.
	 * (Die Browsersprache, die Nextcloud zusätzlich nutzt, ist in
	 * Hintergrundjobs nicht bekannt und bleibt daher außen vor.)
	 */
	public function language(string $uid): string {
		$force = $this->config->getSystemValue('force_language', false);
		$candidates = [
			is_string($force) ? $force : '',
			(string)$this->config->getUserValue($uid, 'core', 'lang', ''),
			(string)$this->config->getSystemValue('default_language', ''),
		];
		foreach ($candidates as $lang) {
			if (self::isSupported($lang)) {
				return $lang;
			}
		}
		return 'en';
	}

	/** Sprachen mit Übersetzung (l10n/) bzw. Englisch als Basis. */
	public static function isSupported(string $lang): bool {
		return $lang !== '' && (str_starts_with($lang, 'de') || str_starts_with($lang, 'en'));
	}

	/** Vollständige Standard-Einstellungen in der Sprache des Nutzers. */
	public function defaults(string $lang): array {
		$templates = Defaults::templates($lang);
		$types = [];
		foreach (Defaults::TYPES as $t) {
			$types[$t] = ['enabled' => self::DEFAULT_ENABLED[$t], 'mode' => 'recurring', 'template' => $templates[$t]];
		}
		return ['enabled' => false, 'addressbooks' => [], 'types' => $types, 'yearsAhead' => 2, 'reminder' => null, 'labels' => [], 'mergeExactDates' => true];
	}

	public function get(string $uid): array {
		$s = $this->defaults($this->language($uid));
		$stored = json_decode($this->userConfig->getValueString($uid, Application::APP_ID, 'settings', ''), true);
		if (!is_array($stored)) {
			return $s;
		}
		foreach (['enabled', 'addressbooks', 'yearsAhead', 'reminder', 'labels', 'mergeExactDates'] as $k) {
			if (array_key_exists($k, $stored)) {
				$s[$k] = $stored[$k];
			}
		}
		foreach ((array)($stored['types'] ?? []) as $t => $cfg) {
			if (isset($s['types'][$t]) && is_array($cfg)) {
				$s['types'][$t] = array_replace($s['types'][$t], array_intersect_key($cfg, $s['types'][$t]));
			}
		}
		return $this->sanitize($s, $this->defaults($this->language($uid)));
	}

	/**
	 * Gespeicherte Werte beim Lesen prüfen. Beim Speichern wird zwar alles geprüft
	 * (validate); diese zweite Prüfung schützt zusätzlich vor beschädigten oder von
	 * Hand geänderten Werten in der Datenbank. Ungültiges wird still durch den
	 * Standard ersetzt, damit nie ungeprüfte Werte in Termine gelangen.
	 */
	private function sanitize(array $s, array $d): array {
		$s['enabled'] = $s['enabled'] === true;
		$ids = [];
		foreach (is_array($s['addressbooks']) ? $s['addressbooks'] : [] as $id) {
			if ((is_int($id) || (is_string($id) && preg_match('/^[0-9]+\z/', $id))) && (int)$id > 0) {
				$ids[] = (int)$id;
			}
		}
		$s['addressbooks'] = array_values(array_unique($ids));
		$s['yearsAhead'] = is_int($s['yearsAhead']) && $s['yearsAhead'] >= 1 && $s['yearsAhead'] <= 5 ? $s['yearsAhead'] : $d['yearsAhead'];
		$s['reminder'] = in_array($s['reminder'], self::ALLOWED_REMINDERS, true) ? $s['reminder'] : null;
		$s['mergeExactDates'] = is_bool($s['mergeExactDates']) ? $s['mergeExactDates'] : $d['mergeExactDates'];
		try {
			$s['labels'] = LabelMap::validate($s['labels']);
		} catch (\InvalidArgumentException) {
			$s['labels'] = [];
		}
		foreach (Defaults::TYPES as $t) {
			$cfg = $s['types'][$t];
			$s['types'][$t] = [
				'enabled' => is_bool($cfg['enabled']) ? $cfg['enabled'] : $d['types'][$t]['enabled'],
				'mode' => in_array($cfg['mode'], self::MODES, true) ? $cfg['mode'] : 'recurring',
				'template' => is_string($cfg['template']) && TitleRenderer::validate($cfg['template']) === null
					? $cfg['template'] : $d['types'][$t]['template'],
			];
		}
		return $s;
	}

	/**
	 * @param int[] $allowedAddressBookIds  Adressbücher, auf die der Nutzer Zugriff hat
	 * @throws \InvalidArgumentException bei ungültiger Eingabe
	 */
	public function set(string $uid, mixed $input, array $allowedAddressBookIds): array {
		$s = $this->validate($input, $this->get($uid));
		// IDs ohne Zugriff (z. B. inzwischen entzogene Freigabe) still verwerfen
		$s['addressbooks'] = array_values(array_intersect($s['addressbooks'], $allowedAddressBookIds));

		$this->userConfig->setValueString($uid, Application::APP_ID, 'settings', json_encode($s, JSON_UNESCAPED_UNICODE));
		$this->jobList->add(SyncUserJob::class, ['uid' => $uid]);   // Voll-Abgleich asynchron
		return $s;
	}

	public function isActiveFor(string $uid, int $addressBookId): bool {
		$s = $this->get($uid);
		return $s['enabled'] && in_array($addressBookId, $s['addressbooks'], true);
	}

	public function getStatus(string $uid): array {
		$raw = json_decode($this->userConfig->getValueString($uid, Application::APP_ID, 'status', ''), true);
		return array_replace(self::STATUS_DEFAULTS, is_array($raw) ? $raw : []);
	}

	/** Felder mit Wert null behalten den bisherigen Wert (z. B. lastSuccess). */
	public function setStatus(string $uid, array $update): array {
		$status = $this->getStatus($uid);
		foreach ($update as $k => $v) {
			if ($v !== null && array_key_exists($k, self::STATUS_DEFAULTS)) {
				$status[$k] = $v;
			}
		}
		if (array_key_exists('lastError', $update) && $update['lastError'] === null && ($update['state'] ?? '') === 'ok') {
			$status['lastError'] = null;                    // sauberer Lauf löscht alten Fehler
		}
		$this->userConfig->setValueString($uid, Application::APP_ID, 'status', json_encode($status));
		return $status;
	}

	/** Teil-Eingaben sind erlaubt: nicht angegebene Werte bleiben wie in $current. */
	private function validate(mixed $input, array $current): array {
		if (!is_array($input)) {
			throw new \InvalidArgumentException('settings must be an object');
		}
		$unknown = array_diff(array_keys($input), array_keys($current));
		if ($unknown !== []) {
			throw new \InvalidArgumentException('unknown setting: ' . implode(', ', $unknown));
		}
		$s = $current;

		if (array_key_exists('enabled', $input)) {
			if (!is_bool($input['enabled'])) {
				throw new \InvalidArgumentException('enabled must be boolean');
			}
			$s['enabled'] = $input['enabled'];
		}

		if (array_key_exists('addressbooks', $input)) {
			$ab = $input['addressbooks'];
			if (!is_array($ab) || !array_is_list($ab) || count($ab) > self::MAX_ADDRESSBOOKS) {
				throw new \InvalidArgumentException('addressbooks must be a list');
			}
			foreach ($ab as $id) {
				if (!is_int($id) || $id <= 0) {
					throw new \InvalidArgumentException('addressbook ids must be positive integers');
				}
			}
			$s['addressbooks'] = array_values(array_unique($ab));
		}

		if (array_key_exists('types', $input)) {
			if (!is_array($input['types'])) {
				throw new \InvalidArgumentException('types must be an object');
			}
			foreach ($input['types'] as $t => $cfg) {
				if (!in_array($t, Defaults::TYPES, true) || !is_array($cfg)) {
					throw new \InvalidArgumentException('invalid type: ' . $t);
				}
				if (array_diff(array_keys($cfg), ['enabled', 'mode', 'template']) !== []) {
					throw new \InvalidArgumentException('invalid option for ' . $t);
				}
				if (array_key_exists('enabled', $cfg)) {
					if (!is_bool($cfg['enabled'])) {
						throw new \InvalidArgumentException($t . '.enabled must be boolean');
					}
					$s['types'][$t]['enabled'] = $cfg['enabled'];
				}
				if (array_key_exists('mode', $cfg)) {
					if (!in_array($cfg['mode'], self::MODES, true)) {
						throw new \InvalidArgumentException($t . '.mode invalid');
					}
					$s['types'][$t]['mode'] = $cfg['mode'];
				}
				if (array_key_exists('template', $cfg)) {
					if (!is_string($cfg['template'])) {
						throw new \InvalidArgumentException($t . '.template must be a string');
					}
					$error = TitleRenderer::validate($cfg['template']);
					if ($error !== null) {
						throw new \InvalidArgumentException($t . ': ' . $error);
					}
					$s['types'][$t]['template'] = $cfg['template'];
				}
			}
		}

		if (array_key_exists('yearsAhead', $input)) {
			if (!is_int($input['yearsAhead']) || $input['yearsAhead'] < 1 || $input['yearsAhead'] > 5) {
				throw new \InvalidArgumentException('yearsAhead must be 1-5');
			}
			$s['yearsAhead'] = $input['yearsAhead'];
		}

		if (array_key_exists('mergeExactDates', $input)) {
			if (!is_bool($input['mergeExactDates'])) {
				throw new \InvalidArgumentException('mergeExactDates must be boolean');
			}
			$s['mergeExactDates'] = $input['mergeExactDates'];
		}

		if (array_key_exists('labels', $input)) {
			$s['labels'] = LabelMap::validate($input['labels']);   // ersetzt die Zuordnung vollständig
		}

		if (array_key_exists('reminder', $input)) {
			if (!in_array($input['reminder'], self::ALLOWED_REMINDERS, true)) {
				throw new \InvalidArgumentException('invalid reminder');
			}
			$s['reminder'] = $input['reminder'];
		}
		return $s;
	}
}
