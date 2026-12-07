#!/bin/sh
# Baut ein installierbares Paket contact_to_dates-<version>.tar.gz
# Aufruf im App-Verzeichnis:  sh build-release.sh
#
# 0.5.2:
#  - Funktioniert unabhängig vom Namen des Ordners (z. B. nach "Download ZIP"
#    von GitHub: contact_to_dates-main). Gepackt wird aus einem Arbeitsordner,
#    der immer contact_to_dates heißt (Pflicht für den App Store).
#  - Positivliste: Ins Paket kommen NUR die unten genannten Ordner und Dateien.
#    Was sonst im Ordner liegt (Schlüssel, Notizen, .env …), kann nicht
#    versehentlich veröffentlicht werden.
#  - Frontend ausschließlich mit "npm ci": genau die in package-lock.json
#    festgeschriebenen Versionen, node_modules wird dabei frisch angelegt.
#    Ohne package-lock.json bricht der Build ab (kein stilles "npm install").
#  - Das Paket landet neben dem App-Ordner.
set -eu

APP_ID=contact_to_dates
APP_DIR=$(cd "$(dirname "$0")" && pwd)
cd "$APP_DIR"

test -f appinfo/info.xml || { echo "appinfo/info.xml fehlt – im richtigen Ordner?"; exit 1; }
grep -q "<id>$APP_ID</id>" appinfo/info.xml || { echo "info.xml hat nicht die ID $APP_ID"; exit 1; }
VERSION=$(sed -n 's:.*<version>\([0-9][0-9.]*\)</version>.*:\1:p' appinfo/info.xml | head -n 1)
case "$VERSION" in
	''|*[!0-9.]*) echo "Version in info.xml nicht lesbar"; exit 1 ;;
esac

# 1. Tests
php tests/run.php

# 2. Frontend – nur mit festgeschriebenen Versionen
if [ ! -f package-lock.json ]; then
	echo "Abbruch: package-lock.json fehlt."
	echo "Einmalig erzeugen und einchecken:"
	echo "  npm install && git add package-lock.json && git commit -m 'package-lock.json'"
	exit 1
fi
if command -v git >/dev/null 2>&1 && git -C "$APP_DIR" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
	if ! git -C "$APP_DIR" ls-files --error-unmatch package-lock.json >/dev/null 2>&1; then
		echo "Warnung: package-lock.json ist nicht eingecheckt – der Build ist so für andere nicht nachvollziehbar."
	elif ! git -C "$APP_DIR" diff --quiet -- package.json package-lock.json; then
		echo "Warnung: package.json oder package-lock.json hat nicht eingecheckte Änderungen."
	fi
fi
npm ci            # bricht ab, wenn package.json und package-lock.json nicht zusammenpassen
npm run build
test -f "js/$APP_ID-main.mjs" || { echo "Build fehlgeschlagen: js/$APP_ID-main.mjs fehlt"; exit 1; }

# 3. Arbeitsordner mit genau dem Paketinhalt
STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT INT TERM
mkdir "$STAGE/$APP_ID"
for f in appinfo lib l10n templates js css img README.md CHANGELOG.md LICENSE COPYING; do
	if [ -e "$f" ]; then
		cp -R "$f" "$STAGE/$APP_ID/"
	fi
done
for f in appinfo lib l10n templates js; do
	test -e "$STAGE/$APP_ID/$f" || { echo "Pflichtordner $f fehlt"; exit 1; }
done

# 4. Letzte Sicherung: keine Schlüssel/Zertifikatsanfragen im Paket
if find "$STAGE/$APP_ID" -type f \( -name '*.key' -o -name '*.pem' -o -name '*.csr' -o -name '*.p12' -o -name '.env*' \) | grep -q .; then
	echo "Abbruch: Schlüssel- oder Geheimnisdatei im Paket gefunden:"
	find "$STAGE/$APP_ID" -type f \( -name '*.key' -o -name '*.pem' -o -name '*.csr' -o -name '*.p12' -o -name '.env*' \)
	exit 1
fi

# 5. Packen (neben dem App-Ordner)
OUT_DIR=$(dirname "$APP_DIR")
OUT="$OUT_DIR/$APP_ID-$VERSION.tar.gz"
tar -C "$STAGE" -czf "$OUT" "$APP_ID"
echo "Fertig: $OUT"
