# Contact2Dates (`contact_to_dates`) – Geburtstage & Jahrestage pro Adressbuch

Nextcloud-App, **Version 0.6.1** (Ziel: Nextcloud 35), mit der jeder Nutzer selbst wählt,
welche Adressbücher und welche Datumsarten in seinen Kalender
„Geburtstage & Jahrestage" kommen. Apple-Datumsfelder (`itemN.X-ABDATE` +
`itemN.X-ABLabel`) werden unterstützt.

> Stand: Auf Nextcloud 35 im Praxisbetrieb getestet (0.2.2–0.5.x), siehe
> `tests/server/eventbuilder-check.php` und `TESTPLAN.md`. Die früheren
> `PRÜFEN`-Markierungen sind erledigt (Signaturen, ETag = md5(ICS), Events).

## Legende

| Markierung    | Bedeutung                                                         |
|---------------|-------------------------------------------------------------------|
| `VORHANDEN`   | steckt schon in Nextcloud und wird nur benutzt                    |
| `ADAPTIERT`   | nach Vorbild von Nextcloud-Code geschrieben (AGPL)                |
| `NEU`         | eigener Code                                                      |

## Bausteine

| Baustein                                         | Status     | Wofür                                                       |
|--------------------------------------------------|------------|-------------------------------------------------------------|
| `OCA\DAV\CalDAV\BirthdayService::buildDateFromContact()` | VORHANDEN | vCard → VEVENT: Jahr fehlt (1604/X-APPLE-OMIT-YEAR), 29.02., RRULE, Titel 🎂/💍, VALARM, UID |
| `OCA\DAV\CardDAV\CardDavBackend`                 | VORHANDEN  | Adressbücher + Karten lesen, Freigaben ermitteln            |
| `OCA\DAV\CalDAV\CalDavBackend`                   | VORHANDEN  | Kalender anlegen, Termine anlegen/ändern/löschen            |
| `OCA\DAV\Events\Card{Created,Updated,Deleted}Event` | VORHANDEN | Auslöser bei jeder Kontaktänderung (auch per CardDAV/iPhone) |
| `OCP\BackgroundJob\QueuedJob / TimedJob`         | VORHANDEN  | Voll-Abgleich nach Einstellungsänderung / nächtlich         |
| `OCP\Config\IUserConfig`                         | VORHANDEN  | Einstellungen pro Nutzer (JSON)                             |
| `@nextcloud/vue`, `@nextcloud/axios`, `@nextcloud/router` | VORHANDEN | UI-Bausteine, HTTP mit CSRF-Token, URL-Bau          |
| `lib/Listener/CardListener.php`                  | ADAPTIERT  | wie `OCA\DAV\Listener\BirthdayListener`                     |
| `SyncService::affectedUsers()`                   | ADAPTIERT  | wie `BirthdayService::getAllAffectedPrincipals()`           |
| `SyncPlan` (reine Logik, ohne NC-Abhängigkeit)   | NEU        | Soll/Ist-Vergleich, Schutz, UID-Regel – getestet            |
| `SyncService::apply()`                           | NEU        | führt den Plan aus: löschen → ändern → anlegen              |
| `OCA\DAV\Events\AddressBookDeletedEvent`, `AddressBookShareUpdatedEvent`, `CardMovedEvent` | VORHANDEN | Strukturänderungen → Voll-Abgleich der Betroffenen |
| `OCP\Lock\ILockingProvider`                      | VORHANDEN  | Sperre pro Nutzer                                           |
| `Command\Sync` (`occ contact_to_dates:sync`)         | NEU        | Test und Fehlersuche                                        |
| `EventBuilder::appleDates()`                     | NEU        | `X-ABDATE` + `X-ABLabel` auslesen                           |
| `SettingsService`                                | NEU        | Einstellungen lesen/schreiben, Prüfung                      |
| `SettingsController` + `PersonalSettings.vue`    | NEU        | Einstellungsseite                                           |
| `Migration\DeactivateAll`, `QueueSyncAll`        | NEU (0.6.0) | Aufräumen beim Deaktivieren/Entfernen, Abgleich beim Aktivieren |
| `Settings\PersonalSection`                       | NEU        | eigener Menüpunkt „Contact2Dates“ (persönl. Einstellungen)  |
| `appinfo/info.xml`, `Application.php`            | NEU (Gerüst aus `nextcloud/app_template`) | Registrierung          |

## Zusammenspiel

