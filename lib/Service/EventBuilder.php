<?php
declare(strict_types=1);

// Termine aus EINER vCard.
//
// VORHANDEN genutzt: BirthdayService::buildDateFromContact() liefert das Grundgerüst
// (Ganztag, RRULE inkl. 29.02., VALARM aus Erinnerung, UID, Ausschluss per
// X-NC-EXCLUDE-FROM-BIRTHDAY-CALENDAR).
// NEU:
//   - Apple-Felder itemN.X-ABDATE / itemN.X-ABLabel (0.2.x)
//   - Titel aus Vorlage pro Datumsart (TitleRenderer, 0.3.0)
//   - Modus "yearly": Einzeltermine je Jahr mit Alter im Titel (0.3.0)
//   - iPhone-Etiketten einer Datumsart zuordnen, gleiche Tage zusammenführen (0.4.0)

namespace OCA\ContactToDates\Service;

use OCA\ContactToDates\AppInfo\Application;
use OCA\DAV\CalDAV\BirthdayService;   // VORHANDEN (intern, nicht OCP!)
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;              // VORHANDEN (sabre/vobject)

class EventBuilder {
	/** Feld => Postfix, identisch zum eingebauten Geburtstagskalender */
	private const NATIVE = [
		'BDAY' => '',
		'ANNIVERSARY' => '-anniversary',
		'DEATHDATE' => '-death',
	];

	/** Zeitquelle (Tests können das Jahr festlegen) */
	private ?int $fixedYear = null;

	public function __construct(
		private BirthdayService $birthdayService,
	) {
	}

	public function setYearForTesting(?int $year): void {
		$this->fixedYear = $year;
	}

	/**
	 * Soll-Liste für EINE Karte.
	 *
	 * 0.4.0: Erst werden alle Datumsfelder gesammelt (Nextcloud-Felder und
	 * iPhone-Felder, letztere über die Etiketten-Zuordnung einer Datumsart
	 * zugeteilt), dann per DateMerge zusammengeführt. Gleiche Datumsart + gleicher
	 * Tag auf derselben Karte → ein Termin.
	 *
	 * @param array $settings  aus SettingsService::get(), zusätzlich '_lang'
	 * @param string $prefix   SyncPlan::prefix(...)
	 * @return array<string,string>  objektUri => ICS
	 */
	public function build(string $cardData, array $settings, string $prefix): array {
		$out = [];
		$cardData = $this->ensureUid($cardData, $prefix);
		$vcard = Reader::read($cardData);
		if (!$vcard instanceof VCard) {
			return $out;
		}
		$lang = (string)($settings['_lang'] ?? 'en');
		$reminder = $settings['reminder'];
		$types = $settings['types'];
		$labelMap = (array)($settings['labels'] ?? []);
		$names = $this->names($vcard);
		$entries = [];
		$used = [];

		// 1. Nextcloud-Felder → Grundgerüst aus VORHANDENER Logik
		foreach (self::NATIVE as $field => $postfix) {
			// X-ANNIVERSARY = 3.0-Variante
			$prop = $vcard->{$field} ?? ($field === 'ANNIVERSARY' ? $vcard->{'X-ANNIVERSARY'} : null);
			if (!$prop instanceof Property) {
				continue;
			}
			$used[$postfix] = true;
			if (empty($types[$field]['enabled'])) {
				continue;
			}
			$entries[] = [
				'type' => $field,
				'native' => true,
				'date' => DateParts::parse((string)$prop->getValue(), isset($prop['X-APPLE-OMIT-YEAR'])),
				'postfix' => $postfix,
				'label' => Defaults::typeLabel($field, $lang),   // 0.3.2: {label} für alle Datumsarten
				'custom' => '',                                  // 0.4.2: {customlabel} leer
				'asTitle' => false,
				'build' => fn (): ?VCalendar => $this->birthdayService->buildDateFromContact($cardData, $field, $postfix, $reminder),
			];
		}

		// 2. iPhone-Datumsfelder, Datumsart über die Etiketten-Zuordnung (0.4.0)
		foreach ($this->appleDates($vcard) as [$rawLabel, $dateProp, $isStandard]) {
			$map = LabelMap::resolve($rawLabel, $labelMap);
			$type = $map['type'];
			// Postfix aus dem ROHEN Label (sprachunabhängig, stabil bei Sprachwechsel
			// und bei geänderter Zuordnung)
			$isAnniversary = LabelMap::key($rawLabel) === 'anniversary';
			$postfix = $isAnniversary ? '-anniversary' : '-abdate-' . $this->slug($rawLabel);
			if (isset($used[$postfix])) {
				$i = 2;                                       // zweimal gleiches Label
				while (isset($used[$postfix . '-' . $i])) {
					$i++;
				}
				$postfix .= '-' . $i;
			}
			$used[$postfix] = true;
			if ($type === LabelMap::IGNORE || empty($types[$type]['enabled'])) {
				continue;
			}
			$entries[] = [
				'type' => $type,
				'native' => false,
				'date' => DateParts::parse((string)$dateProp->getValue(), isset($dateProp['X-APPLE-OMIT-YEAR'])),
				'postfix' => $postfix,
				'label' => Defaults::appleLabel($rawLabel, $lang),
				'custom' => $isStandard ? '' : $rawLabel,       // 0.4.2: nur eigene Etiketten
				'asTitle' => $map['asTitle'],
				'build' => fn (): ?VCalendar => $this->buildApple($vcard, $dateProp, $postfix, $reminder),
			];
		}

		// 3. Zusammenführen und Termine erzeugen
		foreach (DateMerge::merge($entries, (bool)($settings['mergeExactDates'] ?? true)) as $group) {
			// Basis zuerst; liefert der BirthdayService dafür nichts, springt der
			// nächste Eintrag der Gruppe ein
			$cal = null;
			foreach ($group['members'] as $base) {
				$cal = ($base['build'])();
				if ($cal !== null) {
					break;
				}
			}
			if ($cal === null) {
				continue;
			}
			$labelFrom = $group['label'] ?? $base;           // iPhone-Etikett bevorzugt
			$date = $base['date'];
			if ($date !== null && $date['year'] === null && $group['year'] !== null) {
				$date['year'] = $group['year'];
			}
			$this->emit($out, $cal, $prefix . $base['postfix'], $types[$group['type']], $date,
				$names + ['label' => $labelFrom['label'], 'customlabel' => $labelFrom['custom']], $lang, $settings,
				$labelFrom['asTitle'] ? $labelFrom['label'] : null);
		}

		return $out;
	}

