# Testplan contact_to_dates 0.6.0

## A. Automatische Tests (ohne Nextcloud)

```
php tests/run.php
```

42 Tests für `SyncService`, `SyncPlan`, `SettingsService`, `VCardUid` und `SafeLog` mit
In-Memory-Nachbauten der Nextcloud-Backends:
fehlerhafte Karten und Adressbücher, geteilte und Gruppen-Adressbücher,
entzogene Freigaben, gelöschte Adressbücher, Verschieben (alle Richtungen),
UID-Konflikte, Sperren und Parallelität, Ein-/Ausschalten des eingebauten
Kalenders, Eingabevalidierung. Neu in 0.2.1: leere UID, fehlgeschlagene
Löschungen, Live-Fehler im Status, Logs ohne Kontaktdaten (der Test-Fake wirft
absichtlich Exceptions **mit** Kontaktdaten in der Meldung), Terminzahl.

Die Tests wurden per Mutationstest überprüft: Elf absichtlich eingebaute
Fehler wurden alle erkannt. Dazu gehören Schutz entfernt, Reihenfolge
vertauscht, URI statt ID, keine Sortierung, Sperre ohne `finally`,
`(bool)`-Cast, alte UID-Prüfung, ignorierter Löschfehler, Exception im Log,
Live-Fehler ohne Status und Terminzahl vor der Bereinigung.

**Nicht abgedeckt:** `EventBuilder`. Er braucht sabre/vobject und den echten
`BirthdayService` und wird deshalb auf dem Server getestet (Teil C).

## B. Vorab-Prüfungen auf dem Server (Nextcloud 35)

```
cd /var/www/nextcloud/apps/dav/lib

# 1. Gibt es die Struktur-Events? Wie heißen die Getter?
ls Events/ | grep -E "CardMoved|AddressBookShareUpdated|AddressBookDeleted"
grep -n "public function get" Events/CardMovedEvent.php Events/AddressBookShareUpdatedEvent.php

# 2. Löst moveCard() zusätzlich CardDeleted/CardCreated aus?
grep -n -A30 "public function moveCard" CardDAV/CardDavBackend.php | grep -n "dispatchTyped\|Event("

# 3. CalDavBackend-Signaturen und ETag
grep -n "public function getCalendarObjects\|public function updateCalendarObject\|public function deleteCalendarObject\|public function createCalendarObject" CalDAV/CalDavBackend.php
grep -n "'etag' =>" CalDAV/CalDavBackend.php | head -3
grep -n "md5(\$calendarData)" CalDAV/CalDavBackend.php
```

Der Listener erwartet diese Getter:
- `CardMovedEvent`: `getSourceAddressBookId`, `getTargetAddressBookId`, `getSourceShares`, `getTargetShares`
- `AddressBookShareUpdatedEvent`: `getAddressBookId`, `getOldShares`, `getAdded`, `getRemoved`

Fehlt ein Getter, funktioniert alles weiter, weil dann alle aktiven Nutzer
abgeglichen werden. Es ist nur langsamer. Bitte trotzdem melden, damit die
Getter angepasst werden.

## C. Installation und Funktionstest

**Vorher: Datensicherung** (Datenbank-Dump) und einen eigenen Testnutzer
verwenden, nicht die eigenen Kontakte.

Bauen geht auf einem Rechner mit Node.js ≥ 20 und PHP ≥ 8.1, das muss nicht
der Server sein:

```
cd contact_to_dates
npm install                  # nur einmalig bzw. nach Änderungen an package.json: erzeugt package-lock.json
git add package-lock.json && git commit -m "package-lock.json"
sh build-release.sh          # Tests → npm ci → npm run build → ../contact_to_dates-<version>.tar.gz
```

