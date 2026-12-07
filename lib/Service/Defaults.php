<?php
declare(strict_types=1);

// NEU (0.3.0) – Standard-Vorlagen je Sprache. Deutsch für de*, sonst Englisch.
// Gespeichert werden Vorlagen erst, wenn der Nutzer speichert; bis dahin folgen
// sie seiner Sprache.

namespace OCA\ContactToDates\Service;

final class Defaults {
	public const TYPES = ['BDAY', 'ANNIVERSARY', 'DEATHDATE', 'X-ABDATE'];

	public static function templates(string $lang): array {
		if (str_starts_with($lang, 'de')) {
			return [
				'BDAY' => '🎂 {name}[ wird {age}][ (*{year})]',
				'ANNIVERSARY' => '💍 {name} – [{ordinal} ]{label}[ (seit {year})]',
				'DEATHDATE' => '✝ {name} – [{ordinal} ]{label}[ (†{year})]',
				'X-ABDATE' => '📅 {label}: {name}[ (seit {year})]',
			];
		}
		return [
			'BDAY' => '🎂 {name}[ turns {age}][ (b. {year})]',
			'ANNIVERSARY' => '💍 {name} – [{ordinal} ]{label}[ (since {year})]',
			'DEATHDATE' => '✝ {name} – [{ordinal} ]{label}[ (d. {year})]',
			'X-ABDATE' => '📅 {label}: {name}[ (since {year})]',
		];
	}

	/** Beispielkontakt für die Vorschau */
	public static function example(string $lang): array {
		$de = str_starts_with($lang, 'de');
		return [
			'name' => $de ? 'Maximilian Muster' : 'Maximilian Smith',
			'firstname' => 'Maximilian',
			'lastname' => $de ? 'Muster' : 'Smith',
			'nickname' => 'Max',
			'label' => $de ? 'Namenstag' : 'Name day',
		];
	}

	public static function calendarName(string $lang): string {
		return str_starts_with($lang, 'de') ? 'Geburtstage & Jahrestage' : 'Birthdays & Anniversaries';
	}

	/**
	 * Bezeichnung einer Datumsart für {label} (0.3.2). Wird erst beim Abgleich in
	 * der Nutzersprache eingesetzt, gespeicherte Vorlagen bleiben so sprachneutral.
	 * Englisch klein, weil meist mitten im Titel ("22nd anniversary").
	 */
	public static function typeLabel(string $type, string $lang): string {
		$de = str_starts_with($lang, 'de');
		return match ($type) {
			'BDAY' => $de ? 'Geburtstag' : 'birthday',
			'ANNIVERSARY' => $de ? 'Jahrestag' : 'anniversary',
			'DEATHDATE' => $de ? 'Todestag' : 'anniversary of death',
			default => $de ? 'Datum' : 'date',
		};
	}

	/** Apple-Standardlabels → Anzeige */
	public static function appleLabel(string $raw, string $lang): string {
		$de = str_starts_with($lang, 'de');
		return match ($raw) {
			'Anniversary' => self::typeLabel('ANNIVERSARY', $lang),
			'Other' => $de ? 'Sonstiges' : 'Other',
			default => $raw,
		};
	}
}
