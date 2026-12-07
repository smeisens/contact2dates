<?php
declare(strict_types=1);

// NEU (0.4.0) – Etiketten von iPhone-Datumsfeldern (itemN.X-ABDATE + itemN.X-ABLabel)
// einer Datumsart zuordnen. Reine Logik ohne Nextcloud-Abhängigkeit (getestet).
//
// Zuordnung pro Nutzer in den Einstellungen:
//   labels[<schlüssel>] = {type: BDAY|ANNIVERSARY|DEATHDATE|X-ABDATE|ignore, asTitle: bool}
// Schlüssel = vereinheitlichtes Etikett (siehe key()), damit "✝ Hannes", "✝️ Hannes"
// (mit unsichtbarem Variantenzeichen) und "✝  hannes " als dasselbe gelten.

namespace OCA\ContactToDates\Service;

final class LabelMap {
	public const IGNORE = 'ignore';
	public const MAX_LABEL_LENGTH = 100;
	public const MAX_ENTRIES = 500;

	/** Erlaubte Ziele einer Zuordnung. */
	public static function targets(): array {
		return [...Defaults::TYPES, self::IGNORE];
	}

	/**
	 * Etikett vereinheitlichen (für Anzeige und Vergleich):
	 * Apple-Standardlabel _$!<…>!$_ auspacken, Unicode NFC, Variantenzeichen
	 * (U+FE0E/U+FE0F) und Nullbreiten-Zeichen entfernen, Leerraum zusammenfassen.
	 */
	public static function normalize(string $label): string {
		$s = trim($label);
		if (preg_match('/^_\$!<(.+)>!\$_$/u', $s, $m)) {
			$s = $m[1];
		}
		if (class_exists(\Normalizer::class)) {          // intl ist bei Nextcloud empfohlen, nicht Pflicht
			$s = \Normalizer::normalize($s, \Normalizer::FORM_C) ?: $s;
		}
		$s = (string)preg_replace('/[\x{FE0E}\x{FE0F}\x{200B}-\x{200D}\x{2060}]/u', '', $s);
		$s = trim((string)preg_replace('/\s+/u', ' ', $s));
		return (string)preg_replace('/^(.{' . self::MAX_LABEL_LENGTH . '}).+$/us', '$1', $s);
	}

	/** Vergleichsschlüssel: vereinheitlicht und klein geschrieben. */
	public static function key(string $label): string {
		$n = self::normalize($label);
		return function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
	}

	/** Standard, solange der Nutzer nichts zugeordnet hat (= Verhalten bis 0.3.x). */
	public static function defaultType(string $label): string {
		return self::key($label) === 'anniversary' ? 'ANNIVERSARY' : 'X-ABDATE';
	}

	/**
	 * Zuordnung für ein Etikett.
	 * @param array $map  labels aus den Einstellungen
	 * @return array{type:string, asTitle:bool, assigned:bool}
	 */
	public static function resolve(string $label, array $map): array {
		$e = $map[self::key($label)] ?? null;
		if (is_array($e) && in_array($e['type'] ?? null, self::targets(), true)) {
			return ['type' => $e['type'], 'asTitle' => (bool)($e['asTitle'] ?? false), 'assigned' => true];
		}
		return ['type' => self::defaultType($label), 'asTitle' => false, 'assigned' => false];
	}

	/**
	 * Vorschlag anhand des ersten Zeichens, z. B. "✝ Hannes" → Todestag.
	 * Wird nur angezeigt, nie automatisch übernommen.
	 */
	public static function suggest(string $label): ?string {
		$n = self::normalize($label);
		return match (true) {
			(bool)preg_match('/^[\x{271D}\x{271E}\x{271F}\x{2020}\x{1F56F}\x{26B0}\x{26B1}]/u', $n) => 'DEATHDATE',  // ✝ ✞ ✟ † 🕯 ⚰ ⚱
			(bool)preg_match('/^[\x{1F382}\x{1F381}\x{1F388}]/u', $n) => 'BDAY',                                   // 🎂 🎁 🎈
			(bool)preg_match('/^[\x{1F48D}\x{1F492}\x{1F491}\x{1F470}\x{2764}]/u', $n) => 'ANNIVERSARY',          // 💍 💒 💑 👰 ❤
			default => null,
		};
	}

	/**
	 * Etiketten aller iPhone-Datumsfelder einer Karte, ohne sabre/vobject
	 * (für die Übersicht über viele Karten). Gefaltete Zeilen werden entfaltet,
	 * Gruppen ohne Groß/Klein unterschieden, Etiketten ohne Datum übersprungen.
	 * Datum ohne Etikett zählt als "Other" (wie im EventBuilder).
	 *
	 * @return string[]  vereinheitlichte Etiketten (je Datumsfeld eines)
	 */
	public static function labelsInCard(string $cardData): array {
		$text = (string)preg_replace('/\r?\n[ \t]/', '', $cardData);   // entfalten
		$labels = [];
		$dates = [];
		foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
			if (!preg_match('/^([A-Za-z0-9-]+)\.([A-Za-z-]+)(?:;[^:]*)?:(.*)$/', $line, $m)) {
				continue;
			}
			$group = strtolower($m[1]);
			$prop = strtoupper($m[2]);
			if ($prop === 'X-ABLABEL') {
				$labels[$group] = self::unescape($m[3]);
			} elseif ($prop === 'X-ABDATE') {
				$dates[] = $group;
			}
		}
		$out = [];
		foreach ($dates as $group) {
			$out[] = self::normalize($labels[$group] ?? 'Other');
		}
		return $out;
	}

	/** Text-Escapes aus vCard (\, \; \n) zurückwandeln. */
	private static function unescape(string $v): string {
		return strtr($v, ['\\,' => ',', '\\;' => ';', '\\n' => ' ', '\\N' => ' ', '\\\\' => '\\']);
	}

	/**
	 * Eingabe aus den Einstellungen prüfen.
	 * @throws \InvalidArgumentException
	 */
	public static function validate(mixed $input): array {
		if (!is_array($input) || ($input !== [] && array_is_list($input)) || count($input) > self::MAX_ENTRIES) {
			throw new \InvalidArgumentException('labels must be an object');
		}
		$out = [];
		foreach ($input as $label => $cfg) {
			$label = (string)$label;
			if ($label === '' || !is_array($cfg) || array_diff(array_keys($cfg), ['type', 'asTitle']) !== []) {
				throw new \InvalidArgumentException('invalid label entry');
			}
			if (!in_array($cfg['type'] ?? null, self::targets(), true)) {
				throw new \InvalidArgumentException('invalid type for label');
			}
			if (array_key_exists('asTitle', $cfg) && !is_bool($cfg['asTitle'])) {
				throw new \InvalidArgumentException('asTitle must be boolean');
			}
			$key = self::key($label);
			if ($key === '') {
				throw new \InvalidArgumentException('invalid label entry');
			}
			$out[$key] = ['type' => $cfg['type'], 'asTitle' => (bool)($cfg['asTitle'] ?? false)];
		}
		return $out;
	}
}
