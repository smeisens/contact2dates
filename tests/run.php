<?php
declare(strict_types=1);

// Aufruf:  php tests/run.php
// Läuft ohne Nextcloud (siehe bootstrap.php). Exit-Code 0 = alles grün.

require __DIR__ . '/bootstrap.php';

use OCA\ContactToDates\Service\SettingsService;
use OCA\ContactToDates\Service\SyncPlan;
use OCA\ContactToDates\Service\VCardUid;
use OCA\ContactToDates\Service\TitleRenderer;
use OCA\ContactToDates\Service\DateParts;
use OCA\ContactToDates\Service\Defaults;
use OCA\ContactToDates\Service\LabelMap;
use OCA\ContactToDates\Service\DateMerge;
use OCA\ContactToDates\Service\SyncService;
use OCA\ContactToDates\Service\EventBuilder;
use OCA\DAV\CalDAV\BirthdayService;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CardDAV\CardDavBackend;

// ─── Mini-Testrahmen ─────────────────────────────────────────────────────
$tests = [];
$failed = 0;
function test(string $name, callable $fn): void { global $tests; $tests[$name] = $fn; }
function eq($expected, $actual, string $msg = ''): void {
	if ($expected !== $actual) {
		throw new Exception(($msg ? "$msg: " : '') . 'erwartet ' . var_export($expected, true) . ', erhalten ' . var_export($actual, true));
	}
}
function ok(bool $cond, string $msg): void { if (!$cond) { throw new Exception($msg); } }
function throws(callable $fn, string $class, string $msg): void {
	try { $fn(); } catch (Throwable $e) { if ($e instanceof $class) { return; } throw new Exception("$msg: falsche Exception " . get_class($e)); }
	throw new Exception("$msg: keine Exception");
}

/** Komplette Umgebung: Nutzer alice, bob, carol; Gruppe family = [bob, carol] */
function env(): object {
	$e = new stdClass();
	$e->cal = new CalDavBackend();
	$e->card = new CardDavBackend();
	$e->bs = new BirthdayService();
	$e->uc = new Test\UserConfig();
	$e->cfg = new Test\Config();
	$e->jobs = new Test\JobList();
	$e->gm = new Test\GroupManager();
	$e->gm->groups['family'] = ['bob', 'carol'];
	$e->um = new Test\UserManager(['alice', 'bob', 'carol']);
	$e->lock = new Test\Locking();
	$e->log = new Test\Logger();
	$e->settings = new SettingsService($e->uc, $e->jobs, $e->cfg);
	$e->sync = new SyncService($e->cal, $e->card, $e->bs, $e->settings, new EventBuilder(),
		$e->gm, $e->um, $e->cfg, $e->lock, $e->jobs, $e->log);
	$e->enable = function (string $uid, array $books) use ($e): void {
		$e->uc->setValueString($uid, 'contact_to_dates', 'settings', json_encode(
			['enabled' => true, 'addressbooks' => $books]));
	};
	return $e;
}
function card(string $uid, string $bday, string $name = 'X'): string { return "UID:$uid;BDAY:$bday;NAME:$name"; }

// ─── SyncPlan (reine Logik) ────────────────────────────────────────────────

test('Plan: anlegen, unverändert, ändern, löschen', function () {
	[$x, $y, $z, $n] = array_map(fn ($c) => SyncPlan::prefix(1, "$c.vcf") . '.ics', ['x', 'y', 'z', 'n']);
	$p = SyncPlan::compute([$x => md5('A'), $y => md5('alt'), $z => 'egal'], [$x => 'A', $y => 'B', $n => 'neu'], '', []);
	eq([$z], $p['delete']);
	eq([$y => 'B'], $p['update']);
	eq([$n => 'neu'], $p['create']);
});

test('Plan: geschützte Prefixe werden weder gelöscht noch geändert', function () {
	$kaputt = SyncPlan::prefix(1, 'kaputt.vcf');
	$gut = SyncPlan::prefix(1, 'gut.vcf') . '.ics';
	$p = SyncPlan::compute([$kaputt . '.ics' => 'e1', $gut => 'e2'], [], '', [$kaputt]);
	eq([$gut], $p['delete']);
});

test('Plan: Bereich (scope) – Objekte außerhalb bleiben unberührt', function () {
	$a = SyncPlan::prefix(1, 'a.vcf') . '.ics';
	$b = SyncPlan::prefix(2, 'b.vcf') . '.ics';
	$p = SyncPlan::compute([$a => 'e', $b => 'e'], [], SyncPlan::bookPrefix(1), []);
	eq([$a], $p['delete']);
});

test('Plan: Prefix hat feste Länge → keine Kollision abc / abc-def', function () {
	$p1 = SyncPlan::prefix(1, 'abc.vcf');
	$p2 = SyncPlan::prefix(1, 'abc-def.vcf');
	ok(!str_starts_with($p2, $p1), 'Prefix von abc ist Anfang von abc-def');
	eq(strlen($p1), strlen($p2), 'Länge');
});

test('Plan: UID auch aus gefalteter Zeile', function () {
	$ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:sehr-lange-uid-die-\r\n umgebrochen-wurde\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
	eq('sehr-lange-uid-die-umgebrochen-wurde', SyncPlan::extractUid($ics));
});

test('Plan: dedupeByUid – erster gewinnt', function () {
	$mk = fn ($u) => "BEGIN:VEVENT\r\nUID:$u\r\nEND:VEVENT";
	$r = SyncPlan::dedupeByUid(['ab1-x' => $mk('u1'), 'ab2-y' => $mk('u1'), 'ab2-z' => $mk('u2')]);
	eq(['ab1-x', 'ab2-z'], array_keys($r));
});

// ─── Voll-Abgleich ─────────────────────────────────────────────────────────

test('Voll-Abgleich legt an; zweiter Lauf schreibt nichts (idempotent)', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01'), 'b.vcf' => card('ub', '1990-02-02')];
	($e->enable)('alice', [1]);
	$st = $e->sync->syncUser('alice');
	eq(2, count($e->cal->objectsOf('alice')));
	eq('ok', $st['state']);
	$w = $e->cal->writes;
	$e->sync->syncUser('alice');
	eq($w, $e->cal->writes, 'Schreibvorgänge im 2. Lauf');
});

test('Fehlerhafte Karte: andere werden abgeglichen, ihr alter Termin bleibt', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01'), 'b.vcf' => card('ub', '1990-02-02')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$good = $e->settings->getStatus('alice')['lastSuccess'];

	// b wird kaputt, a ändert sich
	$e->card->cards[1]['b.vcf'] = 'FAIL';
	$e->card->cards[1]['a.vcf'] = card('ua', '1980-01-05');
	$st = $e->sync->syncUser('alice');

	$objs = $e->cal->objectsOf('alice');
	eq(2, count($objs), 'Termin der kaputten Karte erhalten');
	ok(str_contains($objs[SyncPlan::prefix(1, 'a.vcf') . '.ics'], '1980-01-05'), 'a aktualisiert');
	ok(str_contains($objs[SyncPlan::prefix(1, 'b.vcf') . '.ics'], '1990-02-02'), 'b alter Stand');
	eq('partial', $st['state']);
	eq(1, $st['contactsFailed']);
	eq($good, $st['lastSuccess'], 'lastSuccess NICHT überschrieben');
	ok(!str_contains((string)$st['lastError'], '1990'), 'keine Kontaktdaten in lastError');

	// repariert → nächster Lauf wieder sauber
	$e->card->cards[1]['b.vcf'] = card('ub', '1990-02-09');
	$st = $e->sync->syncUser('alice');
	eq('ok', $st['state']);
	eq(null, $st['lastError']);
	ok(str_contains($e->cal->objectsOf('alice')[SyncPlan::prefix(1, 'b.vcf') . '.ics'], '1990-02-09'), 'b neu versucht');
});

test('Nicht lesbares Adressbuch: dessen Termine bleiben, anderes Buch läuft', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->addBook(2, 'alice', 'b');
	$e->card->cards[1] = ['x.vcf' => card('u1', '1980-01-01')];
	$e->card->cards[2] = ['y.vcf' => card('u2', '1980-01-02')];
	($e->enable)('alice', [1, 2]);
	$e->sync->syncUser('alice');
	$e->card->brokenBooks = [1];
	$e->card->cards[2]['z.vcf'] = card('u3', '1980-01-03');
	$st = $e->sync->syncUser('alice');
	eq(3, count($e->cal->objectsOf('alice')));
	eq('partial', $st['state']);
});

