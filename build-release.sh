#!/bin/sh
# Baut ein installierbares Paket contact2dates-<version>.tar.gz
# (ohne Quell-/Testdateien, mit gebautem Frontend).
# Aufruf im App-Verzeichnis:  sh build-release.sh
set -eu
VERSION=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
php tests/run.php
npm install
npm run build
test -f js/contact2dates-main.mjs || { echo "Build fehlgeschlagen: js/contact2dates-main.mjs fehlt"; exit 1; }
cd ..
tar --exclude='contact2dates/node_modules' --exclude='contact2dates/src' \
    --exclude='contact2dates/tests' --exclude='contact2dates/.git*' \
    --exclude='contact2dates/build-release.sh' --exclude='contact2dates/tools' \
    -czf "contact2dates-$VERSION.tar.gz" contact2dates
echo "Fertig: $(pwd)/contact2dates-$VERSION.tar.gz"
