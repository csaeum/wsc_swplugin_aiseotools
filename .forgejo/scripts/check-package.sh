#!/usr/bin/env bash
# Checks a built plugin ZIP against the Shopware Store packaging rules.
#   check-package.sh <zip> <root-dir> <expected-version>
# <root-dir> is the folder inside the ZIP: the repository name (e.g. wsc_swplugin_example),
# because existing installations use that folder.
# The checks use here-strings instead of "printf | grep -q": grep -q exits at the first match,
# printf then gets SIGPIPE and pipefail reports a false failure.
# Fails when the ZIP contains anything outside the allow-list, a development file from the
# Shopware list of unauthorized files, or when composer.json does not match the release tag.
set -euo pipefail

ZIP="${1:?zip}"
ROOT="${2:?root dir}"
EXPECTED_VERSION="${3:?expected version}"

ENTRIES="$(unzip -Z1 "${ZIP}")"

# 1. Everything must live in the one root folder
OUTSIDE="$(printf '%s\n' "${ENTRIES}" | grep -v "^${ROOT}/" || true)"
if [ -n "${OUTSIDE}" ]; then
  echo "Entries outside of ${ROOT}/:"; printf '%s\n' "${OUTSIDE}"; exit 1
fi
REL="$(printf '%s\n' "${ENTRIES}" | sed "s#^${ROOT}/##" | grep -v '^$')"

# 2. Allow-list: only what a plugin needs at runtime
UNEXPECTED="$(printf '%s\n' "${REL}" | grep -vE '^(composer\.json|LICENSE(\.md|\.txt)?|README\.md|CHANGELOG(_[a-z]{2}-[A-Z]{2})?\.md|src/.*)$' || true)"
if [ -n "${UNEXPECTED}" ]; then
  echo "Files outside of the allow-list (composer.json, LICENSE, README.md, CHANGELOG*.md, src/):"
  printf '%s\n' "${UNEXPECTED}"; exit 1
fi

# 3. Shopware list of unauthorized files and folders (store-review-errors, packaging errors)
FORBIDDEN='^(.*/)?(tests|\.git|\.github|__MACOSX)(/.*)?$|(^|/)(\.DS_Store|\.editorconfig|\.eslintrc\.js|\.gitignore|\.gitkeep|\.gitlab-ci\.yml|\.gitpod\.Dockerfile|\.gitpod\.yml|\.php-cs-fixer\.cache|\.php-cs-fixer\.dist\.php|\.php_cs\.cache|\.php_cs\.dist|\.prettierrc|\.stylelintrc|\.stylelintrc\.js|\.sw-zip-blacklist|\.zipignore|ISSUE_TEMPLATE\.md|Makefile|Thumbs\.db|auth\.json|bitbucket-pipelines\.yml|build\.sh|composer\.lock|eslint\.config\.js|grumphp\.yml|package-lock\.json|phpdoc\.dist\.xml|phpstan-baseline\.neon|phpstan\.neon|phpstan\.neon\.dist|phpunit\.sh|phpunit\.xml|phpunit\.xml\.dist|phpunitx\.xml|psalm\.xml|rector\.php|shell\.nix|stylelint\.config\.js|\.travis\.yml)$|\.(phar|tar|tar\.gz|zip)$'
BAD="$(printf '%s\n' "${REL}" | grep -E "${FORBIDDEN}" || true)"
if [ -n "${BAD}" ]; then
  echo "Unauthorized development files in the package:"; printf '%s\n' "${BAD}"; exit 1
fi

# 4. Required files
for REQUIRED in composer.json LICENSE README.md; do
  grep -qE "^${REQUIRED}(\.md|\.txt)?$" <<< "${REL}" || { echo "Missing in package: ${REQUIRED}"; exit 1; }
done

# 5. composer.json: version = release tag, plugin class resolves to a file in the package
TMP="$(mktemp -d)"
unzip -q "${ZIP}" "${ROOT}/composer.json" -d "${TMP}"
php -r '
$c = json_decode(file_get_contents($argv[1] . "/" . $argv[2] . "/composer.json"), true, 512, JSON_THROW_ON_ERROR);
$fail = static function (string $m): never { fwrite(STDERR, $m . "\n"); exit(1); };
if (($c["type"] ?? "") !== "shopware-platform-plugin") { $fail("composer.json: type must be shopware-platform-plugin"); }
if (($c["version"] ?? "") !== $argv[3]) { $fail("composer.json version " . ($c["version"] ?? "(none)") . " does not match the release " . $argv[3]); }
$class = $c["extra"]["shopware-plugin-class"] ?? "";
if ($class === "") { $fail("composer.json: extra.shopware-plugin-class missing"); }
if (preg_match("/^wsc_sw(plugin|theme)_[a-z0-9]+$/", $argv[2]) !== 1) { $fail("ZIP root folder " . $argv[2] . " is not a repository name like wsc_swplugin_example"); }
$ns = array_key_first($c["autoload"]["psr-4"] ?? []);
$dir = $c["autoload"]["psr-4"][$ns] ?? "";
$rel = rtrim($dir, "/") . "/" . str_replace("\\", "/", substr($class, strlen((string) $ns))) . ".php";
echo $rel . "\n";
' "${TMP}" "${ROOT}" "${EXPECTED_VERSION}" > "${TMP}/class-file"
CLASS_FILE="$(cat "${TMP}/class-file")"
grep -qx "${CLASS_FILE}" <<< "${REL}" || { echo "Plugin class file ${CLASS_FILE} is missing in the package"; exit 1; }
rm -rf "${TMP}"

# 6. Compiled JavaScript needs readable sources next to it. Only the Shopware build output counts
# as compiled (administration bundle, storefront dist). Hand-written scripts directly in
# src/Resources/public/ are their own source.
if grep -qE '^src/Resources/(public/administration/|app/storefront/dist/).*\.js$' <<< "${REL}" \
  && ! grep -qE '^src/Resources/app/(administration|storefront)/src/.*\.(js|ts)$' <<< "${REL}"; then
  echo "Compiled JavaScript without readable sources (src/Resources/app/administration/src or app/storefront/src)"; exit 1
fi

echo "Package OK: $(printf '%s\n' "${REL}" | wc -l) entries, version ${EXPECTED_VERSION}."