```
                    ┌─────────────────────── Nextcloud (vorhanden) ───────────────────────┐
 iPhone/DAVx5/Web ─▶│ CardDAV ─▶ CardDavBackend ──(dispatch)──▶ Card{Created,Updated,     │
                    │                                            Deleted}Event             │
                    └──────────────────────────────────────────────┬───────────────────────┘
                                                                   │ registerEventListener
                                                                   ▼
 ┌──────────── App contact_to_dates ─────────────────────────────────────────────────────────┐
 │                                                                                           │
 │  CardListener ──▶ SyncService::onCardChanged(abId, cardUri, cardData)                     │
 │                     │  1. affectedUsers(abId)      → Owner + Freigabe-Empfänger            │
 │                     │  2. SettingsService::get()   → Adressbuch gewählt? App aktiv?        │
 │                     │  3. EventBuilder::build()    → Soll: [objektUri => ICS]              │
 │                     │        ├─ BDAY/ANNIVERSARY/DEATHDATE ─▶ BirthdayService::            │
 │                     │        │                               buildDateFromContact() (vorh.)│
 │                     │        └─ X-ABDATE (Apple)  ─▶ als ANNIVERSARY in Kopie der vCard    │
 │                     │                               ─▶ buildDateFromContact() + Titel     │
 │                     │  4. applyDiff()              → Ist aus CalDavBackend vergleichen     │
 │                     ▼                                                                     │
 │               CalDavBackend (vorh.): create/update/deleteCalendarObject                   │
 │                                                                                           │
 │  PersonalSettings.vue ─HTTP─▶ SettingsController ─▶ SettingsService::set()                │
 │                                                       └─▶ IJobList::add(SyncUserJob)      │
 │  SyncUserJob (QueuedJob)  ─▶ SyncService::syncUser(uid)   (Voll-Abgleich 1 Nutzer)        │
 │  NightlySyncJob (TimedJob)─▶ SyncService::syncUser(...)   für alle Nutzer (Sicherheitsnetz)│
 └───────────────────────────────────────────────────────────────────────────────────────────┘
```

## Kennungen gegen Doppelte

Objekt-URI im Kalender = `ab<adressbuch-id>-<md5(karten-uri)><postfix>.ics`

- **ID statt URI:** Ein geteiltes Adressbuch hat beim Empfänger eine andere URI
  (`…_shared_by_…`), die ID bleibt aber gleich. Live-Event und Voll-Abgleich
  erzeugen so denselben Namen.
- **md5 (feste Länge):** Kein Prefix kann Anfang eines anderen sein. Ohne md5
  würde Karte `abc` beim Löschen auch die Termine von Karte `abc-def` treffen.
- **Termin-UID** = vCard-UID + Postfix (vom BirthdayService). Fehlt die
  vCard-UID (iPhone-Export), setzt `EventBuilder` stabil `contact_to_dates-<prefix>`.
- **Gleiche vCard-UID in zwei gewählten Adressbüchern** ergibt denselben Termin:
  `dedupeByUid()` behält nur einen, sonst würde Nextcloud mit `UidConflict`
  ablehnen.

| Datumsart          | Postfix                      | Titel (Beispiel)              |
|--------------------|------------------------------|-------------------------------|
| BDAY               | (leer)                       | 🎂 Max Muster (1980)          |
| ANNIVERSARY        | `-anniversary`               | 💍 Max Muster (2004)          |
| DEATHDATE          | `-death`                     | Tod von Max Muster (2020)     |
| Apple „Anniversary"| `-anniversary` (wie oben)    | 💍 Max Muster (2004)          |
| Apple eigene Label | `-abdate-<label-slug>`       | 📅 Namenstag: Max Muster      |

Der Soll/Ist-Vergleich nutzt das ETag: `CalDavBackend` speichert `md5(ICS)`.
Gleicher Hash bedeutet keine Schreiboperation, sodass Clients nichts neu synchronisieren.

## Eingebauter Geburtstagskalender

Kein globales Abschalten nötig. Aktiviert ein Nutzer die App, merkt sie sich
den bisherigen Wert (`contact_to_dates/builtin_prev`), setzt
`dav/generateBirthdayCalendar = no` **nur für ihn** und entfernt seinen
`contact_birthdays`-Kalender. Deaktiviert er die App, wird **genau der vorherige
Wert** wiederhergestellt. Hatte der Nutzer den eingebauten Kalender vorher
schon aus, bleibt er aus. War er an, baut `BirthdayService::syncUser()` ihn neu
auf.