	/**
	 * Termin aus einem iPhone-Datumsfeld über den VORHANDENEN BirthdayService.
	 * 0.2.2: In der Kopie ALLE Apple-Datumsfelder entfernen. Sonst macht sabre
	 * beim Umwandeln in vCard 4.0 aus "X-ABDATE + Anniversary" selbst ein
	 * unlesbares ANNIVERSARY;VALUE=UNKNOWN (am Server nachgewiesen).
	 * Gebaut wird immer als ANNIVERSARY (bewährter Weg), die Datumsart bestimmt
	 * nur Einstellungen und Titel.
	 */
	private function buildApple(VCard $vcard, Property $dateProp, string $postfix, ?string $reminder): ?VCalendar {
		$copy = clone $vcard;
		foreach (['ANNIVERSARY', 'X-ANNIVERSARY', 'X-ABDATE', 'X-ABLABEL'] as $name) {
			$copy->remove($name);
		}
		$params = [];
		if (isset($dateProp['X-APPLE-OMIT-YEAR'])) {
			$params['X-APPLE-OMIT-YEAR'] = (string)$dateProp['X-APPLE-OMIT-YEAR'];
		}
		$copy->add('ANNIVERSARY', $dateProp->getValue(), $params);
		return $this->birthdayService->buildDateFromContact($copy->serialize(), 'ANNIVERSARY', $postfix, $reminder);
	}

