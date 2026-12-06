#!/bin/sh
# Baut ein installierbares Paket contact_to_dates-<version>.tar.gz
# (ohne Quell-/Testdateien, mit gebautem Frontend).
# Aufruf im App-Verzeichnis:  sh build-release.sh
set -eu
VERSION=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
php tests/run.php
npm install
npm run build
test -f js/contact_to_dates-main.mjs || { echo "Build fehlgeschlagen: js/contact_to_dates-main.mjs fehlt"; exit 1; }
cd ..
tar --exclude='contact_to_dates/node_modules' --exclude='contact_to_dates/src' \
    --exclude='contact_to_dates/tests' --exclude='contact_to_dates/.git*' \
    --exclude='contact_to_dates/build-release.sh' --exclude='contact_to_dates/tools' \
    -czf "contact_to_dates-$VERSION.tar.gz" contact_to_dates
echo "Fertig: $(pwd)/contact_to_dates-$VERSION.tar.gz"
