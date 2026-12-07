<?php
declare(strict_types=1);

/*
 * Prüft den ECHTEN EventBuilder mit dem echten BirthdayService und sabre/vobject
 * gegen die Testkontakte. Läuft NUR auf einem Server mit installierter App.
 * Liest und schreibt nichts in der Datenbank.
 *
 *   sudo -u www-data php tests/server/eventbuilder-check.php [/pfad/zu/nextcloud]
 *
 * Exit-Code 0 = alles wie erwartet.
 */

$nc = $argv[1] ?? '/var/www/nextcloud';
require $nc . '/lib/base.php';

use OCA\ContactToDates\Service\Defaults;
use OCA\ContactToDates\Service\EventBuilder;

// Testkontakte, je Karte eine UID ergänzt wie beim CardDAV-Upload
$raw = file_get_contents(__DIR__ . '/../fixtures/iphone-testkontakte.vcf');
preg_match_all('/BEGIN:VCARD.*?END:VCARD\r?\n/s', $raw, $m);
$cards = [];
foreach ($m[0] as $i => $card) {
	$cards['k' . ($i + 1)] = str_replace('END:VCARD', 'UID:test-k' . ($i + 1) . "\r\nEND:VCARD", $card);
}
$cards['leer'] = file_get_contents(__DIR__ . '/../fixtures/leere-uid.vcf');

// 0.4.0: Kontakte für das Zusammenführen (eigene Datei, UIDs schon enthalten)
$raw = file_get_contents(__DIR__ . '/../fixtures/zusammenfuehren.vcf');
preg_match_all('/BEGIN:VCARD.*?END:VCARD\r?\n/s', $raw, $m);
$mergeCards = [];
foreach ($m[0] as $i => $card) {
	$mergeCards['z' . ($i + 1)] = $card;
}

function settings(string $lang, string $mode, array $templates = [], array $labels = []): array {
	$types = [];
	foreach (Defaults::TYPES as $t) {
		$types[$t] = ['enabled' => true, 'mode' => $mode, 'template' => $templates[$t] ?? Defaults::templates($lang)[$t]];
	}
	return ['types' => $types, 'reminder' => null, 'yearsAhead' => 2, '_lang' => $lang,
		'labels' => \OCA\ContactToDates\Service\LabelMap::validate($labels)];
}

/*
 * Szenarien: [Name, Einstellungen, Testjahr, erwartet, Kontakte (optional, sonst die iPhone-Testkontakte)]
 * erwartet: Objektname => [Titel, DTSTART|null, RRULE-Teil|null|false (false = darf keine haben)]
 */
$scenarios = [
	['A: wiederkehrend, Deutsch, Standardvorlagen', settings('de', 'recurring'), null, [
		'k1.ics' => ['🎂 Max Muster (*1980)', '19800517', 'FREQ=YEARLY'],
		'k1-anniversary.ics' => ['💍 Max Muster – Jahrestag (seit 2004)', '20040812', 'FREQ=YEARLY'],
		'k1-abdate-namenstag.ics' => ['📅 Namenstag: Max Muster (seit 2010)', '20100319', null],
		'k2.ics' => ['🎂 Erika Ohnejahr', null, null],
		'k3.ics' => ['🎂 Leo Schalttag (*1996)', '19960229', 'BYMONTHDAY=-1'],
		'k4-abdate-other.ics' => ['📅 Sonstiges: Anna Zweimal (seit 2015)', '20150601', null],
		'k4-abdate-other-2.ics' => ['📅 Sonstiges: Anna Zweimal (seit 2018)', '20180909', null],
		'leer.ics' => ['🎂 Uwe Leer (*1975)', '19750707', null],
	]],
	['B: Einzeltermine, Englisch, eigene Vorlagen, Jahr 2027', settings('en', 'yearly', [
		'BDAY' => '🎈 {nickname|firstname} {lastname}[ ({age})]',
		'ANNIVERSARY' => '💍 {firstname}[ – {ordinal} anniversary]',
	]), 2027, [
		'k1-2027.ics' => ['🎈 Max Muster (47)', '20270517', false],
		'k1-2028.ics' => ['🎈 Max Muster (48)', '20280517', false],
		'k1-anniversary-2027.ics' => ['💍 Max – 23rd anniversary', '20270812', false],
		'k1-anniversary-2028.ics' => ['💍 Max – 24th anniversary', '20280812', false],
		'k1-abdate-namenstag-2027.ics' => ['📅 Namenstag: Max Muster (since 2010)', '20270319', false],
		'k1-abdate-namenstag-2028.ics' => ['📅 Namenstag: Max Muster (since 2010)', '20280319', false],
		'k2.ics' => ['🎈 Erika Ohnejahr', null, 'FREQ=YEARLY'],          // Jahr unbekannt → wiederkehrend
		'k3-2027.ics' => ['🎈 Leo Schalttag (31)', '20270228', false],     // kein Schaltjahr
		'k3-2028.ics' => ['🎈 Leo Schalttag (32)', '20280229', false],
		'k4-abdate-other-2027.ics' => ['📅 Other: Anna Zweimal (since 2015)', '20270601', false],
		'k4-abdate-other-2028.ics' => ['📅 Other: Anna Zweimal (since 2015)', '20280601', false],
		'k4-abdate-other-2-2027.ics' => ['📅 Other: Anna Zweimal (since 2018)', '20270909', false],
		'k4-abdate-other-2-2028.ics' => ['📅 Other: Anna Zweimal (since 2018)', '20280909', false],
		'leer-2027.ics' => ['🎈 Uwe Leer (52)', '20270707', false],
		'leer-2028.ics' => ['🎈 Uwe Leer (53)', '20280707', false],
	]],
	// 0.4.0: Etiketten zuordnen und gleiche Tage zusammenführen
	['C: Etiketten-Zuordnung und Zusammenführen, Deutsch', settings('de', 'recurring', [
		'BDAY' => '🎂 {customlabel|firstname} {lastname}[ (*{year})]',          // 0.4.2
	], [
		'Moritz' => ['type' => 'BDAY'],
		'✝ Hannes' => ['type' => 'DEATHDATE', 'asTitle' => true],
		'Sterbetag' => ['type' => 'DEATHDATE'],
		'Namenstag' => ['type' => 'ignore'],
	]), null, [
		'z1.ics' => ['🎂 Hannes Huber (*1950)', '19500601', 'FREQ=YEARLY'],
		'z1-death.ics' => ['✝ Hannes', '20190304', 'FREQ=YEARLY'],                       // DEATHDATE + iPhone → einer
		'z2-abdate-hannes.ics' => ["✝\u{FE0F} Hannes", '20190304', 'FREQ=YEARLY'],      // mit Variantenzeichen, gleiche Zuordnung
		'z3-abdate-sterbetag.ics' => ['✝ Maria Huber – Sterbetag (†2001)', '20010910', 'FREQ=YEARLY'],  // Jahr vom iPhone
		'z4.ics' => ['🎂 Ida Ignoriert (*1990)', '19900404', 'FREQ=YEARLY'],              // Namenstag ignoriert
		'z7.ics' => ['🎂 Max Muster (*1980)', '19800517', 'FREQ=YEARLY'],                  // 0.4.2 {customlabel} leer
		'z7-abdate-moritz.ics' => ['🎂 Moritz Muster (*2012)', '20120903', 'FREQ=YEARLY'], // Etikett statt Vorname
		'z5-death.ics' => ['✝ Hannes Schmidt – Todestag (†2010)', '20101102', 'FREQ=YEARLY'], // 0.4.1: „Andere“ exakt gleich → einer
		'z6-death.ics' => ['✝ Olga Ohnejahr – Todestag (†2012)', '20120505', 'FREQ=YEARLY'], // „Andere“ ohne Jahr → getrennt
		'z6-abdate-other.ics' => ['📅 Sonstiges: Olga Ohnejahr', null, 'FREQ=YEARLY'],
	], $mergeCards],
];

