# Veröffentlichung im Nextcloud App Store

Kurzfassung der offiziellen Anleitung
(https://nextcloudappstore.readthedocs.io/en/latest/developer.html).

## Einmalig

1. **Öffentliches Repository** auf GitHub (oder GitLab) anlegen, Lizenz AGPL-3.0.
   In `appinfo/info.xml` die `OWNER`-Platzhalter bei `website`, `bugs` und
   `repository` ersetzen und einen Screenshot ergänzen.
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
2. `sh build-release.sh` (Tests → Build → `contact_to_dates-<version>.tar.gz`).
3. Archiv **signieren** (Code-Signing ist im Store Pflicht):
   ```
   sudo -u www-data php occ integrity:sign-app \
     --privateKey=$HOME/.nextcloud/certificates/contact_to_dates.key \
     --certificate=$HOME/.nextcloud/certificates/contact_to_dates.crt \
     --path=/pfad/zu/entpackt/contact_to_dates
   ```
   Das erzeugt `appinfo/signature.json`. Danach das Archiv neu packen.
4. Archiv als GitHub-Release hochladen und die Signatur des Archivs erzeugen:
   ```
   openssl dgst -sha512 -sign ~/.nextcloud/certificates/contact_to_dates.key contact_to_dates-<version>.tar.gz | openssl base64
   ```
5. Release unter https://apps.nextcloud.com/developer/apps/releases/new mit
   Download-URL und Signatur eintragen (oder per API mit dem Token).

## Verpflichtung

Nutzer erwarten zu jeder Nextcloud-Hauptversion (etwa zweimal im Jahr) eine
kompatible Version. Mindestens: Prüfskript laufen lassen, `max-version`
anheben, Release. Die App nutzt interne DAV-Klassen (`OCA\DAV\…`). Ändern
sich diese, sind Anpassungen nötig. Das Prüfskript zeigt das sofort.