Klickt ein Nutzer in der Kalender-App auf „Geburtstagskalender aktivieren",
hat er beide Kalender. Das ist kein Fehler, nur doppelt.

## Änderungen in 0.2.0

| Bereich | Verhalten |
|---|---|
| Fehler pro Karte | Eine nicht verarbeitbare Karte (oder ein nicht lesbares Adressbuch) wird übersprungen. **Ihre vorhandenen Termine bleiben unverändert** (geschützter Prefix), und sie wird beim nächsten Lauf erneut versucht. Alle anderen werden abgeglichen. Status `partial`, `lastSuccess` bleibt auf dem letzten fehlerfreien Lauf. |
| Sperre | `contact_to_dates/sync/<uid>` über `ILockingProvider`, Freigabe im `finally`. Bei belegter Sperre wird ein Voll-Abgleich eingeplant statt gewartet. Verwaiste Sperren verfallen über die TTL des Locking-Backends. |
| UID-Konflikt | Feste Regel: **kleinere Adressbuch-ID gewinnt**. Im Live-Pfad löst ein Konflikt einen Voll-Abgleich aus. `apply()` löscht immer zuerst, damit die UID frei ist. Wird der Gewinner gelöscht, erscheint der andere. |
| Struktur-Events | Adressbuch gelöscht, Freigabe geändert/entzogen, Kontakt verschoben → `onStructureChanged()` → Voll-Abgleich (Job) für alle Betroffenen, **ein einziger Weg** statt Sonderlogik. Liefert ein Event nichts Verwertbares, werden alle aktiven Nutzer abgeglichen. |
| Kalender | `ensureCalendar()` liest nach einem fehlgeschlagenen Anlegen erneut (paralleler Prozess) und wirft sonst eine klare Exception. Gelöscht wird nur ein Kalender, dessen `principaluri` und `uri` exakt passen. |
| Einstellungen | Strikte Typprüfung, unbekannte Schlüssel → HTTP 400. |
| Status | `state`, `lastAttempt`, `lastSuccess`, `contactsOk`, `contactsFailed`, `writeFailures`, `events`, `lastError` (nur Fehlerart und Objekt-Kennung, **keine Kontaktdaten**). Anzeige in der Einstellungsseite und mit `occ contact_to_dates:sync <uid> --status`. |
| Frontend | Ladeanzeige, Fehler mit „Erneut laden“, abgelaufene Sitzung, nie zwei Speicher-Requests gleichzeitig, beim Verlassen wird eine offene Änderung sofort gespeichert statt verworfen. |
| Job-Argumente | `SyncUserJob` prüft `uid`, `syncUser()` prüft, ob es den Nutzer gibt. |

Tests: `php tests/run.php`. Server-Tests: siehe `TESTPLAN.md`.

## Änderungen in 0.2.1 (nach Review)

| # | Änderung |
|---|---|
| 3.1 | Schlägt beim Löschen eines Kontakts das Entfernen des Termins fehl, wird ein Voll-Abgleich eingeplant, auch bei nur einem Adressbuch. |
| 3.2 | Der Status nennt Kontaktfehler (`contactsFailed`) und Kalender-Schreibfehler (`writeFailures`) getrennt. Ein fehlgeschlagener Live-Abgleich setzt den Status auf `partial`. |
| 3.3 | `VCardUid::hasUsable()` behandelt `UID:` ohne Wert wie eine fehlende UID. Gefaltete Zeilen werden berücksichtigt. |
| 3.4 | `SafeLog`: Geloggt werden nur Objekt-Kennung, Fehlerart und Codestelle, **nie** die Exception-Meldung oder der Stacktrace, weil sie vCard-Inhalte enthalten könnten. |
| 3.5 | `events` im Status zählt nach der UID-Bereinigung. |
| Build | `package.json`, `vite.config.js` (Muster `app_template`), `Util::addStyle()`, `build-release.sh` erzeugt ein installierbares `.tar.gz`. |

## Änderungen in 0.3.0

