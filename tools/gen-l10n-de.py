import json, re, sys
app = sys.argv[1]
de = {
 "Address books": "Adressbücher",
 "Labels from the iPhone": "Etiketten vom iPhone",
 "Dates entered on the iPhone carry a label. Assign each label to a kind of date. If a contact has two dates of the same kind on the same day (e.g. entered on the iPhone and in Nextcloud), only one event is created.":
   "Am iPhone eingetragene Daten haben ein Etikett. Hier wird jedes Etikett einer Datumsart zugeordnet. Hat ein Kontakt zwei Daten derselben Art am selben Tag (z. B. am iPhone und in Nextcloud eingetragen), entsteht nur ein Termin.",
 "Labels could not be loaded.": "Etiketten konnten nicht geladen werden.",
 "No labels found in the selected address books.": "In den gewählten Adressbüchern wurden keine Etiketten gefunden.",
 "Contacts": "Kontakte",
 "Kind of date": "Datumsart",
 "Label as title": "Etikett als Titel",
 "new": "neu",
 "Kind of date for {label}": "Datumsart für {label}",
 "Ignore": "Ignorieren",
 "default": "Standard",
 "Suggestion: {type}": "Vorschlag: {type}",
 "This kind of date is switched off above.": "Diese Datumsart ist oben ausgeschaltet.",
 "Reset assignment": "Zuordnung zurücksetzen",
 "“Label as title”: the event is called exactly like the label, e.g. “✝ Hannes”, without the title template.":
   "„Etikett als Titel“: Der Termin heißt genau wie das Etikett, z. B. „✝ Hannes“, ohne Titelvorlage.",
 "Search labels again": "Etiketten neu einlesen",
 "While the app is enabled, the calendar is restored if it is deleted in the Calendar app. To remove it, turn the app off here.":
   "Solange die App eingeschaltet ist, wird der Kalender wiederhergestellt, wenn er in der Kalender-App gelöscht wird. Zum Entfernen schalte die App hier aus.",
 "Disabled · The calendar was kept because it contains events you added yourself. You can delete it in the Calendar app.":
   "Ausgeschaltet · Der Kalender wurde behalten, weil er selbst eingetragene Termine enthält. Du kannst ihn in der Kalender-App löschen.",
 "iPhone label or first name": "iPhone-Etikett oder Vorname",
 "{customlabel} is only the label you set yourself on the iPhone and empty otherwise, e.g. {customlabel|firstname} for the birthday of a child entered on the parent’s contact with the child’s name as label.":
   "{customlabel} ist nur das selbst vergebene iPhone-Etikett und sonst leer – z. B. {customlabel|firstname} für den Geburtstag eines Kindes, der beim Kontakt eines Elternteils mit dem Namen des Kindes als Etikett eingetragen ist.",
 "Merge “Other dates” with a date from Nextcloud on exactly the same day (day, month and year)":
   "„Eigene Datumsfelder“ mit einem Nextcloud-Datum am exakt gleichen Tag (Tag, Monat und Jahr) zusammenführen",
 "Example: a date of death entered in Nextcloud and the same date with the iPhone label “Other” give one event “date of death”.":
   "Beispiel: Ein in Nextcloud eingetragener Todestag und dasselbe Datum mit dem iPhone-Etikett „Andere“ ergeben einen Termin „Todestag“.",
 "_%n address book could not be read_::_%n address books could not be read_": ["%n Adressbuch konnte nicht gelesen werden", "%n Adressbücher konnten nicht gelesen werden"],
 "Age / years": "Alter / Jahre",
 "Anniversaries": "Jahrestage",
 "Birthdays": "Geburtstage",
 "Birthdays & Anniversaries": "Geburtstage & Jahrestage",
 "Choose which address books and kinds of dates go into the calendar “Birthdays & Anniversaries”. The built-in birthday calendar is turned off for you while this is active.":
   "Hier wird festgelegt, welche Adressbücher und Datumsarten in den Kalender „Geburtstage & Jahrestage“ kommen. Der eingebaute Geburtstagskalender ist währenddessen abgeschaltet.",
 "Create events for": "Termine anlegen für",
 "Dates of death": "Todestage",
 "Default": "Standard",
 "Disabled": "Deaktiviert",
 "Enable": "Aktivieren",
 "Error: {error}": "Fehler: {error}",
 "First name": "Vorname",
 "Full name": "Ganzer Name",
 "Invalid title": "Ungültiger Titel",
 "Kinds of dates": "Datumsarten",
 "Label": "Bezeichnung",
 "Last attempt: {time}": "Letzter Versuch: {time}",
 "Last name": "Nachname",
 "Last synchronised: {time} · {events} events from {contacts} contacts · no errors": "Zuletzt abgeglichen: {time} · {events} Termine aus {contacts} Kontakten · keine Fehler",
 "Never synchronised": "Noch nie abgeglichen",
 "Nickname or first name": "Spitzname oder Vorname",
 "No address books found.": "Keine Adressbücher gefunden.",
 "None": "Keine",
 "On the day, 9:00": "Am Tag selbst, 9:00",
 "One recurring event": "Ein wiederkehrender Termin",
 "One week before, 9:00": "Eine Woche vorher, 9:00",
 "Ordinal (e.g. 22nd)": "Ordnungszahl (z. B. 22.)",
 "Other dates (iPhone)": "Eigene Datumsfelder (iPhone)",
 "Preview": "Vorschau",
 "Reload": "Erneut laden",
 "Reminder": "Erinnerung",
 "Saved – the calendar will be updated with the next background job": "Gespeichert – der Kalender wird beim nächsten Hintergrundjob aktualisiert",
 "Saving failed": "Speichern fehlgeschlagen",
 "Separate events": "Einzeltermine",
 "Separate events per year (with age)": "Einzeltermine je Jahr (mit Alter)",
 "Session expired – please reload the page.": "Sitzung abgelaufen – bitte Seite neu laden.",
 "Settings could not be loaded.": "Einstellungen konnten nicht geladen werden.",
 "Status": "Status",
 "Synchronisation is scheduled (runs with the next background job)": "Abgleich ist eingeplant (läuft mit dem nächsten Hintergrundjob)",
 "Text in [square brackets] is left out when a value inside it is empty, e.g. the age of a contact without a known year.": "Text in [eckigen Klammern] entfällt, wenn ein Wert darin leer ist – z. B. das Alter bei einem Kontakt ohne bekanntes Jahr.",
 "The day before, 9:00": "Am Vortag, 9:00",
 "Title": "Titel",
 "Year": "Jahr",
 "You can add your own events to this calendar; they are kept. Changes to generated events are overwritten at the next synchronisation.": "Eigene Termine in diesem Kalender bleiben erhalten. Änderungen an erzeugten Terminen werden beim nächsten Abgleich überschrieben.",
 "last without errors: {time}": "zuletzt fehlerfrei: {time}",
 "saving …": "wird gespeichert …",
 "shared": "geteilt",
 "this year only": "nur dieses Jahr",
 "“Label” is the name of the kind of date in your language, or the label set on the iPhone.": "„Bezeichnung“ ist der Name der Datumsart in deiner Sprache oder die am iPhone vergebene Bezeichnung.",
 "_this year and the next year_::_this year and the next %n years_": ["dieses und nächstes Jahr", "dieses und die nächsten %n Jahre"],
 "_%n contact could not be processed – its existing events are kept_::_%n contacts could not be processed – their existing events are kept_":
   ["%n Kontakt nicht verarbeitbar – seine bisherigen Termine bleiben erhalten", "%n Kontakte nicht verarbeitbar – ihre bisherigen Termine bleiben erhalten"],
 "_%n calendar change failed – will be retried_::_%n calendar changes failed – will be retried_":
   ["%n Kalender-Änderung fehlgeschlagen – wird erneut versucht", "%n Kalender-Änderungen fehlgeschlagen – werden erneut versucht"],
}
# Vollständigkeit gegen den Quellcode prüfen
src = open('src/PersonalSettings.vue').read() + open('lib/Settings/PersonalSection.php').read()
singles = set(re.findall(r"\bt\('contact_to_dates',\s*'((?:[^'\\]|\\.)*)'", src)) | set(re.findall(r"->t\('((?:[^'\\]|\\.)*)'", src))
plurals = {f"_{a}_::_{b}_" for a, b in re.findall(r"\bn\('contact_to_dates',\s*'((?:[^'\\]|\\.)*)',\s*'((?:[^'\\]|\\.)*)'", src)}
need = singles | plurals
missing = need - de.keys(); extra = de.keys() - need
assert not missing, f"fehlt: {missing}"
assert not extra, f"überzählig: {extra}"
plural = "nplurals=2; plural=(n != 1);"
# de = „du“, de_DE = „Sie“ (Nextcloud-Konvention) – nur wo es einen Unterschied macht
formal = dict(de)
formal["{customlabel} is only the label you set yourself on the iPhone and empty otherwise, e.g. {customlabel|firstname} for the birthday of a child entered on the parent’s contact with the child’s name as label."] = "{customlabel} ist nur das selbst vergebene iPhone-Etikett und sonst leer – z. B. {customlabel|firstname} für den Geburtstag eines Kindes, der beim Kontakt eines Elternteils mit dem Namen des Kindes als Etikett eingetragen ist."
formal["Disabled · The calendar was kept because it contains events you added yourself. You can delete it in the Calendar app."] = "Ausgeschaltet · Der Kalender wurde behalten, weil er selbst eingetragene Termine enthält. Sie können ihn in der Kalender-App löschen."
formal["While the app is enabled, the calendar is restored if it is deleted in the Calendar app. To remove it, turn the app off here."] = "Solange die App eingeschaltet ist, wird der Kalender wiederhergestellt, wenn er in der Kalender-App gelöscht wird. Zum Entfernen schalten Sie die App hier aus."
formal["“Label” is the name of the kind of date in your language, or the label set on the iPhone."] = "„Bezeichnung“ ist der Name der Datumsart in Ihrer Sprache oder die am iPhone vergebene Bezeichnung."
for lang, de in [("de", de), ("de_DE", formal)]:
    json.dump({"translations": de, "pluralForm": plural}, open(f"l10n/{lang}.json", "w"), ensure_ascii=False, indent=4)
    open(f"l10n/{lang}.js", "w").write(f'OC.L10N.register(\n    "{app}",\n    {json.dumps(de, ensure_ascii=False, indent=4)},\n"{plural}");\n')
print(f"{len(need)} Texte, de + de_DE geschrieben, vollständig")
