#!/bin/sh
# Checks the package as Composer users get it: GitHub's archive of the release commit (git archive, honouring
# .gitattributes export-ignore). Only composer.json, README.md, CHANGELOG.md, LICENSE and src/ may ship, all of
# them must, and the package installs into an empty project (no dev packages) where a client can be made.
# Usage: sh tools/package-check.sh [tree-ish, default HEAD]
set -eu
ref="${1:-HEAD}"
root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

mkdir "$work/pkg" "$work/app"
git -C "$root" archive --format=tar "$ref" | tar -x -C "$work/pkg"

status=0
unexpected="$(cd "$work/pkg" && find . -type f | sed 's|^\./||' | grep -Ev '^(composer\.json|README\.md|CHANGELOG\.md|LICENSE|src/.+)$' || true)"
if [ -n "$unexpected" ]; then
  echo "::error::files that shouldn't ship (add them to .gitattributes export-ignore):"
  echo "$unexpected"
  status=1
fi
for f in composer.json README.md CHANGELOG.md LICENSE src/RoutableClient.php; do
  [ -f "$work/pkg/$f" ] || { echo "::error::$f is missing from the package"; status=1; }
done
[ "$status" = 0 ] || exit 1

cat > "$work/app/composer.json" <<JSON
{
    "repositories": [{ "type": "path", "url": "$work/pkg", "options": { "symlink": false } }],
    "require": { "routable/routable-php": "*@dev" },
    "minimum-stability": "dev",
    "prefer-stable": true
}
JSON
COMPOSER_ROOT_VERSION= composer install --working-dir="$work/app" --no-dev --no-interaction --no-progress --quiet

files="$(cd "$work/pkg" && find . -type f | wc -l | tr -d ' ')"
php -d error_reporting=-1 -d display_errors=1 -r '
require $argv[1] . "/vendor/autoload.php";
$client = new Routable\RoutableClient("sk_test_package_check", ["base_url" => "https://api.example.com/v1"]);
if (!$client instanceof Routable\RoutableClient || Routable\RoutableClient::VERSION === "") {
    fwrite(STDERR, "::error::the installed package made no client\n");
    exit(1);
}
echo "package ok: routable/routable-php ", Routable\RoutableClient::VERSION, ", ", $argv[2], " files\n";
' "$work/app" "$files"