| Bereich | Umsetzung |
|---|---|
| Händische Einträge | `SyncPlan::isOwned()`: Nur Objekte mit dem Namensmuster `ab<ID>-<32 Hex>…` gehören der App. Alles andere wird nie gelöscht oder geändert. |
| Titelvorlagen | `TitleRenderer` (reine Logik, getestet): `{token}`, `{a\|b}` (Rückfall), `[ … ]` (optionale Gruppe). Prüfung beim Speichern und live über `POST /preview`. |
| Alter | Modus pro Datumsart: `recurring` (ein Termin mit RRULE, wie bisher) oder `yearly` (Einzeltermine für 1–5 Jahre, ohne RRULE, UID `<basis>-<jahr>`, Objekt `…-<jahr>.ics`). Der Nachtlauf schiebt das Fenster am Jahreswechsel weiter. Bei unbekanntem Jahr gilt automatisch `recurring`. |
| Datum | `DateParts` liest Jahr, Monat und Tag selbst (1604, `X-APPLE-OMIT-YEAR`, `--MMDD`). Der 29.02. landet in Nicht-Schaltjahren auf dem 28.02. |
| Sprache | Intern Englisch (Tokens, Status, Logs). Oberfläche über `@nextcloud/l10n` + `l10n/de(_DE).js/json`, Rückfall Englisch. Standardvorlagen, Ordnungszahlen und Kalendername folgen der Nutzersprache. |
| Einstellungen | Neues Schema `types[…] = {enabled, mode, template}`, `yearsAhead`. |
| Objektnamen | Eigene iPhone-Daten nutzen jetzt das **rohe** Label (`-abdate-other` statt `-abdate-sonstiges`), damit sich die Namen bei einem Sprachwechsel nicht ändern. Beim ersten Abgleich nach dem Update werden diese Termine einmalig neu angelegt. |
| Store | `info.xml` zweisprachig, `README.md`, `CHANGELOG.md`, `STORE.md` (Anleitung zur Veröffentlichung). |

## Änderungen in 0.6.1

Anlass: zweite externe Prüfung (ChatGPT).

- `createObject()`: Nach einem fehlgeschlagenen Anlegen wird nur noch gelöscht,
  wenn das Objekt nachweislich im Papierkorb liegt: `getCalendarObject()` findet
  es (sieht auch den Papierkorb), `getCalendarObjects()` (nur sichtbare) aber
  nicht. Vorher konnte ein Objekt, das ein anderer Client genau zwischen dem
  Lesen der Liste und dem Anlegen sichtbar unter derselben Adresse angelegt hat,
  endgültig gelöscht werden. Zusätzlich: nur Adressen im App-Format.

## Entscheidung: Eigentum nur über den Objektnamen, keine Kennung im Termin

Mehrfach vorgeschlagen (externe Prüfungen 0.5.1 und 0.6.0): zusätzlich eine
Kennung wie `X-CONTACT2DATES-GENERATED:TRUE` in jeden Termin schreiben und vor
dem Ändern/Löschen prüfen. Bewusst **nicht** umgesetzt:

1. **Die Kennung geht beim Bearbeiten verloren.** Viele Clients (u. a. iOS)
   speichern unbekannte `X-`-Felder beim Bearbeiten nicht mit. Ein bearbeiteter
   App-Termin hätte dann keine Kennung mehr; die App würde ihn nie wieder
   aktualisieren und nie löschen, auch nicht nach Löschen des Kontakts. Die
   Kennung würde die Datenintegrität also verschlechtern.
2. **Keine reale Bedrohung.** Clients vergeben zufällige Namen (UUIDs). Ein Name
   `ab<ID>-<32 hex>[-…].ics` entsteht nie zufällig, sondern nur absichtlich, und
   zwar im App-Kalender des Nutzers. Wer dort schreiben darf (der Nutzer selbst
   oder jemand mit Schreibfreigabe), kann Termine ohnehin direkt ändern oder
   löschen. Es wird keine Berechtigungsgrenze überschritten.
3. **Kosten.** `getCalendarObjects()` liefert keinen Inhalt; die Kennung zu
   prüfen hieße, Termine einzeln zu laden.

Schutz besteht stattdessen über: vollständig verankertes Namensmuster
(`SyncPlan::isOwned`), Anlegen nur von Namen in diesem Format, Bereichsprüfung
pro Karte/Adressbuch, geschützte Prefixe bei Lesefehlern, Papierkorb-Prüfung
beim Ersetzen.

## Änderungen in 0.6.0 – Altlasten entfernt

- Keine Übernahme von Einstellungen aus früheren App-IDs (`LEGACY_APP_IDS`,
  `rawSettings()`) und aus 0.1/0.2 (`fields`) mehr.
- PHP-Namespace `OCA\ContactToDates`, Kalender-URI `contact_to_dates`,
  Ersatz-UID `contact_to_dates-<prefix>` (siehe „Name und Kennungen“).
