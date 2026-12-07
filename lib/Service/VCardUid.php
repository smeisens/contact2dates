<?php
declare(strict_types=1);

// NEU (0.2.1) – reine Prüfung ohne sabre/vobject, damit testbar (tests/run.php).

namespace OCA\ContactToDates\Service;

final class VCardUid {
	/**
	 * Hat die vCard eine UID mit nicht leerem Wert?
	 * "UID:" oder "UID:   " zählt als fehlend. Gefaltete Zeilen werden vorher
	 * entfaltet (eine UID kann umgebrochen in der nächsten Zeile weitergehen).
	 */
	public static function hasUsable(string $cardData): bool {
		$unfolded = preg_replace("/\r?\n[ \t]/", '', $cardData);
		return (bool)preg_match('/^UID(?:;[^:\r\n]*)?:[ \t]*[^\s]/mi', $unfolded);
	}
}