// ─── Geteilte Adressbücher ──────────────────────────────────────────────────

test('Geteilt: Live-Änderung und Voll-Abgleich erzeugen DIESELBE Objekt-URI', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->share(1, 'principals/users/bob');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('bob', [1]);
	$e->sync->syncUser('bob');
	$e->card->cards[1]['a.vcf'] = card('ua', '1980-03-03');
	$e->sync->onCardChanged(1, 'a.vcf', $e->card->cards[1]['a.vcf']);
	$objs = $e->cal->objectsOf('bob');
	eq(1, count($objs), 'kein Duplikat');
	ok(str_contains(array_values($objs)[0], '1980-03-03'), 'aktualisiert');
	eq([], $e->cal->objectsOf('alice'), 'alice hat App nicht aktiv');
});

test('Gruppenfreigabe: alle aktiven Gruppenmitglieder bekommen die Änderung', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->share(1, 'principals/groups/family');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('bob', [1]);
	($e->enable)('carol', [1]);
	$e->sync->onCardChanged(1, 'a.vcf', $e->card->cards[1]['a.vcf']);
	eq(1, count($e->cal->objectsOf('bob')));
	eq(1, count($e->cal->objectsOf('carol')));
});

test('Freigabe entzogen: Voll-Abgleich eingeplant und Termine entfernt', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->share(1, 'principals/users/bob');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('bob', [1]);
	$e->sync->syncUser('bob');
	$e->card->unshare(1, 'principals/users/bob');
	$e->jobs->clear();
	// Event liefert entzogene Freigaben (z. B. getRemoved)
	$e->sync->onStructureChanged([1], [['principals/users/bob']]);
	eq(['bob'], $e->jobs->uids());
	$e->sync->syncUser('bob');
	eq([], $e->cal->objectsOf('bob'));
});

test('Adressbuch gelöscht: Betroffene aus Event-Daten, Termine entfernt', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->share(1, 'principals/users/bob');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	($e->enable)('bob', [1]);
	$e->sync->syncUser('alice');
	$e->sync->syncUser('bob');
	$shares = $e->card->getShares(1);
	unset($e->card->books[1], $e->card->cards[1], $e->card->shares[1]);   // Buch weg
	$e->jobs->clear();
	$e->sync->onStructureChanged([], [['principals/users/alice'], $shares]);
	eq(['alice', 'bob'], $e->jobs->uids());
	$e->sync->syncUser('alice');
	$e->sync->syncUser('bob');
	eq([], $e->cal->objectsOf('alice'));
	eq([], $e->cal->objectsOf('bob'));
});

test('Event ohne verwertbare Daten → alle aktiven Nutzer werden abgeglichen', function () {
	$e = env();
	($e->enable)('alice', []);
	($e->enable)('carol', []);
	$e->sync->onStructureChanged([], []);
	eq(['alice', 'carol'], $e->jobs->uids());
});

// ─── Verschieben ────────────────────────────────────────────────────────────

test('Verschieben zwischen zwei gewählten Büchern: alt weg, neu da, kein Duplikat', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->addBook(2, 'alice', 'b');
	$e->card->cards[1] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1, 2]);
	$e->sync->syncUser('alice');
	$e->card->cards[2]['x.vcf'] = $e->card->cards[1]['x.vcf'];
	unset($e->card->cards[1]['x.vcf']);
	$e->sync->onStructureChanged([1, 2], []);
	$e->sync->syncUser('alice');
	eq([SyncPlan::prefix(2, 'x.vcf') . '.ics'], array_keys($e->cal->objectsOf('alice')));
});

test('Verschieben in NICHT gewähltes Buch: Termin verschwindet', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->addBook(2, 'alice', 'privat');
	$e->card->cards[1] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$e->card->cards[2]['x.vcf'] = $e->card->cards[1]['x.vcf'];
	unset($e->card->cards[1]['x.vcf']);
	$e->sync->onStructureChanged([1, 2], []);
	$e->sync->syncUser('alice');
	eq([], $e->cal->objectsOf('alice'));
});

test('Verschieben aus nicht gewähltem in gewähltes Buch: Termin erscheint', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->addBook(2, 'alice', 'privat');
	$e->card->cards[2] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	eq([], $e->cal->objectsOf('alice'));
	$e->card->cards[1]['x.vcf'] = $e->card->cards[2]['x.vcf'];
	unset($e->card->cards[2]['x.vcf']);
	$e->sync->onStructureChanged([1, 2], []);
	$e->sync->syncUser('alice');
	eq(1, count($e->cal->objectsOf('alice')));
});

// ─── UID-Konflikte ───────────────────────────────────────────────────────────

test('Gleiche UID in zwei Büchern: kleinere Adressbuch-ID gewinnt', function () {
	$e = env();
	$e->card->addBook(2, 'alice', 'b');
	$e->card->addBook(1, 'alice', 'a');   // absichtlich später angelegt
	$e->card->cards[2] = ['y.vcf' => card('gleich', '1980-01-02', 'B')];
	$e->card->cards[1] = ['x.vcf' => card('gleich', '1980-01-01', 'A')];
	($e->enable)('alice', [1, 2]);
	$e->sync->syncUser('alice');
	eq([SyncPlan::prefix(1, 'x.vcf') . '.ics'], array_keys($e->cal->objectsOf('alice')));
});

test('Live: Konflikt-Gewinner kommt später → Voll-Abgleich ersetzt (erst löschen, dann anlegen)', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->addBook(2, 'alice', 'b');
	$e->card->cards[2] = ['y.vcf' => card('gleich', '1980-01-02', 'B')];
	($e->enable)('alice', [1, 2]);
	$e->sync->syncUser('alice');
	$e->jobs->clear();
	$e->card->cards[1]['x.vcf'] = card('gleich', '1980-01-01', 'A');
	$e->sync->onCardChanged(1, 'x.vcf', $e->card->cards[1]['x.vcf']);
	eq(['alice'], $e->jobs->uids(), 'Konflikt → Voll-Abgleich eingeplant');
	$st = $e->sync->syncUser('alice');
	eq([SyncPlan::prefix(1, 'x.vcf') . '.ics'], array_keys($e->cal->objectsOf('alice')));
	eq('ok', $st['state'], 'keine Schreibfehler');
});

test('Gewinner gelöscht → Voll-Abgleich bringt den anderen zurück', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->addBook(2, 'alice', 'b');
	$e->card->cards[1] = ['x.vcf' => card('gleich', '1980-01-01', 'A')];
	$e->card->cards[2] = ['y.vcf' => card('gleich', '1980-01-02', 'B')];
	($e->enable)('alice', [1, 2]);
	$e->sync->syncUser('alice');
	$e->jobs->clear();
	unset($e->card->cards[1]['x.vcf']);
	$e->sync->onCardDeleted(1, 'x.vcf');
	eq(['alice'], $e->jobs->uids());
	$e->sync->syncUser('alice');
	eq([SyncPlan::prefix(2, 'y.vcf') . '.ics'], array_keys($e->cal->objectsOf('alice')));
});

// ─── Sperren / parallele Abläufe ──────────────────────────────────────────

test('Sperre belegt: Live-Änderung schreibt nicht, plant Voll-Abgleich', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->cards[1] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->jobs->clear();
	$e->lock->held['contact_to_dates/sync/alice'] = true;          // anderer Prozess läuft
	$e->sync->onCardChanged(1, 'x.vcf', $e->card->cards[1]['x.vcf']);
	eq([], $e->cal->objectsOf('alice'));
	eq(['alice'], $e->jobs->uids());
	eq(null, $e->sync->syncUser('alice'), 'Voll-Abgleich gesperrt → null');
	unset($e->lock->held['contact_to_dates/sync/alice']);
	$e->sync->syncUser('alice');
	eq(1, count($e->cal->objectsOf('alice')));
});