- Papierkorb: `CalDavBackend::getCalendarByUri()` liefert auch Kalender im
  Papierkorb (keine Prüfung auf `deleted_at`, die Adresse bleibt belegt). Löschte
  ein Nutzer den Kalender in der Kalender-App, schrieb die App unsichtbar weiter.
  Jetzt: `{http://nextcloud.com/ns}deleted-at` gesetzt → `restoreCalendar()`.
- Papierkorb bei Terminen: `getCalendarObjects()` blendet gelöschte Termine aus,
  deren Adresse bleibt aber belegt; `createCalendarObject()` wirft dann
  `Forbidden`. Ein vom Nutzer gelöschter App-Termin ließ sich so bei keinem
  Abgleich neu anlegen. Jetzt: scheitert das Anlegen, prüft `getCalendarObject()` (sieht auch den
  Papierkorb); liegt dort ein Objekt, wird es endgültig gelöscht und einmal neu
  angelegt. Keine Zusatzabfrage im Normalfall. Betrifft nur Namen im App-Format.
- App deaktiviert/entfernt: Aufräumschritt `Migration\DeactivateAll`
  (`repair-steps/uninstall`, läuft laut Nextcloud bei Deaktivieren UND Entfernen,
  beides über `AppManager::disableApp()`). Pro Nutzer mit `builtin_prev` oder
  eingeschalteter App: `SyncService::deactivateUser()` = wie Ausschalten durch den
  Nutzer, Einstellungen bleiben. Ohne diesen Schritt blieb der eingebaute
  Geburtstagskalender nach dem Entfernen der App für immer aus.
  `Migration\QueueSyncAll` (`repair-steps/install`) plant beim Aktivieren den
  Abgleich für alle Nutzer mit eingeschalteter App ein.
  Grenze: Läuft genau in diesem Moment ein Abgleich eines Nutzers (Sperre belegt),
  wird dieser Nutzer übersprungen.
- Ausschalten: leerer Kalender → Papierkorb (`deleteCalendar($id, false)`), nicht
  endgültig, weil `getCalendarObjects()` gelöschte eigene Termine nicht sieht.

## Änderungen in 0.5.2 – Prüfung und Sicherheitskorrekturen

Anlass: externe Prüfung (ChatGPT) und anschließende eigene Durchsicht aller Dateien.

| Bereich | Problem | Lösung |
|---|---|---|
| Ausschalten | `disableForUser()` löschte den ganzen Kalender, auch selbst eingetragene Termine (widersprach dem Hinweis in der Oberfläche) | Nur App-Termine löschen (gleiche Eigentumsprüfung wie beim Abgleich); Kalender nur löschen, wenn danach leer. Bleibt er, steht das im Status (`calendarKept`). Löschfehler → erneuter Versuch. |
| Eigentumsprüfung | `isOwned()` prüfte nur den Anfang des Namens | Vollständig verankert: `ab<ID ≥ 1>-<32 hex>[-Endung].ics` mit `\z`. Endung bewusst großzügig, damit Termine aller Vorversionen erkannt bleiben. Zusätzlich: Anlegen nur von Namen in diesem Format. |
| Einstellungsseite | Ältere Vorschau-Antwort konnte eine neuere überschreiben; nach Korrektur einer ungültigen Vorlage wurde nicht gespeichert | Laufende Nummer je Vorschau; Speichern wartet auf ausstehende Vorschauen und wird danach nachgeholt. |
| Einstellungsseite | Etiketten wurden 1,5 s nach Adressbuch-Änderung neu geladen, evtl. vor dem Speichern | Neu laden nach erfolgreichem Speichern; überholte Antworten verwerfen. |
| Build | Abhängig vom Ordnernamen; packte alles außer einer Ausschlussliste (Risiko: Schlüsseldatei im Paket) | Arbeitsordner mit festem Namen, Positivliste, Abbruch bei `*.key`/`*.pem`/`*.csr`, `npm ci` mit `package-lock.json`. |
| Titel (eigene Durchsicht) | Zwei Durchgänge: eingesetzte Werte wurden erneut ausgewertet (Kontakt „{nickname}“ → „Max“) | Ein Durchgang über die Vorlage (Gruppe oder Token). |
| Vorlagen (eigene Durchsicht) | Steuerzeichen \x0B–\x1F, \x7F erlaubt | Alle Steuerzeichen außer Tab abgelehnt. |
| Einstellungen (eigene Durchsicht) | Gespeicherte Werte wurden beim Lesen nicht geprüft | `sanitize()`: Ungültiges → Standard. |
| Nächtlicher Abgleich (eigene Durchsicht) | Fehler bei einem Nutzer brach die Schleife für alle folgenden ab (auch `--all`) | Fehler pro Nutzer abfangen und protokollieren (ohne Inhalte). |
| Zusammenführen (eigene Durchsicht) | Sprang ein aufgenommenes „Andere“-Datum als Ersatz ein, galt dessen Vorlage statt der Gruppenart | `DateMerge` liefert die Art der Gruppe; `EventBuilder` nutzt sie. |

