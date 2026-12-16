#!/bin/sh
# Build the release archive expected by the GLPI marketplace:
# dist/glpi-onedrivestatus-<version>.tar.bz2 containing a single "onedrivestatus" folder.
# Usage: tools/build_release.sh   (from the repository root, with git)
set -e
VERSION=$(sed -n "s/^define('PLUGIN_ONEDRIVESTATUS_VERSION', '\(.*\)');/\1/p" setup.php)
mkdir -p dist
if [ -d .git ]; then
    git archive --format=tar --prefix=onedrivestatus/ HEAD | bzip2 -9 > "dist/glpi-onedrivestatus-$VERSION.tar.bz2"
else
    TMP=$(mktemp -d)
    mkdir "$TMP/onedrivestatus"
    tar --exclude=./.git --exclude=./dist --exclude=./tools --exclude=./screenshots --exclude=./pics \
        --exclude=./onedrivestatus.xml --exclude=./GUIDE-PUBLICATION.md --exclude=./.gitattributes --exclude=./.gitignore -cf - . | tar -xf - -C "$TMP/onedrivestatus"
    tar -C "$TMP" -cjf "dist/glpi-onedrivestatus-$VERSION.tar.bz2" onedrivestatus
    rm -rf "$TMP"
fi
echo "dist/glpi-onedrivestatus-$VERSION.tar.bz2"