$eb = \OCP\Server::get(EventBuilder::class);
$line = fn (string $ics, string $prop): ?string => preg_match('/^' . $prop . '[;:][^\r\n]*/m', $ics, $mm) ? $mm[0] : null;
$fail = 0;
$total = 0;

foreach ($scenarios as $scenario) {
	[$name, $settings, $year, $expected] = $scenario;
	echo "\n== $name ==\n";
	$eb->setYearForTesting($year);
	$out = [];
	foreach ($scenario[4] ?? $cards as $key => $card) {
		try {
			$out += $eb->build($card, $settings, $key);
		} catch (\Throwable $e) {
			echo "✗ $key: Exception " . get_class($e) . "\n";
			$fail++;
		}
	}
	foreach ($expected as $obj => [$title, $dt, $rrule]) {
		$total++;
		if (!isset($out[$obj])) {
			echo "✗ $obj fehlt\n";
			$fail++;
			continue;
		}
		$ics = $out[$obj];
		$summary = substr((string)$line($ics, 'SUMMARY'), 8);
		$p = [];
		if ($summary !== $title) {
			$p[] = "Titel '$summary' statt '$title'";
		}
		if ($dt !== null && !str_contains((string)$line($ics, 'DTSTART'), $dt)) {
			$p[] = 'Datum ' . $line($ics, 'DTSTART');
		}
		if ($rrule === false && $line($ics, 'RRULE') !== null) {
			$p[] = 'hat RRULE, sollte Einzeltermin sein';
		} elseif (is_string($rrule) && !str_contains((string)$line($ics, 'RRULE'), $rrule)) {
			$p[] = 'RRULE ' . $line($ics, 'RRULE');
		}
		if (str_starts_with($obj, 'leer') && !str_contains((string)$line($ics, 'UID'), 'contact_to_dates-leer')) {
			$p[] = 'Ersatz-UID fehlt: ' . $line($ics, 'UID');
		}
		echo ($p ? '✗' : '✓') . " $obj  $summary" . ($p ? '  → ' . implode('; ', $p) : '') . "\n";
		$fail += $p ? 1 : 0;
	}
	foreach (array_diff(array_keys($out), array_keys($expected)) as $extra) {
		echo "✗ unerwartet: $extra  " . $line($out[$extra], 'SUMMARY') . "\n";
		$fail++;
	}
	// UIDs innerhalb eines Szenarios eindeutig?
	$uids = array_map(fn ($ics) => $line($ics, 'UID'), $out);
	if (count($uids) !== count(array_unique($uids))) {
		echo "✗ doppelte UIDs\n";
		$fail++;
	}
}
$eb->setYearForTesting(null);
echo $fail === 0 ? "\nAlles wie erwartet ($total Termine in " . count($scenarios) . " Szenarien).\n" : "\n$fail Abweichung(en).\n";
exit($fail === 0 ? 0 : 1);
