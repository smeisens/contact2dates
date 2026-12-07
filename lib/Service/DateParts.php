<?php
declare(strict_types=1);

// NEU (0.3.0) – Datum aus einem vCard-Wert lesen. Reine Logik (getestet).
// Unterstützt 1980-05-17, 19800517, mit Uhrzeit, --05-17 / --0517 (ohne Jahr),
// 1604-… bzw. X-APPLE-OMIT-YEAR (Apple: Jahr unbekannt).

namespace OCA\ContactToDates\Service;

final class DateParts {
	/** @return array{year: ?int, month: int, day: int}|null */
	public static function parse(string $value, bool $omitYear = false): ?array {
		$v = trim($value);
		$v = preg_replace('/T.*$/', '', $v);            // Uhrzeit abschneiden
		if (preg_match('/^--(\d{2})-?(\d{2})$/', $v, $m)) {
			$year = null;
			[$month, $day] = [(int)$m[1], (int)$m[2]];
		} elseif (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})$/', $v, $m)) {
			$year = (int)$m[1];
			[$month, $day] = [(int)$m[2], (int)$m[3]];
			if ($omitYear || $year === 1604) {
				$year = null;
			}
		} else {
			return null;
		}
		// 29.02. ohne Jahr ist gültig → mit Schaltjahr 2000 prüfen
		if (!checkdate($month, $day, $year ?? 2000)) {
			return null;
		}
		return ['year' => $year, 'month' => $month, 'day' => $day];
	}

	/** Termin-Datum in einem bestimmten Jahr; 29.02. in Nicht-Schaltjahren → 28.02. */
	public static function inYear(array $parts, int $year): string {
		$day = $parts['day'];
		if ($parts['month'] === 2 && $day === 29 && !checkdate(2, 29, $year)) {
			$day = 28;
		}
		return sprintf('%04d%02d%02d', $year, $parts['month'], $day);
	}
}
