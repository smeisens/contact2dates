<?php
declare(strict_types=1);

// NEU (0.3.0) – Titel aus Vorlage. Reine Logik, ohne Nextcloud-Abhängigkeit (getestet).
//
// Syntax:
//   {token}            Wert einsetzen, z. B. {name}
//   {a|b|c}            erster nicht leerer Wert, z. B. {nickname|firstname}
//   [ … ]              optionale Gruppe: verschwindet, wenn ein Token darin leer ist,
//                      z. B. "[ (*{year})]" bei unbekanntem Jahr
//
// Tokens (intern englisch, in der Oberfläche übersetzt):
//   name firstname lastname nickname year age ordinal label customlabel
//   customlabel (0.4.2) = eigenes iPhone-Etikett, leer bei Nextcloud-Feldern und
//   bei Apple-Standardetiketten ("Andere", "Jahrestag")

namespace OCA\ContactToDates\Service;

final class TitleRenderer {
	public const TOKENS = ['name', 'firstname', 'lastname', 'nickname', 'year', 'age', 'ordinal', 'label', 'customlabel'];
	public const MAX_LENGTH = 200;

	/** @param array<string,string> $values */
	public static function render(string $template, array $values): string {
		// 0.5.2: EIN Durchgang über die Vorlage (Gruppe ODER Token). Eingesetzte
		// Werte werden nie erneut ausgewertet: Ein Kontakt namens "{nickname}" oder
		// ein Etikett "[x]" erscheint wörtlich im Titel.
		$out = preg_replace_callback('/\[([^\[\]]*)\]|\{([a-z|]+)\}/u', function (array $m) use ($values): string {
			$empty = false;
			if (($m[2] ?? '') !== '') {
				return self::replaceTokens($m[0], $values, $empty);    // Token außerhalb einer Gruppe
			}
			$inner = self::replaceTokens($m[1], $values, $empty);     // optionale Gruppe
			return $empty ? '' : $inner;
		}, $template);
		// Leerzeichen aufräumen (z. B. fehlender Nachname)
		return trim((string)preg_replace('/\s{2,}/u', ' ', (string)$out));
	}

	/** Prüft eine Vorlage; gibt null zurück oder eine Fehlerbeschreibung. */
	public static function validate(string $template): ?string {
		// Zeichen zählen ohne mbstring (PCRE ist in PHP immer vorhanden)
		$chars = preg_match_all('/./us', $template);
		if ($template === '' || $chars === false || $chars > self::MAX_LENGTH) {
			return 'template must be 1-' . self::MAX_LENGTH . ' characters';
		}
		if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $template)) {   // 0.5.2: alle Steuerzeichen außer Tab
			return 'template must be a single line';
		}
		$depth = 0;
		foreach (preg_split('//u', $template, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
			if ($ch === '[') {
				if (++$depth > 1) {
					return 'groups [ ] must not be nested';
				}
			} elseif ($ch === ']') {
				if (--$depth < 0) {
					return 'unbalanced ]';
				}
			}
		}
		if ($depth !== 0) {
			return 'unbalanced [';
		}
		preg_match_all('/\{([^}]*)\}/', $template, $m);
		foreach ($m[1] as $expr) {
			foreach (explode('|', $expr) as $t) {
				if (!in_array($t, self::TOKENS, true)) {
					return 'unknown token {' . $t . '}';
				}
			}
		}
		if (preg_match('/\{[^}]*$/', $template)) {
			return 'unclosed {';
		}
		return null;
	}

	/** Ordinalzahl je Sprache: de "22.", en "22nd". Unbekannte Sprache → Englisch. */
	public static function ordinal(int $n, string $lang): string {
		if (str_starts_with($lang, 'de')) {
			return $n . '.';
		}
		$mod100 = $n % 100;
		$suffix = ($mod100 >= 11 && $mod100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');
		return $n . $suffix;
	}

	private static function replaceTokens(string $text, array $values, bool &$sawEmpty): string {
		return (string)preg_replace_callback('/\{([a-z|]+)\}/', function (array $m) use ($values, &$sawEmpty): string {
			foreach (explode('|', $m[1]) as $key) {
				$v = trim((string)($values[$key] ?? ''));
				if ($v !== '') {
					return $v;
				}
			}
			$sawEmpty = true;
			return '';
		}, $text);
	}
}