	/**
	 * Termin(e) mit Titel aus Vorlage in $out schreiben.
	 * recurring: ein Termin (wie vom BirthdayService), Titel ohne Alter.
	 * yearly:    ein Termin je Jahr im Fenster, ohne RRULE, Titel mit Alter.
	 *            Ist das Jahr unbekannt, gibt es kein Alter → wie recurring.
	 */
	private function emit(array &$out, VCalendar $base, string $key, array $type, ?array $date, array $values,
		string $lang, array $settings, ?string $fixedTitle = null): void {
		$template = (string)$type['template'];
		// 0.4.0: "Etikett als Titel" – Etikett unverändert, ohne Vorlage
		$render = fn (array $v): string => $fixedTitle ?? TitleRenderer::render($template, $v);
		$year = $date['year'] ?? null;
		$values['year'] = $year !== null ? (string)$year : '';

		if (($type['mode'] ?? 'recurring') !== 'yearly' || $date === null || $year === null) {
			$this->setTitle($base, $render($values + ['age' => '', 'ordinal' => '']));
			$out[$key . '.ics'] = $base->serialize();
			return;
		}

		$now = $this->fixedYear ?? (int)date('Y');
		$ahead = max(1, min(5, (int)($settings['yearsAhead'] ?? 2)));
		$baseUid = (string)$base->VEVENT->UID;
		for ($y = $now; $y < $now + $ahead; $y++) {
			$age = $y - $year;
			if ($age < 0) {
				continue;                                     // Datum liegt in der Zukunft
			}
			$cal = clone $base;
			$ev = $cal->VEVENT;
			$ev->remove('RRULE');
			$ev->remove('DTSTART');
			$ev->remove('DTEND');
			$start = DateParts::inYear($date, $y);
			$ev->add('DTSTART', $start, ['VALUE' => 'DATE']);
			$ev->add('DTEND', (new \DateTimeImmutable($start))->modify('+1 day')->format('Ymd'), ['VALUE' => 'DATE']);
			$ev->UID = $baseUid . '-' . $y;
			$this->setTitle($cal, $render($values + [
				'age' => $age > 0 ? (string)$age : '',        // 0 → Gruppe entfällt
				'ordinal' => $age > 0 ? TitleRenderer::ordinal($age, $lang) : '',
			]));
			$out[$key . '-' . $y . '.ics'] = $cal->serialize();
		}
	}

	private function setTitle(VCalendar $cal, string $title): void {
		$cal->VEVENT->SUMMARY = $title;
		if (isset($cal->VEVENT->VALARM)) {
			$cal->VEVENT->VALARM->DESCRIPTION = $title;
		}
	}

	/** Namensbestandteile aus der vCard. */
	private function names(VCard $vcard): array {
		$n = isset($vcard->N) ? $vcard->N->getParts() : [];
		$nick = isset($vcard->NICKNAME) ? explode(',', (string)$vcard->NICKNAME)[0] : '';
		return [
			'name' => trim((string)($vcard->FN ?? '')),
			'lastname' => trim((string)($n[0] ?? '')),
			'firstname' => trim((string)($n[1] ?? '')),
			'nickname' => trim($nick),
		];
	}

	/**
	 * buildDateFromContact() setzt Termin-UID = vCard-UID + Postfix und prüft nicht,
	 * ob die vCard eine UID hat. Fehlt sie oder ist sie leer → stabile Ersatz-UID.
	 */
	private function ensureUid(string $cardData, string $prefix): string {
		if (VCardUid::hasUsable($cardData)) {
			return $cardData;
		}
		$vcard = Reader::read($cardData);
		$vcard->UID = Application::APP_ID . '-' . $prefix;
		return $vcard->serialize();
	}

	/**
	 * itemN.X-ABDATE mit passendem itemN.X-ABLabel.
	 * @return list<array{0:string,1:Property,2:bool}>  [rohes Label, Datum, Apple-Standardlabel?]
	 */
	private function appleDates(VCard $vcard): array {
		$labels = [];
		foreach ($vcard->select('X-ABLABEL') as $l) {
			if ($l->group) {
				$labels[strtolower($l->group)] = (string)$l;
			}
		}
		$result = [];
		foreach ($vcard->select('X-ABDATE') as $d) {
			$raw = $labels[strtolower((string)$d->group)] ?? '_$!<Other>!$_';   // ohne Etikett = "Andere"
			$standard = false;
			if (preg_match('/^_\$!<(.+)>!\$_$/', $raw, $m)) {   // Apple-Standardlabel _$!<…>!$_
				$raw = $m[1];
				$standard = true;
			}
			$result[] = [(string)preg_replace('/^(.{100}).+$/us', '$1', trim($raw)), $d, $standard];   // max. 100 Zeichen
		}
		return $result;
	}

	private function slug(string $s): string {
		// iconv ist für Nextcloud nicht Pflicht → nur nutzen, wenn vorhanden
		$ascii = function_exists('iconv') ? (@iconv('UTF-8', 'ASCII//TRANSLIT', $s) ?: $s) : $s;
		$slug = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $ascii), '-'));
		return $slug !== '' ? substr($slug, 0, 40) : substr(md5($s), 0, 8);
	}
}