Bewusst nicht umgesetzt: eigene Kennung in jedem Termin zusätzlich zum Namen.
Dafür müsste jeder Abgleich jeden Termin einzeln laden; ein händisch angelegter
Termin bekommt praktisch nie einen Namen im App-Format, und im eigenen Kalender
könnte man ihn ohnehin direkt löschen.

## Name und Kennungen (0.5.0–0.6.0)

App-IDs im App Store dürfen nur Kleinbuchstaben und Unterstriche enthalten
(Zertifikat-CN, Ordnername im Archiv). Seit 0.6.0 heißt alles einheitlich:

| Was | Wert |
|---|---|
| App-ID, Ordner, Routen, Übersetzungen, `occ`-Befehl, Sperre | `contact_to_dates` |
| PHP-Namespace | `OCA\ContactToDates` |
| Kalender-URI | `contact_to_dates` |
| Ersatz-UID für Kontakte ohne UID | `contact_to_dates-<prefix>` |
| Anzeigename | „Contact2Dates – Geburtstage & Jahrestage“ (Kalendername „Geburtstage & Jahrestage“) |

Es gibt keine Übernahme von Einstellungen oder Kalendern früherer App-IDs
(0.6.0 bewusst entfernt, die App war noch nicht veröffentlicht). Beim Umstieg
von einer Vorversion: alte App deaktivieren und entfernen, deren Kalender in der
Kalender-App löschen, neue App installieren und neu einstellen.

## Änderungen in 0.4.2

Neuer Platzhalter `{customlabel}`: nur das selbst vergebene iPhone-Etikett, leer bei
Nextcloud-Feldern und Apple-Standardetiketten („Andere“, „Jahrestag“). `{label}`
bleibt unverändert (nie leer). Anwendungsfall: Geburtstag eines Kindes ohne eigene
Karte, beim Elternteil mit dem Namen als Etikett eingetragen und der Art
„Geburtstag“ zugeordnet → `🎂 {customlabel|firstname} {lastname}`.
`appleDates()` liefert dafür zusätzlich, ob es ein Standardetikett ist; ein Datum
ohne Etikett gilt als Standard „Andere“.

## Änderungen in 0.4.1

Praxisfall: Todestag in Nextcloud (`DEATHDATE`) und dasselbe Datum am iPhone mit
dem Standardetikett „Andere“ (`_$!<Other>!$_`) ergaben zwei Termine, weil „Andere“
als eigenes Datumsfeld zählt (andere Datumsart). „Andere“ global als Todestag
zuzuordnen wäre falsch.

Lösung: `DateMerge::merge($entries, $exactAcrossTypes)`, gesteuert über die
Einstellung `mergeExactDates` (Standard an). Eine reine iPhone-Gruppe der Art
`X-ABDATE` geht in einer Gruppe auf, die ein **Nextcloud-Feld** mit exakt gleichem
Tag, Monat und Jahr enthält. Ohne Jahr (auf einer der beiden Seiten) keine
Zusammenführung. Das aufgenommene iPhone-Datum liefert kein `{label}` (sonst
stünde „Sonstiges“ im Titel), bleibt aber Ersatz, falls der BirthdayService das
Nextcloud-Feld nicht bauen kann. Server-Prüfung: Szenario C, Kontakte z5/z6.

## Änderungen in 0.4.0