test('Sperre wird auch bei Exception freigegeben', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	($e->enable)('alice', [1]);
	$e->cal->failCreateCalendar = true;
	throws(fn () => $e->sync->syncUser('alice'), RuntimeException::class, 'Kalender nicht anlegbar');
	eq([], $e->lock->held, 'Sperre freigegeben');
	$e->cal->failCreateCalendar = false;
	eq('ok', $e->sync->syncUser('alice')['state']);
});

test('Kaputte Karte im Live-Pfad: nichts gelöscht, kein Absturz', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->cards[1] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$e->sync->onCardChanged(1, 'x.vcf', 'FAIL');
	eq(1, count($e->cal->objectsOf('alice')));
	eq([], $e->lock->held);
});

// ─── Ein-/Ausschalten und eingebauter Kalender ──────────────────────────

test('Aktivieren schaltet eingebauten Kalender nur für den Nutzer ab; Deaktivieren stellt ihn wieder her', function () {
	$e = env();
	$e->cal->createCalendar('principals/users/alice', 'contact_birthdays', []);
	$e->cal->createCalendar('principals/users/bob', 'contact_birthdays', []);
	($e->enable)('alice', []);
	$e->sync->syncUser('alice');
	eq('no', $e->cfg->getUserValue('alice', 'dav', 'generateBirthdayCalendar', 'yes'));
	eq(null, $e->cal->getCalendarByUri('principals/users/alice', 'contact_birthdays'));
	ok($e->cal->getCalendarByUri('principals/users/bob', 'contact_birthdays') !== null, 'bob unberührt');

	$e->uc->setValueString('alice', 'contact_to_dates', 'settings', json_encode(['enabled' => false]));
	$e->sync->syncUser('alice');
	eq('yes', $e->cfg->getUserValue('alice', 'dav', 'generateBirthdayCalendar', 'x'));
	eq(['alice'], $e->bs->synced, 'eingebauter Kalender neu aufgebaut');
	ok(calGone($e, 'alice'), 'App-Kalender weg (Papierkorb)');
});

test('Hatte der Nutzer den eingebauten Kalender schon aus, bleibt er aus', function () {
	$e = env();
	$e->cfg->setUserValue('alice', 'dav', 'generateBirthdayCalendar', 'no');
	($e->enable)('alice', []);
	$e->sync->syncUser('alice');
	$e->uc->setValueString('alice', 'contact_to_dates', 'settings', json_encode(['enabled' => false]));
	$e->sync->syncUser('alice');
	eq('no', $e->cfg->getUserValue('alice', 'dav', 'generateBirthdayCalendar', 'x'));
	eq([], $e->bs->synced);
});

test('Unbekannter Nutzer: kein Abgleich', function () {
	$e = env();
	eq(null, $e->sync->syncUser('mallory'));
	eq([], $e->cal->calendars);
});

// ─── Einstellungen validieren ───────────────────────────────────────────

test('Validierung: gültige Eingabe, fremde IDs verworfen, Job eingeplant', function () {
	$e = env();
	$s = $e->settings->set('alice', ['enabled' => true, 'addressbooks' => [1, 99], 'reminder' => '-PT15H',
		'types' => ['BDAY' => ['mode' => 'yearly', 'template' => '{nickname|firstname} [({age})]'], 'X-ABDATE' => ['enabled' => false]]], [1, 2]);
	eq([1], $s['addressbooks']);
	eq(false, $s['types']['X-ABDATE']['enabled']);
	eq('yearly', $s['types']['BDAY']['mode']);
	eq(true, $s['types']['ANNIVERSARY']['enabled'], 'nicht angegebene Werte bleiben');
	eq(['alice'], $e->jobs->uids());
});

test('Validierung: ungültige Eingaben → InvalidArgumentException (HTTP 400)', function () {
	$e = env();
	$bad = [
		'String statt bool' => ['enabled' => 'false'],
		'unbekannter Schlüssel' => ['admin' => true],
		'ID als String' => ['addressbooks' => ['1']],
		'negative ID' => ['addressbooks' => [-1]],
		'kein Array' => 'enabled',
		'unbekannte Datumsart' => ['types' => ['EVIL' => ['enabled' => true]]],
		'enabled nicht bool' => ['types' => ['BDAY' => ['enabled' => 1]]],
		'unbekannte Option' => ['types' => ['BDAY' => ['color' => 'red']]],
		'falscher Modus' => ['types' => ['BDAY' => ['mode' => 'weekly']]],
		'unbekanntes Token' => ['types' => ['BDAY' => ['template' => '{password}']]],
		'verschachtelte Gruppe' => ['types' => ['BDAY' => ['template' => '[a [b]]']]],
		'leere Vorlage' => ['types' => ['BDAY' => ['template' => '']]],
		'mehrzeilig' => ['types' => ['BDAY' => ['template' => "a\nb"]]],
		'yearsAhead 0' => ['yearsAhead' => 0],
		'yearsAhead 9' => ['yearsAhead' => 9],
		'altes Schema fields' => ['fields' => ['BDAY' => true]],
		'Erinnerung' => ['reminder' => '-P100Y'],
		'zu viele IDs' => ['addressbooks' => range(1, 501)],
	];
	foreach ($bad as $name => $input) {
		throws(fn () => $e->settings->set('alice', $input, [1]), InvalidArgumentException::class, $name);
	}
	eq([], $e->jobs->uids(), 'bei Fehler nichts gespeichert/eingeplant');
});


// ─── 0.2.1 ───────────────────────────────────────────────────────────────

test('0.2.1 Leere UID gilt als fehlend', function () {
	$cases = [
		"BEGIN:VCARD\r\nUID:abc\r\nEND:VCARD" => true,
		"BEGIN:VCARD\r\nUID;VALUE=TEXT:abc\r\nEND:VCARD" => true,
		"BEGIN:VCARD\r\nuid:abc\r\nEND:VCARD" => true,
		"BEGIN:VCARD\r\nUID:\r\n abc\r\nEND:VCARD" => true,          // gefaltet
		"BEGIN:VCARD\r\nUID:\r\nEND:VCARD" => false,
		"BEGIN:VCARD\r\nUID:   \r\nEND:VCARD" => false,
		"BEGIN:VCARD\r\nFN:Max\r\nEND:VCARD" => false,
		"BEGIN:VCARD\r\nX-UID:abc\r\nEND:VCARD" => false,
		"BEGIN:VCARD\r\nNOTE:UID:abc\r\nEND:VCARD" => false,          // nur am Zeilenanfang
	];
	foreach ($cases as $card => $expected) {
		eq($expected, VCardUid::hasUsable($card), json_encode($card));
	}
});

test('0.2.1 Löschfehler beim Kontakt-Löschen → Voll-Abgleich (auch bei nur 1 Adressbuch)', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->cards[1] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$e->jobs->clear();
	unset($e->card->cards[1]['x.vcf']);
	$e->cal->failDelete = true;
	$e->sync->onCardDeleted(1, 'x.vcf');
	eq(['alice'], $e->jobs->uids(), 'Wiederholung eingeplant');
	eq(1, count($e->cal->objectsOf('alice')), 'Termin noch da');
	// Voll-Abgleich bei weiter gestörter DB → Status zeigt Schreibfehler
	$st = $e->sync->syncUser('alice');
	eq('partial', $st['state']);
	eq(0, $st['contactsFailed']);
	eq(1, $st['writeFailures']);
	// DB wieder ok → bereinigt
	$e->cal->failDelete = false;
	$st = $e->sync->syncUser('alice');
	eq('ok', $st['state']);
	eq([], $e->cal->objectsOf('alice'));
});

test('0.2.1 Nur 1 Adressbuch, Löschen ok → kein unnötiger Voll-Abgleich', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->cards[1] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$e->jobs->clear();
	unset($e->card->cards[1]['x.vcf']);
	$e->sync->onCardDeleted(1, 'x.vcf');
	eq([], $e->jobs->uids());
	eq([], $e->cal->objectsOf('alice'));
});

test('0.2.1 Fehlgeschlagener Live-Abgleich erscheint im Status', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->cards[1] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$ok = $e->settings->getStatus('alice')['lastSuccess'];
	$e->sync->onCardChanged(1, 'x.vcf', 'FAIL;BDAY:1990-12-24');
	$st = $e->settings->getStatus('alice');
	eq('partial', $st['state']);
	ok(str_contains((string)$st['lastError'], 'RuntimeException'), 'Fehlerart genannt');
	eq($ok, $st['lastSuccess'], 'lastSuccess unverändert');
});

