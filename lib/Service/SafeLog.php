<?php
declare(strict_types=1);

// NEU (0.2.1) – Log-Kontext ohne personenbezogene Daten.
//
// Fehlermeldungen von sabre/vobject können die beanstandete vCard-Zeile
// enthalten (z. B. ein Geburtsdatum). Deshalb wird NIE die Exception selbst
// (Meldung + Stacktrace) geloggt, sondern nur:
//   - Objekt-Kennung (ab<ID>-<md5>, kein Name)
//   - Fehlerart (Klassenname)
//   - Codestelle (Datei:Zeile), damit die Fehlersuche möglich bleibt

namespace OCA\ContactToDates\Service;

final class SafeLog {
	public static function context(\Throwable $e, string $object = ''): array {
		return [
			'object' => $object,
			'errorType' => (new \ReflectionClass($e))->getShortName(),
			'origin' => basename($e->getFile()) . ':' . $e->getLine(),
		];
	}

	/** Für den Status in der Oberfläche: kurz, ohne Inhalte. */
	public static function describe(\Throwable $e, string $object): string {
		return (new \ReflectionClass($e))->getShortName() . ' @ ' . $object;   // sprachneutral
	}
}