| Bereich | Umsetzung |
|---|---|
| Etiketten-Übersicht | `GET /labels` liest alle Karten der gewählten Adressbücher (keines gewählt: alle) und liefert jedes Etikett von `itemN.X-ABDATE` mit Anzahl, Beispielkontakt (FN), aktueller Zuordnung, Standard und Vorschlag. Gelesen wird ohne sabre (`LabelMap::labelsInCard`), damit auch Tausende Karten schnell gehen. |
| Zuordnung | Einstellung `labels[<schlüssel>] = {type, asTitle}`, `type` ∈ BDAY, ANNIVERSARY, DEATHDATE, X-ABDATE, ignore. Ohne Zuordnung gilt das Verhalten bis 0.3.x: Apple-„Anniversary“ → Jahrestag, alles andere → eigene Datumsfelder. |
| Vereinheitlichen | `LabelMap::key()`: Apple-Hülle `_$!<…>!$_` weg, Unicode NFC (falls intl vorhanden), Variantenzeichen U+FE0E/FE0F und Nullbreiten-Zeichen weg, Leerraum zusammengefasst, klein. |
| Vorschlag | nach dem ersten Zeichen (✝ ✞ ✟ † 🕯 ⚰ ⚱ → Todestag, 🎂 🎁 🎈 → Geburtstag, 💍 💒 💑 👰 ❤ → Jahrestag). Nur angezeigt, nie automatisch übernommen. |
| Zusammenführen | `DateMerge` (reine Logik): gleiche Datumsart + gleicher Monat/Tag + Jahr gleich oder fehlend → ein Termin. Basis: Eintrag mit Jahr, dann Nextcloud-Feld, dann Lesereihenfolge. Liefert der BirthdayService für die Basis nichts, springt der nächste Eintrag ein. `{label}` und „Etikett als Titel“ kommen vom iPhone-Eintrag. |
| Objektnamen | unverändert aus dem Feld der Basis (`-death`, `-abdate-<slug>` …). Wird ein am iPhone eingetragener Todestag in Nextcloud ergänzt, wechselt der Termin einmalig von `-abdate-…` zu `-death`. Die alte Regel „Apple-Anniversary entfällt, wenn ANNIVERSARY existiert“ ist durch das Zusammenführen ersetzt; gleiche Daten ergeben weiterhin denselben Termin wie bisher. |
| Grenze | Zusammengeführt wird nur innerhalb einer Karte. „✝ Hannes“ auf der Karte seiner Frau und DEATHDATE auf seiner eigenen Karte bleiben zwei Termine (dann das Etikett auf „Ignorieren“ stellen). |

Tests: 12 neue Logiktests (Vereinheitlichen, Lesen gefalteter Karten, Zuordnung,
Vorschläge, Prüfung, Einstellungen, Zusammenführen inkl. Ersatzreihenfolge),
per Mutationstest geprüft. Server: Szenario C in `tests/server/eventbuilder-check.php`
mit `tests/fixtures/zusammenfuehren.vcf`.

## Änderungen in 0.2.2 (Praxistest)

Der erste Serverlauf zeigte: Bei einem Kontakt mit Apple-„Anniversary“
fehlten **alle** Apple-Daten. Ursache: `BirthdayService` wandelt in vCard 4.0
um, und sabre/vobject macht dabei aus `itemN.X-ABDATE` mit Label
`_$!<Anniversary>!$_` selbst ein `ANNIVERSARY;VALUE=UNKNOWN`. Das ist nicht
lesbar und stand in der Kopie **vor** dem von uns gesetzten Datum.
Lösung: In der Kopie werden alle `ANNIVERSARY`, `X-ANNIVERSARY`, `X-ABDATE`
und `X-ABLABEL` entfernt, bevor das eine gewünschte Datum gesetzt wird. Es
wird nur noch `X-APPLE-OMIT-YEAR` übernommen.

Nebenbefund: Deshalb zeigt auch Nextclouds **eingebauter** Geburtstagskalender
keine iPhone-Jahrestage an.

Neu: `tests/server/eventbuilder-check.php` prüft den echten `EventBuilder` auf
dem Server gegen alle Testkontakte (8 erwartete Termine).

## Bei einer neuen Nextcloud-Hauptversion prüfen

Siehe `TESTPLAN.md`, Teil B (auch für die Getter der Struktur-Events).
Für Nextcloud 35 ist das erledigt. Bei jeder neuen Hauptversion erneut:

```
F=/var/www/nextcloud/apps/dav/lib/CalDAV/CalDavBackend.php
grep -n "public function getCalendarObjects\|public function updateCalendarObject\|public function deleteCalendarObject\|public function createCalendarObject" $F
grep -n "'etag' =>" $F | head
grep -n "md5(\$calendarData)" $F
```

Erwartet:
- `deleteCalendarObject($calendarId, $objectUri, $calendarType = …, bool $forceDeletePermanently = false)`
- `getCalendarObjects` liefert `'etag' => '"' . … . '"'`, und das etag ist `md5($calendarData)`