test('0.2.1 Logs und Status enthalten keine Kontaktdaten, auch wenn die Exception sie enthält', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->cards[1] = ['x.vcf' => 'FAIL;NAME:Geheim;BDAY:1990-12-24', 'y.vcf' => card('uy', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$e->sync->onCardChanged(1, 'x.vcf', $e->card->cards[1]['x.vcf']);
	$dump = json_encode($e->log->lines) . json_encode($e->settings->getStatus('alice'));
	ok(count($e->log->lines) >= 2, 'es wurde geloggt');
	ok(!str_contains($dump, 'Geheim') && !str_contains($dump, '1990-12-24'), 'keine Kontaktdaten: ' . $dump);
	foreach ($e->log->lines as [, , $ctx]) {
		ok(!array_key_exists('exception', $ctx), 'kein Exception-Objekt im Log');
		ok(isset($ctx['errorType'], $ctx['origin']), 'Fehlerart und Codestelle vorhanden');
	}
});

test('0.2.1 Terminzahl im Status nach UID-Bereinigung', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->addBook(2, 'alice', 'b');
	$e->card->cards[1] = ['x.vcf' => card('gleich', '1980-01-01')];
	$e->card->cards[2] = ['y.vcf' => card('gleich', '1980-01-02'), 'z.vcf' => card('anders', '1980-01-03')];
	($e->enable)('alice', [1, 2]);
	$st = $e->sync->syncUser('alice');
	eq(2, $st['events']);
	eq(3, $st['contactsOk']);
});


// ─── 0.3.0 ───────────────────────────────────────────────────────────────

test('0.3.0 Händische Einträge im Kalender bleiben beim Voll-Abgleich erhalten', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'a');
	$e->card->cards[1] = ['x.vcf' => card('ux', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$cal = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates');
	$e->cal->objects[$cal['id']]['meine-party.ics'] = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:party\r\nEND:VEVENT\r\nEND:VCALENDAR";
	$e->cal->objects[$cal['id']]['ab1-handgemacht.ics'] = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:h2\r\nEND:VEVENT\r\nEND:VCALENDAR";
	unset($e->card->cards[1]['x.vcf']);
	$e->sync->syncUser('alice');
	eq(['meine-party.ics', 'ab1-handgemacht.ics'], array_keys($e->cal->objectsOf('alice')),
		'nur der generierte Termin entfernt; auch ab1-… ohne 32-Hex-Muster bleibt');
});

test('0.3.0 isOwned erkennt nur App-Objekte', function () {
	ok(SyncPlan::isOwned(SyncPlan::prefix(12, 'a.vcf') . '-anniversary-2027.ics'), 'App-Objekt');
	ok(!SyncPlan::isOwned('meine-party.ics'), 'fremd');
	ok(!SyncPlan::isOwned('ab1-abc.ics'), 'kein Hash');
	ok(!SyncPlan::isOwned('xab1-' . md5('a') . '.ics'), 'nicht am Anfang');
});

test('0.3.0 Titelvorlage: Tokens, Rückfall, optionale Gruppen', function () {
	$v = ['name' => 'Max Muster', 'firstname' => 'Max', 'lastname' => 'Muster', 'nickname' => '', 'year' => '1980', 'age' => '46', 'ordinal' => '46.', 'label' => ''];
	eq('🎂 Max Muster (46)', TitleRenderer::render('🎂 {nickname|firstname} {lastname}[ ({age})]', $v));
	eq('🎂 Maxi Muster (46)', TitleRenderer::render('🎂 {nickname|firstname} {lastname}[ ({age})]', ['nickname' => 'Maxi'] + $v));
	eq('🎂 Max Muster', TitleRenderer::render('🎂 {name}[ wird {age}]', ['age' => ''] + $v), 'Gruppe entfällt');
	eq('🎂 Max Muster wird 46 (*1980)', TitleRenderer::render('🎂 {name}[ wird {age}][ (*{year})]', $v));
	eq('🎂 Max', TitleRenderer::render('🎂 {firstname} {nickname}', $v), 'leeres Token, Leerzeichen aufgeräumt');
	eq('Firma GmbH', TitleRenderer::render('{nickname|firstname|name}', ['name' => 'Firma GmbH']), 'Firmenkontakt ohne Vorname');
});

test('0.3.0 Vorlagen-Prüfung', function () {
	eq(null, TitleRenderer::validate('🎂 {nickname|firstname} {lastname}[ ({age})][ *{year}]'));
	ok(TitleRenderer::validate('{foo}') !== null, 'unbekanntes Token');
	ok(TitleRenderer::validate('[a') !== null, 'offene Gruppe');
	ok(TitleRenderer::validate('a]') !== null, 'schließende Klammer');
	ok(TitleRenderer::validate('[a[b]]') !== null, 'verschachtelt');
	ok(TitleRenderer::validate('{name') !== null, 'offenes Token');
	ok(TitleRenderer::validate(str_repeat('x', 201)) !== null, 'zu lang');
	foreach (Defaults::TYPES as $t) {
		eq(null, TitleRenderer::validate(Defaults::templates('de')[$t]), "Standard de $t");
		eq(null, TitleRenderer::validate(Defaults::templates('en')[$t]), "Standard en $t");
	}
});

test('0.3.0 Ordinalzahlen de/en', function () {
	eq('22.', TitleRenderer::ordinal(22, 'de'));
	eq('22.', TitleRenderer::ordinal(22, 'de_DE'));
	foreach ([1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 11 => '11th', 12 => '12th', 13 => '13th', 21 => '21st', 22 => '22nd', 101 => '101st', 111 => '111th'] as $n => $x) {
		eq($x, TitleRenderer::ordinal($n, 'en'), "en $n");
	}
	eq('3rd', TitleRenderer::ordinal(3, 'fr'), 'unbekannte Sprache → Englisch');
});

test('0.3.0 Datumserkennung', function () {
	eq(['year' => 1980, 'month' => 5, 'day' => 17], DateParts::parse('1980-05-17'));
	eq(['year' => 1980, 'month' => 5, 'day' => 17], DateParts::parse('19800517'));
	eq(['year' => 1980, 'month' => 5, 'day' => 17], DateParts::parse('1980-05-17T00:00:00Z'));
	eq(['year' => null, 'month' => 5, 'day' => 17], DateParts::parse('--0517'));
	eq(['year' => null, 'month' => 5, 'day' => 17], DateParts::parse('--05-17'));
	eq(['year' => null, 'month' => 11, 'day' => 2], DateParts::parse('1604-11-02'), 'Apple 1604');
	eq(['year' => null, 'month' => 11, 'day' => 2], DateParts::parse('1990-11-02', true), 'X-APPLE-OMIT-YEAR');
	eq(['year' => null, 'month' => 2, 'day' => 29], DateParts::parse('--0229'), '29.02. ohne Jahr gültig');
	eq(null, DateParts::parse('1981-02-29'), 'kein Schaltjahr');
	eq(null, DateParts::parse('Geburtstag'));
	eq('20270228', DateParts::inYear(['year' => 1996, 'month' => 2, 'day' => 29], 2027));
	eq('20280229', DateParts::inYear(['year' => 1996, 'month' => 2, 'day' => 29], 2028));
});

test('0.3.0 Standardvorlagen folgen der Nutzersprache, bis gespeichert wird', function () {
	$e = env();
	$e->cfg->setUserValue('alice', 'core', 'lang', 'de');
	ok(str_contains($e->settings->get('alice')['types']['BDAY']['template'], 'wird'), 'deutsch');
	$e->cfg->setUserValue('alice', 'core', 'lang', 'fr');
	ok(str_contains($e->settings->get('alice')['types']['BDAY']['template'], 'turns'), 'fr ohne Server-Standard → Englisch');
	$e->settings->set('alice', ['types' => ['BDAY' => ['template' => 'X {name}']]], []);
	$e->cfg->setUserValue('alice', 'core', 'lang', 'de');
	eq('X {name}', $e->settings->get('alice')['types']['BDAY']['template'], 'gespeichert = fest');
});

