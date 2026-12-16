#!/usr/bin/env python3
"""Writes the bundled Spanish and Portuguese translations of Cripay for WooCommerce.

   1. Regenerate the template after changing any string (wp-cli in Docker, nothing to install):
        docker run --rm -v "$PWD/plugins/woocommerce:/plugin" -w /plugin wordpress:cli-php8.3 \
          wp i18n make-pot . languages/cripay-for-woocommerce.pot --slug=cripay-for-woocommerce \
          --exclude=dist,tests,scripts,.wordpress-org --headers='{"Report-Msgid-Bugs-To":"https://wordpress.org/support/plugin/cripay-for-woocommerce"}'
   2. Add the new strings to scripts/translations.py (msgid -> (Spanish, Brazilian Portuguese)).
   3. python3 plugins/woocommerce/scripts/build-translations.py   (needs msgfmt from gettext)

It fails when a string of the template has no translation, so a release never ships half-translated.
"""
import os
import re
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
from translations import T  # noqa: E402

ROOT = os.path.dirname(HERE)
LANG_DIR = os.path.join(ROOT, "languages")
POT = os.path.join(LANG_DIR, "cripay-for-woocommerce.pot")
# Locale -> index in T's tuples (0 Spanish, 1 Portuguese). WordPress picks the file of the site's exact locale.
LOCALES = {"es_ES": 0, "es_AR": 0, "es_MX": 0, "es_CO": 0, "es_CL": 0, "pt_BR": 1, "pt_PT": 1}


def esc(s):
    return s.replace("\\", "\\\\").replace('"', '\\"')


def main():
    entries = open(POT, encoding="utf-8").read().split("\n\n")[1:]
    missing = []
    for locale, idx in LOCALES.items():
        lines = [
            "# Translation of Cripay for WooCommerce.",
            "# This file is distributed under the same license as the plugin (GPLv2 or later).",
            'msgid ""',
            'msgstr ""',
            '"Project-Id-Version: Cripay for WooCommerce\\n"',
            '"MIME-Version: 1.0\\n"',
            '"Content-Type: text/plain; charset=UTF-8\\n"',
            '"Content-Transfer-Encoding: 8bit\\n"',
            f'"Language: {locale}\\n"',
            '"Plural-Forms: nplurals=2; plural=(n != 1);\\n"',
            '"X-Domain: cripay-for-woocommerce\\n"',
            "",
        ]
        for entry in entries:
            m = re.search(r'^msgid "(.*)"$', entry, re.M)
            if not m:
                continue
            raw = m.group(1)
            key = raw.replace('\\"', '"').replace("\\\\", "\\")
            if key not in T:
                missing.append(key)
                continue
            comments = [line for line in entry.split("\n") if line.startswith("#")]
            lines += comments + [f'msgid "{raw}"', f'msgstr "{esc(T[key][idx])}"', ""]
        po = os.path.join(LANG_DIR, f"cripay-for-woocommerce-{locale}.po")
        with open(po, "w", encoding="utf-8") as f:
            f.write("\n".join(lines))
        subprocess.run(["msgfmt", "--check-format", "-o", po[:-3] + ".mo", po], check=True)
    if missing:
        sys.exit("No translation for: " + "; ".join(sorted(set(missing))))
    print(f"{len(LOCALES)} locales written to {LANG_DIR}")


if __name__ == "__main__":
    main()