Weicht das ETag ab, funktioniert alles trotzdem. Es wird dann nur bei jedem
Abgleich unnötig neu geschrieben.

## Risiken / Wartung

- `OCA\DAV\…`-Klassen sind **intern** (nicht `OCP`). Nach jedem
  Major-Update testen; `max-version` in `info.xml` anheben.
- `buildDateFromContact()` respektiert `X-NC-EXCLUDE-FROM-BIRTHDAY-CALENDAR`.
  Solche Kontakte erscheinen auch hier nicht. Das ist gewollt, aber zu beachten.
- Von der App erzeugte Termine werden beim nächsten Abgleich zurückgesetzt,
  wenn man sie von Hand ändert. Selbst eingetragene Termine bleiben erhalten
  (seit 0.3.0 beim Abgleich, seit 0.5.2 auch beim Ausschalten).

## Reihenfolge der Umsetzung

1. `info.xml`, `Application.php`, `EventBuilder`, `SyncService::syncUser()`,
   per `occ`-Kommando oder Testjob für **einen** Nutzer prüfen
2. `CardListener` → Live-Aktualisierung
3. `SettingsService` + `SettingsController` (mit curl testen)
4. `PersonalSettings.vue`: `sh build-release.sh` (siehe `TESTPLAN.md`, Teil C)
5. `NightlySyncJob`, Aufräumen beim Deaktivieren

## Review 05.12.2026 – behobene Fehler

| # | Schwere | Problem | Lösung |
|---|---------|---------|--------|
| 1 | hoch | Prefix aus Adressbuch-**URI**: geteilte Bücher heißen beim Empfänger anders (`…_shared_by_…`). Live-Event und Voll-Abgleich hätten verschiedene Namen erzeugt, was zu doppelten Terminen bzw. ständigem Löschen und Neuanlegen geführt hätte | Adressbuch-**ID** verwenden |
| 2 | hoch | Prefix-Kollision: Beim Löschen von Karte `abc` wären auch Termine von `abc-def` gelöscht worden (`str_starts_with`) | `md5(karten-uri)` mit fester Länge |
| 3 | hoch | Karten ohne UID (iPhone): Der BirthdayService prüft die UID nicht, alle Geburtstage hätten die UID `""` bekommen, was nach dem ersten Termin zu `UidConflict` geführt hätte | `ensureUid()` mit stabiler UID |
| 4 | mittel | Gleiche vCard-UID in zwei gewählten Adressbüchern führt zu `UidConflict` und Abbruch des ganzen Abgleichs | `dedupeByUid()` + `try/catch` pro Termin |
| 5 | mittel | Parameter von `X-ABDATE` wurden als Objekte statt als Werte kopiert, `X-APPLE-OMIT-YEAR` wäre evtl. verloren gegangen | als `Name => Wert` kopieren |
| 6 | mittel | Zwei Apple-Daten mit gleichem Label: Das zweite hätte das erste überschrieben | laufende Nummer anhängen |
| 7 | mittel | Beim Deaktivieren wurde der eingebaute Kalender immer eingeschaltet, auch wenn der Nutzer ihn vorher selbst aus hatte | vorherigen Wert merken (`builtin_prev`) |
| 8 | mittel | Vue: `@update:model-value="save"` lief evtl. **vor** der v-model-Aktualisierung, es wäre der alte Stand gespeichert worden. Jeder Klick ergab außerdem einen eigenen Request | `watch` (deep) + 600 ms Entprellung |
| 9 | gering | Sektion `groupware` in den persönlichen Einstellungen ist nicht gesichert vorhanden | eigene `PersonalSection` |
| 10 | gering | `$userId` war nicht nullable, ohne Login wäre ein DI-Fehler statt 401 gekommen | `?string` + 401 |
| 11 | gering | `NcSelect` ohne `input-label` (Barrierefreiheit, Konsolenwarnung) | ergänzt |

Gegen den Nextcloud-Quellcode bestätigt: Event-Klassen und Getter
(`getAddressBookId()`, `getCardData()['uri'|'carddata']`),
`BirthdayService::buildDateFromContact()` (vCard 4.0, FN Pflicht, 1604 /
X-APPLE-OMIT-YEAR, VALARM aus Offset), `BIRTHDAY_CALENDAR_URI`,
`syncUser()`, Freigabe-Schlüssel `{http://owncloud.org/ns}principal`,
`createCalendar()`, `deleteCalendar()`, `getCalendarByUri()`.