test('0.3.2 {label} für alle Datumsarten in den Standardvorlagen', function () {
	$v = ['name' => 'Max Muster', 'year' => '2004'];
	eq('💍 Max Muster – 22. Jahrestag (seit 2004)', TitleRenderer::render(Defaults::templates('de')['ANNIVERSARY'],
		$v + ['label' => Defaults::typeLabel('ANNIVERSARY', 'de'), 'ordinal' => '22.', 'age' => '22']));
	eq('💍 Max Muster – Jahrestag (seit 2004)', TitleRenderer::render(Defaults::templates('de')['ANNIVERSARY'],
		$v + ['label' => 'Jahrestag', 'ordinal' => '', 'age' => '']), 'wiederkehrend ohne Ordnungszahl');
	eq('✝ Max Muster – 3rd anniversary of death (d. 2004)', TitleRenderer::render(Defaults::templates('en')['DEATHDATE'],
		$v + ['label' => Defaults::typeLabel('DEATHDATE', 'en'), 'ordinal' => '3rd', 'age' => '3']));
	eq(Defaults::typeLabel('ANNIVERSARY', 'de'), Defaults::appleLabel('Anniversary', 'de'), 'Apple-Anniversary = Jahrestag');
});

test('0.3.1 Sprachwahl wie Nextcloud: force → Nutzer → Server-Standard → Englisch', function () {
	$e = env();
	eq('en', $e->settings->language('bob'), 'nichts gesetzt');
	$e->cfg->system['default_language'] = 'de';
	eq('de', $e->settings->language('bob'), 'Server-Standard');
	$e->cfg->setUserValue('bob', 'core', 'lang', 'fr');
	eq('de', $e->settings->language('bob'), 'fr nicht übersetzt → Server-Standard de (wie die Oberfläche)');
	$e->cfg->setUserValue('bob', 'core', 'lang', 'en_GB');
	eq('en_GB', $e->settings->language('bob'), 'Nutzersprache vor Server-Standard');
	$e->cfg->setUserValue('bob', 'core', 'lang', 'de_DE');
	eq('de_DE', $e->settings->language('bob'));
	$e->cfg->system['force_language'] = 'en';
	eq('en', $e->settings->language('bob'), 'force_language gewinnt');
	$e->cfg->system['force_language'] = false;
	$e->cfg->system['default_language'] = 'es';
	$e->cfg->setUserValue('bob', 'core', 'lang', 'fr');
	eq('en', $e->settings->language('bob'), 'weder Nutzer- noch Serversprache übersetzt → Englisch');
	ok(str_contains($e->settings->get('bob')['types']['BDAY']['template'], 'turns'), 'Vorlage passend');
});

// ─── 0.4.0 Etiketten-Zuordnung und Zusammenführen ──────────────────────────

test('0.4.0 Etiketten vereinheitlichen: Variantenzeichen, Leerraum, Groß/Klein', function () {
	$k = LabelMap::key('✝ Hannes');
	eq($k, LabelMap::key("✝\u{FE0F} Hannes"), 'mit Variantenzeichen');
	eq($k, LabelMap::key('  ✝   hannes '), 'Leerraum + klein');
	eq($k, LabelMap::key("✝\u{200B} Hannes"), 'Nullbreiten-Leerzeichen');
	eq('✝ Hannes', LabelMap::normalize("✝\u{FE0F}  Hannes"), 'Anzeige behält Groß/Klein');
	eq('Anniversary', LabelMap::normalize('_$!<Anniversary>!$_'), 'Apple-Standardlabel');
	if (class_exists(Normalizer::class)) {   // intl ist optional; ohne intl entfällt nur dieser Schritt
		eq(LabelMap::key("\u{00E9}"), LabelMap::key("e\u{0301}"), 'Unicode NFC (é zusammengesetzt = zerlegt)');
	}
	ok(LabelMap::key('Namenstag') !== LabelMap::key('Namenstag 2'), 'verschiedene bleiben verschieden');
});

test('0.4.0 Etiketten aus Karte lesen (ohne sabre)', function () {
	$card = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Gerti Huber\r\n"
		. "item1.X-ABDATE;type=pref:2019-03-04\r\nITEM1.X-ABLabel:✝ Han\r\n nes\r\n"   // gefaltet, Gruppe groß
		. "item2.X-ABDATE:2004-08-12\r\n" . 'item2.X-ABLabel:_$!<Anniversary>!$_' . "\r\n"
		. "item3.X-ABDATE:2010-01-01\r\n"                                                // ohne Etikett
		. "item4.X-ABLabel:Nur Etikett\r\n"                                              // ohne Datum
		. "item5.EMAIL:x@y\r\nitem5.X-ABLabel:Arbeit\r\n"                                // anderes Feld
		. "item6.X-ABDATE:2001-02-03\r\nitem6.X-ABLabel:Treffen\\, erstes\r\n"
		. "END:VCARD\r\n";
	eq(['✝ Hannes', 'Anniversary', 'Other', 'Treffen, erstes'], LabelMap::labelsInCard($card));
});

test('0.4.0 Zuordnung: Standard wie bisher, gespeicherte Zuordnung gewinnt', function () {
	eq(['type' => 'ANNIVERSARY', 'asTitle' => false, 'assigned' => false], LabelMap::resolve('Anniversary', []));
	eq(['type' => 'X-ABDATE', 'asTitle' => false, 'assigned' => false], LabelMap::resolve('✝ Hannes', []));
	$map = LabelMap::validate(['✝ Hannes' => ['type' => 'DEATHDATE', 'asTitle' => true]]);
	eq(['type' => 'DEATHDATE', 'asTitle' => true, 'assigned' => true], LabelMap::resolve("✝\u{FE0F} hannes", $map));
	eq('X-ABDATE', LabelMap::resolve('✝ Mama', $map)['type'], 'andere Etiketten unberührt');
	eq('X-ABDATE', LabelMap::resolve('x', ['x' => ['type' => 'Unsinn']])['type'], 'kaputter Eintrag → Standard');
});

test('0.4.0 Vorschläge nach erstem Zeichen', function () {
	eq('DEATHDATE', LabelMap::suggest('✝ Hannes'));
	eq('DEATHDATE', LabelMap::suggest("✝\u{FE0F} Mama"));
	eq('DEATHDATE', LabelMap::suggest('† Opa'));
	eq('BDAY', LabelMap::suggest('🎂 zweiter Geburtstag'));
	eq('ANNIVERSARY', LabelMap::suggest('💍 Hochzeit'));
	eq(null, LabelMap::suggest('Namenstag'));
});

test('0.4.0 Zuordnung prüfen: ungültige Eingaben', function () {
	throws(fn () => LabelMap::validate('x'), InvalidArgumentException::class, 'kein Objekt');
	throws(fn () => LabelMap::validate([['type' => 'BDAY']]), InvalidArgumentException::class, 'Liste');
	throws(fn () => LabelMap::validate(['a' => ['type' => 'FOO']]), InvalidArgumentException::class, 'Typ');
	throws(fn () => LabelMap::validate(['a' => ['type' => 'BDAY', 'asTitle' => 'ja']]), InvalidArgumentException::class, 'asTitle');
	throws(fn () => LabelMap::validate(['a' => ['type' => 'BDAY', 'x' => 1]]), InvalidArgumentException::class, 'Zusatzfeld');
	throws(fn () => LabelMap::validate([' ' => ['type' => 'BDAY']]), InvalidArgumentException::class, 'leer');
	eq([], LabelMap::validate([]), 'leer ist erlaubt');
	eq(['ignore'], array_column(LabelMap::validate(['Andere' => ['type' => 'ignore']]), 'type'));
});

test('0.4.0 Einstellungen: labels speichern, Standard leer, Altbestand ohne labels', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	eq([], $e->settings->get('alice')['labels']);
	$s = $e->settings->set('alice', ['labels' => ["✝\u{FE0F} Hannes" => ['type' => 'DEATHDATE']]], [1]);
	eq(['✝ hannes' => ['type' => 'DEATHDATE', 'asTitle' => false]], $s['labels']);
	eq($s['labels'], $e->settings->get('alice')['labels'], 'gespeichert');
	ok(in_array('alice', $e->jobs->uids(), true), 'Voll-Abgleich eingeplant');
	throws(fn () => $e->settings->set('alice', ['labels' => ['x' => ['type' => 'nein']]], [1]), InvalidArgumentException::class, 'ungültig');
	$e->uc->setValueString('bob', 'contact_to_dates', 'settings', json_encode(['enabled' => true, 'addressbooks' => [1]]));
	eq([], $e->settings->get('bob')['labels'], 'Einstellungen aus 0.3 ohne labels');
});

