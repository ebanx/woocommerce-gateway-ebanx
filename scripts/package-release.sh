#!/usr/bin/env bash
set -euo pipefail

# Build from committed files, not a developer's checkout or its vendor directory.
cd "$(git rev-parse --show-toplevel)"
if [[ $# != 2 ]]; then
  echo 'Usage: package-release.sh <version-tag|--current> <output-directory>' >&2
  exit 1
fi

version=$(git show HEAD:woocommerce-gateway-ebanx.php | sed -n 's/^ \* Version: \(.*\)$/\1/p')
stable_tag=$(git show HEAD:readme.txt | sed -n 's/^Stable tag: \(.*\)$/\1/p')
if [[ ! "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ || "$version" != "$stable_tag" ]]; then
  echo "Invalid or mismatched plugin version ($version) and stable tag ($stable_tag)." >&2
  exit 1
fi
if [[ "$1" != '--current' && "$1" != "$version" ]]; then
  echo "Release tag '$1' must match the plugin version '$version'." >&2
  exit 1
fi

mkdir -p "$2"
output=$(cd "$2" && pwd)
slug=ebanx-payment-gateway-for-woocommerce
staging=$(mktemp -d)
trap 'rm -rf "$staging"' EXIT
plugin="$staging/$slug"
mkdir "$plugin"

# Explicitly allow only runtime sources and distribution documentation.
# New build/test/tooling files at the repository root are excluded by default.
git archive HEAD -- assets controllers database exceptions gateways languages lib services templates \
  composer.json composer.lock index.php woocommerce-gateway-ebanx.php readme.txt \
  README.md CHANGELOG.md LICENSE | tar -x -C "$plugin"

composer install --working-dir="$plugin" --no-dev --prefer-dist --no-interaction \
  --no-progress --no-scripts --no-plugins --optimize-autoloader

# Benjamin's distribution includes its own development fixtures; they are not needed at runtime.
rm -rf "$plugin/vendor/ebanx/benjamin/tests" "$plugin/vendor/ebanx/benjamin/.github"
rm -f "$plugin/vendor/ebanx/benjamin/.env.example" "$plugin/vendor/ebanx/benjamin/.gitignore" \
  "$plugin/vendor/ebanx/benjamin/.editorconfig" "$plugin/vendor/ebanx/benjamin/.styleci.yml" \
  "$plugin/vendor/ebanx/benjamin/phpunit.xml"

# Verify actual Composer autoloading, not merely the presence of a vendor directory.
php -r 'require $argv[1]; if (!function_exists("EBANX") || !class_exists("EBANX\\Plugin\\Services\\WC_EBANX_Constants")) { exit(1); }' "$plugin/vendor/autoload.php"

archive="$slug-$version.zip"
(cd "$staging" && zip -q -r "$archive" "$slug")
unzip -tq "$staging/$archive"
python3 - "$staging/$archive" "$slug" <<'PYTHON'
import json
import sys
import zipfile

archive, slug = sys.argv[1:]
with zipfile.ZipFile(archive) as package:
    paths = package.namelist()
    assert all(path.startswith(slug + '/') for path in paths), 'Unexpected package root'
    for path in ('woocommerce-gateway-ebanx.php', 'vendor/autoload.php', 'composer.lock'):
        assert slug + '/' + path in paths, f'Missing runtime file: {path}'
    lock = json.loads(package.read(slug + '/composer.lock'))
    installed = json.loads(package.read(slug + '/vendor/composer/installed.json'))
    expected = {(p['name'], p['version']) for p in lock['packages']}
    actual = {(p['name'], p['version']) for p in installed['packages']}
    assert actual == expected, f'Installed packages differ from locked runtime packages: {actual ^ expected}'
    forbidden = ('tests/', '.github/', 'vendor/ebanx/benjamin/tests/', 'vendor/ebanx/benjamin/.github/')
    assert not any(path[len(slug)+1:].startswith(forbidden) for path in paths), 'Development files packaged'
    print(f'Validated {len(paths)} ZIP entries and {len(actual)} runtime dependency/dependencies.')
PYTHON
mv "$staging/$archive" "$output/$archive"
echo "Installable plugin: $output/$archive"
