<?php
declare(strict_types=1);

// NEU (0.2.0) – reine Planungslogik ohne Nextcloud-Abhängigkeiten.
// Bewusst als eigene Klasse herausgelöst, damit der heikelste Teil (was wird
// gelöscht?) ohne Nextcloud-Server getestet werden kann: tests/run.php

namespace OCA\ContactDates\Service;

final class SyncPlan {
	/**
	 * Objekt-Prefix einer Karte. Feste Länge (md5), daher kann kein Prefix
	 * Anfang eines anderen sein. Adressbuch-ID statt -URI, weil geteilte Bücher
	 * beim Empfänger eine andere URI haben, die ID aber gleich bleibt.
	 */
	public static function prefix(int $addressBookId, string $cardUri): string {
		return self::bookPrefix($addressBookId) . md5($cardUri);
	}

	/**
	 * Von der App angelegte Objekte erkennt man am Namen: ab<ID>-<32 Hex>…
	 * Alles andere (z. B. händisch eingetragene Termine) wird NIE angefasst (0.3.0).
	 */
	public static function isOwned(string $uri): bool {
		return (bool)preg_match('/^ab\d+-[0-9a-f]{32}/', $uri);
	}

	/** Prefix aller Termine eines Adressbuchs. */
	public static function bookPrefix(int $addressBookId): string {
		return 'ab' . $addressBookId . '-';
	}

	/**
	 * Was muss getan werden?
	 *
	 * @param array<string,string> $existing   objektUri => etag (ohne Anführungszeichen)
	 * @param array<string,string> $wanted     objektUri => ICS
	 * @param string   $scope      nur Objekte mit diesem Prefix gelten als "Ist" ('' = alle)
	 * @param string[] $protected  Prefixe, deren vorhandene Objekte NIE gelöscht oder
	 *                             geändert werden (Karten/Bücher, die nicht verarbeitet
	 *                             werden konnten → letzter guter Stand bleibt)
	 * @return array{delete: string[], update: array<string,string>, create: array<string,string>}
	 *         Reihenfolge beim Ausführen: delete → update → create
	 *         (erst löschen, damit eine UID frei wird, bevor sie neu angelegt wird)
	 */
	public static function compute(array $existing, array $wanted, string $scope, array $protected): array {
		$plan = ['delete' => [], 'update' => [], 'create' => []];

		foreach ($existing as $uri => $etag) {
			if (!self::isOwned($uri)) {
				continue;                                   // fremd/händisch → nie anfassen
			}
			if ($scope !== '' && !str_starts_with($uri, $scope)) {
				continue;                                   // außerhalb des Bereichs
			}
			if (self::isProtected($uri, $protected)) {
				continue;                                   // nie anfassen
			}
			if (!array_key_exists($uri, $wanted)) {
				$plan['delete'][] = $uri;
			} elseif ($etag !== md5($wanted[$uri])) {
				$plan['update'][$uri] = $wanted[$uri];
			}
		}
		foreach ($wanted as $uri => $ics) {
			if ($scope !== '' && !str_starts_with($uri, $scope)) {
				continue;
			}
			if (self::isProtected($uri, $protected)) {
				continue;
			}
			if (!array_key_exists($uri, $existing)) {
				$plan['create'][$uri] = $ics;
			}
		}
		return $plan;
	}

	/**
	 * Gleiche Termin-UID darf in einem Kalender nur einmal vorkommen.
	 * Regel: der ERSTE gewinnt. Der Aufrufer sorgt für eine feste Reihenfolge
	 * (Adressbücher nach ID aufsteigend), damit ist die Regel deterministisch:
	 * "kleinere Adressbuch-ID gewinnt".
	 *
	 * @param array<string,string> $wanted
	 * @return array<string,string>
	 */
	public static function dedupeByUid(array $wanted): array {
		$seen = [];
		$out = [];
		foreach ($wanted as $uri => $ics) {
			$uid = self::extractUid($ics) ?? $uri;
			if (isset($seen[$uid])) {
				continue;
			}
			$seen[$uid] = true;
			$out[$uri] = $ics;
		}
		return $out;
	}

	/** UID des VEVENT, auch bei gefalteten Zeilen (RFC 5545, 75 Zeichen). */
	public static function extractUid(string $ics): ?string {
		$unfolded = preg_replace("/\r?\n[ \t]/", '', $ics);
		$pos = stripos($unfolded, "BEGIN:VEVENT");
		if ($pos === false) {
			return null;
		}
		if (preg_match('/^UID(?:;[^:]*)?:(.*)$/mi', substr($unfolded, $pos), $m)) {
			return rtrim($m[1], "\r");
		}
		return null;
	}

	/** @param string[] $protected */
	private static function isProtected(string $uri, array $protected): bool {
		foreach ($protected as $p) {
			if (str_starts_with($uri, $p)) {
				return true;
			}
		}
		return false;
	}
}