/** Kalender weg oder im Papierkorb (so löscht die App seit 0.6.0) */
function calGone($e, string $uid): bool {
	$c = $e->cal->getCalendarByUri('principals/users/' . $uid, 'contact_to_dates');
	return $c === null || !empty($c['{http://nextcloud.com/ns}deleted-at']);
}

function entry(string $type, ?string $date, bool $native, string $id): array {
	return ['type' => $type, 'date' => $date === null ? null : DateParts::parse($date), 'native' => $native, 'id' => $id];
}
function bases(array $groups): array { return array_map(fn ($g) => $g['base']['id'], $groups); }

test('0.4.0 Zusammenführen: Todestag iPhone + Nextcloud → ein Termin', function () {
	$g = DateMerge::merge([
		entry('DEATHDATE', '2019-03-04', true, 'nc'),
		entry('DEATHDATE', '2019-03-04', false, 'iphone'),
	]);
	eq(['nc'], bases($g), 'Nextcloud-Feld ist Basis (stabiler Objektname)');
	eq('iphone', $g[0]['label']['id'], 'Etikett vom iPhone');
	eq(2019, $g[0]['year']);
});

test('0.4.0 Zusammenführen: fehlendes Jahr passt, Basis ist der Eintrag mit Jahr', function () {
	$g = DateMerge::merge([
		entry('DEATHDATE', '--0304', true, 'nc-ohne-jahr'),
		entry('DEATHDATE', '2019-03-04', false, 'iphone'),
	]);
	eq(['iphone'], bases($g), 'Jahr schlägt Nextcloud-Feld');
	eq(2019, $g[0]['year']);
	$g = DateMerge::merge([
		entry('ANNIVERSARY', '1604-08-12', false, 'a'),
		entry('ANNIVERSARY', '2004-08-12', false, 'b'),
	]);
	eq(['b'], bases($g), 'Apple-Jahr 1604 = unbekannt');
});

test('0.4.0 Zusammenführen: was getrennt bleibt', function () {
	eq(2, count(DateMerge::merge([entry('BDAY', '2019-03-04', true, 'a'), entry('DEATHDATE', '2019-03-04', true, 'b')])), 'andere Datumsart, gleicher Tag und gleiches Jahr');
	eq(2, count(DateMerge::merge([entry('DEATHDATE', '2018-03-04', true, 'a'), entry('DEATHDATE', '2019-03-04', false, 'b')])), 'anderes Jahr');
	eq(2, count(DateMerge::merge([entry('DEATHDATE', '2019-03-04', true, 'a'), entry('DEATHDATE', '2019-03-05', false, 'b')])), 'anderer Tag');
	eq(2, count(DateMerge::merge([entry('X-ABDATE', null, false, 'a'), entry('X-ABDATE', null, false, 'b')])), 'unlesbares Datum');
	eq(['a', 'b', 'c'], bases(DateMerge::merge([entry('BDAY', '1980-01-01', true, 'a'), entry('X-ABDATE', '2010-01-01', false, 'b'),
		entry('X-ABDATE', '2011-02-02', false, 'c')])), 'Reihenfolge bleibt');
});

test('0.4.0 Zusammenführen: drei Einträge, Jahr nur bei einem', function () {
	$g = DateMerge::merge([
		entry('ANNIVERSARY', '--0812', true, 'nc'),
		entry('ANNIVERSARY', '1604-08-12', false, 'iphone1'),
		entry('ANNIVERSARY', '2004-08-12', false, 'iphone2'),
	]);
	eq(['iphone2'], bases($g));
	eq('iphone1', $g[0]['label']['id'], 'erstes iPhone-Etikett');
	eq(['iphone2', 'nc', 'iphone1'], array_column($g[0]['members'], 'id'), 'Ersatzreihenfolge: Jahr, dann Nextcloud, dann Lesereihenfolge');
});

test('0.4.1 Exakt gleiches Datum: „Andere“ vom iPhone geht im Nextcloud-Todestag auf', function () {
	$in = [entry('DEATHDATE', '2010-11-02', true, 'nc'), entry('X-ABDATE', '2010-11-02', false, 'andere')];
	eq(2, count(DateMerge::merge($in)), 'ohne Regel: zwei Termine (wie 0.4.0)');
	$g = DateMerge::merge($in, true);
	eq(['nc'], bases($g), 'ein Termin, Nextcloud-Datum ist Basis');
	eq(null, $g[0]['label'], 'allgemeines Etikett „Andere“ wird nicht für {label} genommen');
	eq(['nc', 'andere'], array_column($g[0]['members'], 'id'), 'iPhone-Datum bleibt als Ersatz');
});

test('0.4.1 Exakt gleiches Datum: was getrennt bleibt', function () {
	eq(2, count(DateMerge::merge([entry('DEATHDATE', '--1102', true, 'nc'), entry('X-ABDATE', '2010-11-02', false, 'a')], true)), 'Nextcloud ohne Jahr');
	eq(2, count(DateMerge::merge([entry('DEATHDATE', '2010-11-02', true, 'nc'), entry('X-ABDATE', '1604-11-02', false, 'a')], true)), 'iPhone ohne Jahr');
	eq(2, count(DateMerge::merge([entry('DEATHDATE', '--1102', true, 'nc'), entry('X-ABDATE', '1604-11-02', false, 'a')], true)), 'beide ohne Jahr');
	eq(2, count(DateMerge::merge([entry('DEATHDATE', '2010-11-02', true, 'nc'), entry('X-ABDATE', '2011-11-02', false, 'a')], true)), 'anderes Jahr');
	eq(2, count(DateMerge::merge([entry('DEATHDATE', '2010-11-02', false, 'i1'), entry('X-ABDATE', '2010-11-02', false, 'i2')], true)), 'nur iPhone-Daten, kein Nextcloud-Datum');
	eq(2, count(DateMerge::merge([entry('ANNIVERSARY', '2010-11-02', false, 'i'), entry('X-ABDATE', '2010-11-02', false, 'a')], true)), 'zugeordnetes iPhone-Datum zählt nicht als Nextcloud-Datum');
});

test('0.4.1 Exakt gleiches Datum: mit zugeordnetem Etikett in derselben Gruppe', function () {
	$g = DateMerge::merge([
		entry('DEATHDATE', '2010-11-02', true, 'nc'),
		entry('DEATHDATE', '2010-11-02', false, 'kreuz'),
		entry('X-ABDATE', '2010-11-02', false, 'andere'),
	], true);
	eq(1, count($g));
	eq('kreuz', $g[0]['label']['id'], 'zugeordnetes Etikett gewinnt, „Andere“ nicht');
});

test('0.4.1 Einstellung mergeExactDates: Standard an, prüfbar', function () {
	$e = env();
	eq(true, $e->settings->get('alice')['mergeExactDates']);
	eq(false, $e->settings->set('alice', ['mergeExactDates' => false], [])['mergeExactDates']);
	throws(fn () => $e->settings->set('alice', ['mergeExactDates' => 'ja'], []), InvalidArgumentException::class, 'kein bool');
});

test('0.4.2 {customlabel}: Kind mit eigenem Etikett auf der Karte eines Elternteils', function () {
	$tpl = '🎂 {customlabel|firstname} {lastname}: [{ordinal} ]Geburtstag[ (*{year})]';
	eq(null, TitleRenderer::validate($tpl));
	$max = ['firstname' => 'Max', 'lastname' => 'Muster', 'label' => 'Geburtstag', 'customlabel' => ''];
	eq('🎂 Max Muster: 46. Geburtstag (*1980)', TitleRenderer::render($tpl, $max + ['ordinal' => '46.', 'year' => '1980']));
	$moritz = ['customlabel' => 'Moritz', 'label' => 'Moritz'] + $max;
	eq('🎂 Moritz Muster: 13. Geburtstag (*2012)', TitleRenderer::render($tpl, $moritz + ['ordinal' => '13.', 'year' => '2012']));
	eq('🎂 Moritz Muster: Geburtstag (*2012)', TitleRenderer::render($tpl, $moritz + ['ordinal' => '', 'year' => '2012']), 'wiederkehrend');
});

