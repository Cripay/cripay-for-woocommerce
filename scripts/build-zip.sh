#!/usr/bin/env bash
# Builds the WordPress.org submission zip: plugins/woocommerce/dist/cripay-for-woocommerce.zip, with the plugin in a
# folder named after its slug and nothing that is not part of the plugin (tests, scripts, marketplace assets), and
# copies it to apps/web/public/downloads/, where cripay.app serves it (apps/web/lib/integrations/plugin-zip.test.ts
# checks that copy against the source).
#   ./plugins/woocommerce/scripts/build-zip.sh
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
slug="cripay-for-woocommerce"
out="$here/dist"
rm -rf "$out"
mkdir -p "$out/$slug"
cp "$here/$slug.php" "$here/readme.txt" "$here/uninstall.php" "$out/$slug/"
cp -R "$here/includes" "$here/assets" "$here/languages" "$out/$slug/"
find "$out/$slug" -name '.DS_Store' -delete
# Every directory gets an empty index.php, so a server that lists directories shows nothing.
find "$out/$slug" -type d -exec sh -c 'test -f "$1/index.php" || printf "<?php\n// Silence is golden.\n" > "$1/index.php"' _ {} \;
(cd "$out" && zip -qr -X "$slug.zip" "$slug")
web="$here/../../apps/web/public/downloads"
mkdir -p "$web"
cp "$out/$slug.zip" "$web/$slug.zip"
echo "$out/$slug.zip ($(du -h "$out/$slug.zip" | cut -f1)), copied to apps/web/public/downloads/"
