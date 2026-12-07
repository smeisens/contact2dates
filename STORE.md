# Veröffentlichung im Nextcloud App Store

Kurzfassung der offiziellen Anleitung
(https://nextcloudappstore.readthedocs.io/en/latest/developer.html)
und https://docs.nextcloud.com/server/stable/developer_manual/app_publishing_maintenance/code_signing.html.

## Einmalig

1. **Öffentliches Repository** auf GitHub (oder GitLab) anlegen, Lizenz AGPL-3.0.
   (erledigt: https://github.com/smeisens/contact_to_dates, Adressen in `info.xml`
   eingetragen). Screenshots ergänzen, siehe `info.xml`.
2. **Konto** auf https://apps.nextcloud.com anlegen und im Profil unter
   „API-Token“ einen Token erzeugen (für automatische Uploads).
3. **Schlüssel und Zertifikatsanfrage** erzeugen. Den Schlüssel NIE ins
   Repository legen, sondern privat sichern:
   ```
   mkdir -p ~/.nextcloud/certificates && cd ~/.nextcloud/certificates
   openssl req -nodes -newkey rsa:4096 -keyout contact_to_dates.key -out contact_to_dates.csr -subj "/CN=contact_to_dates"
   chmod 600 contact_to_dates.key
   ```
4. Den Inhalt von `contact_to_dates.csr` als Pull Request in
   https://github.com/nextcloud/app-certificate-requests einreichen (Datei
   `contact_to_dates/contact_to_dates.csr`). Im GitHub-Profil muss die Mail-Adresse
   sichtbar sein. Nach der Freigabe das Zertifikat als `contact_to_dates.crt`
   neben den Schlüssel legen.
5. **App-ID registrieren** (reserviert den Namen dauerhaft):
   ```
   echo -n "contact_to_dates" | openssl dgst -sha512 -sign ~/.nextcloud/certificates/contact_to_dates.key | openssl base64
   ```
   Die Ausgabe und den Inhalt von `contact_to_dates.crt` unter
   https://apps.nextcloud.com/developer/apps/new eintragen.

## Pro Release

1. Version in `appinfo/info.xml` und `package.json` erhöhen, `CHANGELOG.md`
   ergänzen. Bei neuer Nextcloud-Hauptversion `max-version` anheben, vorher
   `tests/server/eventbuilder-check.php` auf der neuen Version laufen lassen.
2. Code committen und pushen.
3. `sh build-release.sh` → `../contact_to_dates-<version>.tar.gz`
   (Tests → `npm ci` → Build → nur die App-Dateien, Schlüsseldateien werden abgelehnt).
4. Am eigenen Server installieren und testen (siehe `TESTPLAN.md`).
   Für ein Update die App **nicht deaktivieren** (das löst das Aufräumen bei allen
   Nutzern aus), sondern nur den Ordner ersetzen und `occ upgrade` ausführen:
   ```
   cd /var/www/nextcloud
   mv custom_apps/contact_to_dates /root/contact_to_dates-backup
   tar -xzf contact_to_dates-<version>.tar.gz -C custom_apps
   chown -R www-data:www-data custom_apps/contact_to_dates
   sudo -u www-data php occ upgrade
   ```
5. **Code-Signatur (empfohlen, für „Featured“-Apps Pflicht).** Sie legt
   `appinfo/signature.json` ins Paket; Nextcloud prüft damit, dass niemand die
   Dateien verändert hat. Wer einmal signiert, sollte jedes weitere Release
   ebenfalls signieren. Am Server (dort gibt es `occ`):
   ```
   V=0.5.2
   mkdir -p /tmp/c2d && tar -xzf contact_to_dates-$V.tar.gz -C /tmp/c2d
   chown -R www-data /tmp/c2d
   sudo -u www-data php /var/www/nextcloud/occ integrity:sign-app \
     --privateKey=/pfad/zu/contact_to_dates.key \
     --certificate=/pfad/zu/contact_to_dates.crt \
     --path=/tmp/c2d/contact_to_dates
   tar -C /tmp/c2d -czf contact_to_dates-$V.tar.gz contact_to_dates
   rm -rf /tmp/c2d
   ```
   Den Schlüssel dafür nur kurz auf den Server kopieren und danach löschen
   (oder `occ` auf einer lokalen Test-Nextcloud verwenden).
6. Auf GitHub: **Releases → Draft a new release**, Tag `v<version>`, Text aus
   `CHANGELOG.md`, das `.tar.gz` anhängen, veröffentlichen.
7. Signatur des Archivs erzeugen (über die Datei, die auf GitHub liegt):
   ```
   openssl dgst -sha512 -sign ~/.nextcloud/certificates/contact_to_dates.key contact_to_dates-<version>.tar.gz | openssl base64
   ```
8. Unter https://apps.nextcloud.com/developer/apps/releases/new die
   Download-Adresse des Release-Anhangs und die Signatur eintragen.

## Verpflichtung

Nutzer erwarten zu jeder Nextcloud-Hauptversion (etwa zweimal im Jahr) eine
kompatible Version. Mindestens: Prüfskript laufen lassen, `max-version`
anheben, Release. Die App nutzt interne DAV-Klassen (`OCA\DAV\…`). Ändern
sich diese, sind Anpassungen nötig. Das Prüfskript zeigt das sofort.
