<?php
declare(strict_types=1);

// NEU (0.4.0) – Datumsfelder EINER Karte zusammenführen. Reine Logik (getestet).
//
// Regel: Zwei Felder ergeben EINEN Termin, wenn
//   - die (zugeordnete) Datumsart gleich ist,
//   - Monat und Tag gleich sind und
//   - das Jahr gleich ist oder bei einem der beiden fehlt.
// Typischer Fall: Todestag am iPhone als "✝ Hannes" (X-ABDATE) eingetragen und
// zusätzlich in Nextcloud als DEATHDATE.
//
// Welcher Eintrag liefert den Termin ("Basis")?
//   1. einer mit Jahr (sonst ginge das Alter verloren)
//   2. ein Nextcloud-Feld (native) vor einem iPhone-Feld → stabiler Objektname
//   3. sonst der zuerst gelesene
// Das Etikett für {label} bzw. den Titel kommt bevorzugt vom iPhone-Feld, weil
// es von Hand vergeben wurde ("✝ Hannes" statt "Todestag").
//
// 0.4.1 – zusätzliche Regel "exakt gleiches Datum" (Einstellung mergeExactDates):
// Ein iPhone-Datum der Art "Eigenes Datum" (X-ABDATE, z. B. Apple-Standard "Andere")
// wird mit einem Nextcloud-Datum ANDERER Art derselben Karte zusammengeführt, wenn
// Tag, Monat UND Jahr exakt gleich sind. Die Art kommt dann vom Nextcloud-Datum.
// Ein fehlendes Jahr passt hier bewusst NICHT. Das allgemeine Etikett ("Andere")
// wird nicht für {label} verwendet.

namespace OCA\ContactToDates\Service;

final class DateMerge {
	/**
	 * @param list<array{type:string, date:?array, native:bool}> $entries
	 *        date = DateParts::parse(); weitere Schlüssel werden durchgereicht
	 * @return list<array{type:string, base:array, members:list<array>, year:?int, label:?array}>
	 *         type    = Datumsart der Gruppe (0.5.2; gilt auch, wenn ein aufgenommenes
	 *                   "Andere"-Datum als Ersatz einspringt)
	 *         base    = Eintrag, aus dem der Termin gebaut wird
	 *         members = alle Einträge, beste zuerst (Ersatz, falls die Basis nicht baubar ist)
	 *         year  = Jahr aus der ganzen Gruppe (falls die Basis keins hat)
	 *         label = iPhone-Eintrag der Gruppe (für Etikett/Titel) oder null
	 */
	public static function merge(array $entries, bool $exactAcrossTypes = false): array {
		$groups = [];
		foreach ($entries as $e) {
			$g = $e['date'] === null ? null : self::findGroup($groups, $e);
			if ($g === null) {
				$groups[] = ['members' => [$e], 'type' => $e['type'], 'date' => $e['date']];
				continue;
			}
			$groups[$g]['members'][] = $e;
			if ($groups[$g]['date']['year'] === null) {
				$groups[$g]['date']['year'] = $e['date']['year'];
			}
		}

		if ($exactAcrossTypes) {
			$groups = self::absorbExact($groups);
		}

		$out = [];
		foreach ($groups as $g) {
			$members = $g['members'];
			// stabil nach Rang sortieren (Gleichstand → Lesereihenfolge)
			$order = array_keys($members);
			usort($order, fn (int $a, int $b): int => [self::rank($members[$b]), $a] <=> [self::rank($members[$a]), $b]);
			$sorted = array_map(fn (int $i): array => $members[$i], $order);
			$base = $sorted[0];
			$label = null;
			foreach ($members as $m) {
				if (!$m['native'] && empty($m['absorbed'])) {
					$label = $m;
					break;
				}
			}
			$out[] = ['type' => $g['type'], 'base' => $base, 'members' => $sorted, 'year' => $g['date']['year'] ?? null, 'label' => $label];
		}
		return $out;
	}

	/** 0.4.1: reine iPhone-Gruppen der Art X-ABDATE in eine Gruppe mit exakt gleichem Nextcloud-Datum einfügen. */
	private static function absorbExact(array $groups): array {
		foreach (array_keys($groups) as $i) {
			$g = $groups[$i];
			$d = $g['date'];
			if ($g['type'] !== 'X-ABDATE' || $d === null || $d['year'] === null) {
				continue;
			}
			foreach (array_keys($groups) as $j) {
				if ($j === $i || !isset($groups[$j]) || $groups[$j]['type'] === 'X-ABDATE') {
					continue;
				}
				$hit = false;
				foreach ($groups[$j]['members'] as $m) {
					$md = $m['date'];
					if ($m['native'] && $md !== null && $md['year'] === $d['year']
						&& $md['month'] === $d['month'] && $md['day'] === $d['day']) {
						$hit = true;
						break;
					}
				}
				if (!$hit) {
					continue;
				}
				foreach ($g['members'] as $m) {
					$groups[$j]['members'][] = ['absorbed' => true] + $m;
				}
				unset($groups[$i]);
				break;
			}
		}
		return array_values($groups);
	}

	private static function findGroup(array $groups, array $e): ?int {
		foreach ($groups as $i => $g) {
			$d = $g['date'];
			if ($d === null || $g['type'] !== $e['type']
				|| $d['month'] !== $e['date']['month'] || $d['day'] !== $e['date']['day']) {
				continue;
			}
			$y1 = $d['year'];
			$y2 = $e['date']['year'];
			if ($y1 === null || $y2 === null || $y1 === $y2) {
				return $i;
			}
		}
		return null;
	}

	/** Höher = besser als Basis. Gleichstand → der zuerst gelesene bleibt. */
	private static function rank(array $e): int {
		return (($e['date']['year'] ?? null) !== null ? 2 : 0) + ($e['native'] ? 1 : 0);
	}
}