Der Build verwendet ausschließlich `npm ci`, also genau die Versionen aus
`package-lock.json`; ohne diese Datei bricht er ab. Meldet `npm install`
Konflikte, die Versionen aus dem aktuellen
[nextcloud/app_template](https://github.com/nextcloud/app_template) übernehmen.

Installieren:

```
tar -xzf contact_to_dates-<version>.tar.gz -C /var/www/nextcloud/custom_apps/
chown -R www-data: /var/www/nextcloud/custom_apps/contact_to_dates
sudo -u www-data php /var/www/nextcloud/occ app:enable contact_to_dates
```

### C1. Testkontakte (iPhone-Format) anlegen

Im Web für einen Testnutzer ein Adressbuch **contact_to_dates-test** anlegen,
dann die Testkarten einzeln per CardDAV hochladen (umgeht den Import-Bug mit
fehlender UID):

```
U=testuser; P='APP-PASSWORT'
BASE="https://DEINE-NEXTCLOUD/remote.php/dav/addressbooks/users/$U/contact_to_dates-test"
awk '/^BEGIN:VCARD/{n++} {print > ("/tmp/karte" n ".vcf")}' tests/fixtures/iphone-testkontakte.vcf
for f in /tmp/karte*.vcf; do
  curl -sS -u "$U:$P" -T "$f" -H 'Content-Type: text/vcard; charset=utf-8' "$BASE/$(basename $f)" -o /dev/null -w "%{http_code} $f\n"
done
```

Erwartet: `201` pro Karte.

Optional: `tests/fixtures/leere-uid.vcf` (Karte mit `UID:` ohne Wert) genauso
hochladen. Nimmt Nextcloud sie an (`201`), muss „Uwe Leer“ einen Termin
bekommen, dessen UID mit `contact_to_dates-ab` beginnt. Lehnt Nextcloud sie ab
oder ergänzt selbst eine UID, ist das auch in Ordnung: Dann kann der Fall in
der Praxis gar nicht auftreten.

### C2. Aktivieren und abgleichen

In den persönlichen Einstellungen unter „Contact2Dates“
aktivieren und `contact_to_dates-test` anhaken. Dann:

```
sudo -u www-data php /var/www/nextcloud/occ contact_to_dates:sync testuser
```

Erwartet im Kalender **Geburtstage & Jahrestage**:

| Kontakt | Erwartete Termine |
|---|---|
| Max Muster | 🎂 17.05. (1980), 💍 12.08. (2004, aus Apple-„Anniversary“), 📅 Namenstag: Max Muster am 19.03. |
| Erika Ohnejahr | 🎂 02.11. **ohne** Jahresangabe (1604 / X-APPLE-OMIT-YEAR) |
| Leo Schalttag | 🎂 jährlich, in Nicht-Schaltjahren am letzten Februartag |
| Anna Zweimal | **zwei** Termine „📅 Sonstiges: Anna Zweimal“ (01.06. und 09.09.), keiner überschrieben |
| Otto Ausgeschlossen | **kein** Termin (X-NC-EXCLUDE-FROM-BIRTHDAY-CALENDAR) |

Status: `state: ok`, `contactsOk: 5`, `contactsFailed: 0`.
Ein zweiter `occ contact_to_dates:sync testuser` darf nichts ändern. Prüfen lässt
sich das im Kalender (keine neuen Sync-Vorgänge am Handy) oder mit
`oc_calendarobjects.lastmodified`.

### C3. Live-Änderung

Max Muster im Web bearbeiten (Geburtstag ändern). Der Termin muss sich
**sofort** ändern, ohne Cron und ohne neuen Termin.

### C4. Parallelität

```
sudo -u www-data php occ contact_to_dates:sync testuser & sudo -u www-data php occ contact_to_dates:sync testuser; wait
```

Eine der beiden Ausgaben soll „gesperrt … Abgleich eingeplant“ sein. Danach
`occ background-job:list | grep -i contact_to_dates` zeigt den eingeplanten Job.

### C5. Freigabe und Verschieben

1. `contact_to_dates-test` mit `testuser2` teilen, bei testuser2 aktivieren und
   anhaken, dann `occ contact_to_dates:sync testuser2`. Die Termine sind da.
2. Freigabe entziehen, `php cron.php` laufen lassen. Bei testuser2 sind die
   Termine weg.
3. Einen Kontakt in ein **nicht** angehaktes Adressbuch verschieben und
   `cron.php` laufen lassen. Der Termin ist weg. Zurückverschieben bringt ihn
   wieder.

### C6. Deaktivieren

Schalter aus und `cron.php`. Alle von der App erzeugten Termine sind weg, der
eingebaute Geburtstagskalender kommt zurück, sofern er vorher an war. Der Kalender
„Geburtstage & Jahrestage“ wandert in den Papierkorb, wenn er sonst leer war;
mit selbst eingetragenen Terminen bleibt er (Hinweis im Status, siehe D8).
Wiedereinschalten holt ihn aus dem Papierkorb zurück.

### C7. Log

```
grep contact_to_dates /var/www/nextcloud/data/nextcloud.log | tail
```

Es dürfen keine Namen oder Geburtsdaten im Log stehen, nur Objekt-Kennungen
(`ab<ID>-<md5>`), die Fehlerart (`errorType`) und die Codestelle (`origin`).

### C8. Fehlgeschlagene Kalenderlöschung (schwer herbeizuführen)

Am einfachsten lässt sich das prüfen, indem man die Datenbank kurz stoppt,
während ein Kontakt gelöscht wird (Testinstanz!). Danach `php cron.php`: Der
Termin muss verschwinden, und der Status zeigt zwischendurch „Kalender-Änderung(en)
fehlgeschlagen“. Der automatische Test deckt den Fall vollständig ab, der
Praxistest ist optional.


## D. Neu in 0.3.0

Nach dem Update (Frontend hat sich geändert → **neu bauen**, siehe C):

1. **Prüfskript:** `sudo -u www-data php tests/server/eventbuilder-check.php`
   → „Alles wie erwartet (23 Termine in 2 Szenarien)“. Szenario A:
   wiederkehrend, Deutsch, Standardvorlagen. Szenario B: Einzeltermine,
   Englisch, eigene Vorlagen, Jahr 2027, mit 29.02. → 28.02.
2. **Einstellungsseite:** pro Datumsart Modus, Titelfeld, Platzhalter-Knöpfe
   und Vorschau. Eine ungültige Vorlage (z. B. `{foo}`) muss am Feld rot
   markiert werden und darf nicht gespeichert werden.
3. **Sprache:** Persönliche Einstellungen → Sprache auf Englisch stellen. Die
   Seite erscheint englisch, die Standardvorlagen sind englisch, solange noch
   nichts gespeichert wurde.
4. **Händischer Eintrag:** Im Kalender „Geburtstage & Jahrestage“ einen
   eigenen Termin anlegen, dann `occ contact_to_dates:sync <nutzer>`. Der Termin
   muss bleiben.
5. **Einzeltermine:** Geburtstage auf „Einzeltermine je Jahr“ stellen, dann
   `cron.php`. Im Kalender stehen für dieses und nächstes Jahr Termine mit
   Alter im Titel und ohne Wiederholung.

## D. Neu in 0.4.0: Etiketten und Zusammenführen

1. `sudo -u www-data php tests/server/eventbuilder-check.php` – Szenario C muss
   grün sein. Wichtig ist vor allem `z1-death.ics`: Es zeigt, ob Nextclouds
   `BirthdayService` ein `DEATHDATE` in einer vCard 3.0 lesen kann. Falls nicht,
   springt der iPhone-Eintrag ein (dann heißt das Objekt `z1-abdate-hannes.ics`
   und das Skript meldet genau das).
2. Einstellungen öffnen → Abschnitt „Etiketten vom iPhone“: Alle eigenen
   Etiketten erscheinen mit Anzahl und Beispiel, nicht zugeordnete mit „neu“.
3. Etikett „✝ …“ zeigt „Vorschlag: Todestage“. Übernehmen → „neu“ verschwindet,
   nach dem nächsten Hintergrundjob hat der Termin die Todestag-Vorlage.
   Ist „Todestage“ oben ausgeschaltet, steht ein Hinweis beim Etikett.
4. „Etikett als Titel“ an → Termin heißt genau wie das Etikett.
5. Testkontakt: Todestag am iPhone mit Etikett „✝ Test“ eintragen, Etikett als
   Todestag zuordnen, dann denselben Tag in der Nextcloud-Kontakte-App als
   Todestag ergänzen → im Kalender bleibt **ein** Termin.
6. „Ignorieren“ → Termin verschwindet; ↺ → wieder Standard.
7. 0.4.1: Kontakt mit Todestag in Nextcloud und demselben Datum (mit Jahr) am
   iPhone unter „Andere“ → ein Termin „Todestag“. Schalter „Eigene Datumsfelder …
   zusammenführen“ aus → wieder zwei Termine.
8. 0.5.2: Ausschalten mit selbst eingetragenem Termin: im Kalender
   „Geburtstage & Jahrestage“ einen eigenen Termin anlegen, App in den
   Einstellungen ausschalten, `occ contact_to_dates:sync <nutzer>`.
   Erwartet: alle App-Termine weg, der eigene Termin und der Kalender bleiben,
   Status „Ausgeschaltet · Der Kalender wurde behalten …“. Wieder einschalten →
   derselbe Kalender wird weiterverwendet. Ohne eigenen Termin wandert der
   Kalender beim Ausschalten in den Papierkorb.
9. 0.5.2: Einstellungsseite: eine Vorlage absichtlich ungültig machen (z. B.
   `{gibtsnicht}`), Fehler erscheint; korrigieren → nach kurzer Zeit kommt
   „Gespeichert“ (früher blieb das aus).
10. 0.6.0: Kalender bei eingeschalteter App in der Kalender-App löschen, dann
    `occ contact_to_dates:sync <nutzer>`. Erwartet: Der Kalender ist wieder da
    (aus dem Papierkorb geholt), mit allen Terminen. Früher schrieb die App
    unsichtbar in den Papierkorb weiter.
11. 0.6.0: Einen von der App erzeugten Termin in der Kalender-App löschen, dann
    `occ contact_to_dates:sync <nutzer>`. Erwartet: Der Termin ist wieder da,
    der Status zeigt keine Schreibfehler. Früher scheiterte das Neuanlegen bei
    jedem Abgleich, solange der gelöschte Termin im Papierkorb lag.
12. 0.6.0: `occ app:disable contact_to_dates`. Erwartet: bei allen Nutzern mit
    eingeschalteter App ist der eingebaute Geburtstagskalender wieder da, die
    App-Termine sind weg. `occ app:enable contact_to_dates`, dann `php cron.php`:
    Kalender und Termine sind wieder da, der eingebaute Kalender wieder aus.