// ─── 0.5.2 Sicherheitskorrekturen ──────────────────────────────────────────

test('0.5.2 Ausschalten: nur App-Termine → Kalender wird gelöscht', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	ok($e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates') !== null, 'Kalender angelegt');
	$e->uc->setValueString('alice', 'contact_to_dates', 'settings', json_encode(['enabled' => false]));
	$st = $e->sync->syncUser('alice');
	ok(calGone($e, 'alice'), 'leerer Kalender in den Papierkorb');
	eq('disabled', $st['state']);
	eq(false, $st['calendarKept']);
});

test('0.5.2 Ausschalten: händische Termine bleiben, Kalender bleibt, Wiedereinschalten nutzt ihn weiter', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01'), 'b.vcf' => card('ub', '1990-02-02')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$cal = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates');
	$id = $cal['id'];
	$e->cal->objects[$id]['meine-party.ics'] = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:party\nEND:VEVENT\nEND:VCALENDAR";
	$fake = SyncPlan::prefix(1, 'a.vcf') . '-notiz.txt';                    // ähnlich, aber kein App-Format
	$e->cal->objects[$id][$fake] = 'BEGIN:VEVENT';
	eq(4, count($e->cal->objects[$id]));

	$e->uc->setValueString('alice', 'contact_to_dates', 'settings', json_encode(['enabled' => false]));
	$st = $e->sync->syncUser('alice');
	$left = array_keys($e->cal->objects[$id] ?? []);
	sort($left);
	eq([$fake, 'meine-party.ics'], $left, 'nur App-Termine gelöscht');
	ok(!calGone($e, 'alice'), 'Kalender bleibt');
	eq(true, $st['calendarKept']);
	eq('yes', $e->cfg->getUserValue('alice', 'dav', 'generateBirthdayCalendar', 'x'), 'eingebauter Kalender wieder an');

	($e->enable)('alice', [1]);
	$st = $e->sync->syncUser('alice');
	eq($id, $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates')['id'], 'derselbe Kalender');
	eq(4, count($e->cal->objects[$id]), 'App-Termine wieder da, händische unverändert');
	eq(false, $st['calendarKept'], 'Hinweis nach Wiedereinschalten zurückgesetzt');
	eq(1, count($e->cal->calendars), 'kein zweiter Kalender');
});

test('0.5.2 Ausschalten: Löschfehler → Kalender bleibt, erneuter Versuch eingeplant', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$e->uc->setValueString('alice', 'contact_to_dates', 'settings', json_encode(['enabled' => false]));
	$e->cal->failDelete = true;
	$st = $e->sync->syncUser('alice');
	ok(!calGone($e, 'alice'), 'Kalender nicht gelöscht');
	eq(1, $st['writeFailures']);
	ok(in_array('alice', $e->jobs->uids(), true), 'neuer Versuch eingeplant');
	$e->cal->failDelete = false;
	$e->sync->syncUser('alice');
	ok(calGone($e, 'alice'), 'beim nächsten Lauf aufgeräumt');
});

test('0.5.2 isOwned: nur das vollständige App-Format', function () {
	$h = SyncPlan::prefix(12, 'a.vcf');
	foreach (['.ics', '-anniversary.ics', '-death.ics', '-abdate-hannes.ics', '-abdate-hannes-2.ics',
		'-2028.ics', '-anniversary-2-2028.ics', '-abdate-12345678.ics', '-abdate-x-.ics', '-abdate-Alt_Format.ics'] as $end) {
		ok(SyncPlan::isOwned($h . $end), "App-Objekt $end");
	}
	foreach ([$h, $h . '.ICS', $h . '.ics.bak', $h . '.icsx', $h . 'x.ics', $h . '-a/b.ics', $h . '-a.b.ics',
		$h . "-a.ics\n", $h . '-ä.ics', 'ab0-' . md5('a') . '.ics', 'ab01-' . md5('a') . '.ics',
		'ab1-' . strtoupper(md5('a')) . '.ics', 'ab1-' . substr(md5('a'), 0, 31) . '.ics', 'meine-party.ics',
		'ab-' . md5('a') . '.ics', 'xab1-' . md5('a') . '.ics'] as $uri) {
		ok(!SyncPlan::isOwned($uri), 'fremd: ' . json_encode($uri));
	}
});

test('0.5.2 Plan: ähnlich benannte fremde Objekte werden nie gelöscht, fremde Namen nie angelegt', function () {
	$h = SyncPlan::prefix(1, 'a.vcf');
	$existing = [$h . '.ics.bak' => 'e', $h . '-notiz.txt' => 'e', $h . '.ics' => 'e'];
	$p = SyncPlan::compute($existing, [], '', []);
	eq([$h . '.ics'], $p['delete'], 'nur das echte App-Objekt');
	$p = SyncPlan::compute([], [$h . '.ics' => 'A', 'meine-party.ics' => 'B', $h . '.ics.bak' => 'C'], '', []);
	eq([$h . '.ics'], array_keys($p['create']), 'nur App-Format wird angelegt');
});

test('0.5.2 Gespeicherte Einstellungen werden beim Lesen geprüft', function () {
	$e = env();
	$e->uc->setValueString('alice', 'contact_to_dates', 'settings', json_encode([
		'enabled' => 'ja', 'addressbooks' => [1, '2', -3, 0, 1, 'x', [5], 1.5, '3a'], 'yearsAhead' => 99, 'reminder' => 'P99D',
		'mergeExactDates' => 'nein', 'labels' => ['a' => ['type' => 'FOO']],
		'types' => ['BDAY' => ['enabled' => 1, 'mode' => 'täglich', 'template' => '{gibtsnicht}'],
			'DEATHDATE' => ['enabled' => true, 'template' => '✝ {name}']],
	]));
	$s = $e->settings->get('alice');
	eq(false, $s['enabled'], 'nur echtes true');
	eq([1, 2], $s['addressbooks'], 'nur positive Zahlen, ohne Doppelte');
	eq(2, $s['yearsAhead']);
	eq(null, $s['reminder']);
	eq(true, $s['mergeExactDates']);
	eq([], $s['labels'], 'ungültige Zuordnung verworfen');
	eq(true, $s['types']['BDAY']['enabled'], 'kein bool → Standard');
	eq('recurring', $s['types']['BDAY']['mode']);
	eq(Defaults::templates('en')['BDAY'], $s['types']['BDAY']['template'], 'ungültige Vorlage → Standard');
	eq('✝ {name}', $s['types']['DEATHDATE']['template'], 'gültige Vorlage bleibt');
	eq(true, $s['types']['DEATHDATE']['enabled']);
});

test('0.5.2 Titel: eingesetzte Werte werden nicht erneut ausgewertet', function () {
	eq('{nickname} Max', TitleRenderer::render('[{name} ]{nickname}', ['name' => '{nickname}', 'nickname' => 'Max']));
	eq('🎂 {age}: X', TitleRenderer::render('🎂 [{label}: ]{name}', ['label' => '{age}', 'name' => 'X', 'age' => '46']));
	eq('A [b] {c}', TitleRenderer::render('{name}', ['name' => 'A [b] {c}']), 'Klammern im Namen bleiben');
	eq('X', TitleRenderer::render('{name}[ ({age})]', ['name' => 'X', 'age' => '']), 'Gruppe entfällt weiterhin');
	eq('X (46)', TitleRenderer::render('{name}[ ({age})]', ['name' => 'X', 'age' => '46']));
});

test('0.5.2 Vorlage: Steuerzeichen werden abgelehnt', function () {
	foreach (["a\nb", "a\rb", "a\x0Bb", "a\x1Fb", "a\x7Fb", "a\x00b"] as $tpl) {
		ok(TitleRenderer::validate($tpl) !== null, 'abgelehnt: ' . json_encode($tpl));
	}
	eq(null, TitleRenderer::validate("🎂\t{name}"), 'Tab erlaubt');
});

test('0.5.2 Zusammenführen: Datumsart der Gruppe gilt auch für den Ersatz', function () {
	$g = DateMerge::merge([entry('DEATHDATE', '2010-11-02', true, 'nc'), entry('X-ABDATE', '2010-11-02', false, 'andere')], true);
	eq('DEATHDATE', $g[0]['type']);
	eq('X-ABDATE', $g[0]['members'][1]['type'], 'Ersatz selbst ist X-ABDATE, die Gruppe aber Todestag');
	eq('BDAY', DateMerge::merge([entry('BDAY', '1980-01-01', true, 'a')])[0]['type']);
});

test('0.6.0 Kalender vom Nutzer gelöscht (Papierkorb) → wird wiederhergestellt statt unsichtbar beschrieben', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$cal = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates');
	$e->cal->objects[$cal['id']]['eigener.ics'] = 'BEGIN:VEVENT';
	$e->cal->deleteCalendar($cal['id']);                                  // Nutzer löscht in der Kalender-App
	ok(!empty($e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates')['{http://nextcloud.com/ns}deleted-at']), 'im Papierkorb');
	$e->card->cards[1]['b.vcf'] = card('ub', '1990-02-02');
	$e->sync->syncUser('alice');
	$after = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates');
	ok(empty($after['{http://nextcloud.com/ns}deleted-at']), 'wiederhergestellt');
	eq($cal['id'], $after['id'], 'derselbe Kalender');
	eq(3, count($e->cal->objects[$cal['id']]), 'neuer Termin sichtbar, eigener Eintrag erhalten');
	eq(1, count($e->cal->calendars));
});

test('0.6.0 Einzelnen App-Termin gelöscht (Papierkorb) → wird ohne Fehler neu angelegt', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$id = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates')['id'];
	$uri = SyncPlan::prefix(1, 'a.vcf') . '.ics';
	$e->cal->deleteCalendarObject($id, $uri);                             // Nutzer löscht in der Kalender-App
	ok(isset($e->cal->trash[$id][$uri]) && !isset($e->cal->objects[$id][$uri]), 'im Papierkorb');
	$st = $e->sync->syncUser('alice');
	eq(0, $st['writeFailures'], 'kein Schreibfehler');
	ok(isset($e->cal->objects[$id][$uri]), 'Termin wieder da');
	ok(!isset($e->cal->trash[$id][$uri]), 'Papierkorb-Eintrag ersetzt');
	$st = $e->sync->syncUser('alice');
	eq(0, $st['writeFailures'], 'stabil');
});

test('0.6.0 Ausschalten → Papierkorb, Wiedereinschalten holt denselben Kalender zurück', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$id = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates')['id'];
	$e->uc->setValueString('alice', 'contact_to_dates', 'settings', json_encode(['enabled' => false]));
	$e->sync->syncUser('alice');
	ok(calGone($e, 'alice'), 'im Papierkorb');
	ok($e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates') !== null, 'nicht endgültig gelöscht');
	($e->enable)('alice', [1]);
	$st = $e->sync->syncUser('alice');
	ok(!calGone($e, 'alice'), 'wieder sichtbar');
	eq($id, $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates')['id'], 'derselbe Kalender');
	eq(1, count($e->cal->objects[$id]), 'Termin wieder da');
	eq(0, $st['writeFailures']);
});

class TestOutput implements \OCP\Migration\IOutput {
	public array $lines = [];
	public function info($m) { $this->lines[] = $m; }
	public function warning($m) { $this->lines[] = 'W: ' . $m; }
}

test('0.6.0 App wird deaktiviert: eingebauter Kalender zurück, App-Termine weg, Einstellungen bleiben', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	eq('no', $e->cfg->getUserValue('alice', 'dav', 'generateBirthdayCalendar', 'x'));
	$id = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates')['id'];
	$e->cal->objects[$id]['eigener.ics'] = 'BEGIN:VEVENT';

	$out = new TestOutput();
	(new \OCA\ContactToDates\Migration\DeactivateAll($e->sync, $e->settings, $e->um, $e->cfg, $e->log))->run($out);
	eq('yes', $e->cfg->getUserValue('alice', 'dav', 'generateBirthdayCalendar', 'x'), 'eingebauter Kalender wieder an');
	eq(['eigener.ics'], array_keys($e->cal->objects[$id]), 'nur App-Termine entfernt');
	eq(true, $e->settings->get('alice')['enabled'], 'Einstellung des Nutzers bleibt');
	eq('disabled', $e->settings->getStatus('alice')['state']);
	ok(str_contains($out->lines[0], '1 user'), 'nur Nutzer, die die App verwenden');

	// Wiederaktivieren
	$e->jobs->jobs = [];
	(new \OCA\ContactToDates\Migration\QueueSyncAll($e->sync, $e->settings, $e->um))->run(new TestOutput());
	eq(['alice'], $e->jobs->uids(), 'Abgleich eingeplant');
	$e->sync->syncUser('alice');
	eq('no', $e->cfg->getUserValue('alice', 'dav', 'generateBirthdayCalendar', 'x'), 'wieder aus');
	eq(2, count($e->cal->objects[$id]), 'App-Termin wieder da');
});

test('0.6.0 Deaktivieren: Fehler bei einem Nutzer hält die anderen nicht auf', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->addBook(2, 'bob', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	$e->card->cards[2] = ['b.vcf' => card('ub', '1980-01-01')];
	($e->enable)('alice', [1]);
	($e->enable)('bob', [2]);
	$e->sync->syncUser('alice');
	$e->sync->syncUser('bob');
	$e->lock->held['contact_to_dates/sync/alice'] = true;                 // alice gerade gesperrt
	$e->cal->failDelete = true;
	$out = new TestOutput();
	(new \OCA\ContactToDates\Migration\DeactivateAll($e->sync, $e->settings, $e->um, $e->cfg, $e->log))->run($out);
	eq('yes', $e->cfg->getUserValue('bob', 'dav', 'generateBirthdayCalendar', 'x'), 'bob trotzdem wiederhergestellt');
});

test('0.6.1 Paralleler Client legt sichtbares Objekt unter derselben Adresse an → wird nie gelöscht', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$id = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates')['id'];
	$uri = SyncPlan::prefix(1, 'b.vcf') . '.ics';
	$e->card->cards[1]['b.vcf'] = card('ub', '1990-02-02');
	// genau zwischen Lesen der Liste und Anlegen schreibt ein anderer Client dorthin
	$done = false;
	$e->cal->beforeCreate = function ($cal, $u) use ($e, $uri, &$done): void {
		if ($u === $uri && !$done) {                                     // genau einmal
			$done = true;
			$e->cal->objects[$cal][$uri] = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:fremd\nEND:VEVENT\nEND:VCALENDAR";
		}
	};
	$st = $e->sync->syncUser('alice');
	ok(str_contains($e->cal->objects[$id][$uri], 'UID:fremd'), 'fremdes sichtbares Objekt unverändert');
	eq(1, $st['writeFailures'], 'als Schreibfehler gemeldet statt gelöscht');
	ok(in_array('alice', $e->jobs->uids(), true) || $st['state'] === 'partial', 'sichtbar im Status');
});

test('0.6.1 Papierkorb-Fall weiterhin: gelöschter App-Termin wird ersetzt', function () {
	$e = env();
	$e->card->addBook(1, 'alice', 'kontakte');
	$e->card->cards[1] = ['a.vcf' => card('ua', '1980-01-01')];
	($e->enable)('alice', [1]);
	$e->sync->syncUser('alice');
	$id = $e->cal->getCalendarByUri('principals/users/alice', 'contact_to_dates')['id'];
	$uri = SyncPlan::prefix(1, 'a.vcf') . '.ics';
	$e->cal->deleteCalendarObject($id, $uri);
	eq(0, $e->sync->syncUser('alice')['writeFailures']);
	ok(isset($e->cal->objects[$id][$uri]) && !isset($e->cal->trash[$id][$uri]), 'ersetzt');
});

// ─── Ausführen ───────────────────────────────────────────────────────────
foreach ($tests as $name => $fn) {
	try {
		$fn();
		echo "  ✓ $name\n";
	} catch (Throwable $t) {
		$failed++;
		echo "  ✗ $name\n      " . $t->getMessage() . "\n";
	}
}
printf("\n%d Tests, %d fehlgeschlagen\n", count($tests), $failed);
exit($failed > 0 ? 1 : 0);
