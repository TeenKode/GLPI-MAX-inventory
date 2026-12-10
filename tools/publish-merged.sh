#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
archive=${1:?Usage: bash publish-merged.sh SOURCE_ARCHIVE [GLPI_ROOT]}
glpi=${2:-/opt/glpi}
gh auth status --hostname github.com
gh auth setup-git --hostname github.com
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
mkdir "$tmp/source"
tar -xzf "$archive" -C "$tmp/source"
src="$tmp/source"
test -f "$src/mobilescan/SHA256SUMS"
if [[ ! -d "$src/mobilescan/public/vendor" ]]; then
  cp -a "$glpi/plugins/mobilescan/public/vendor" "$src/mobilescan/public/vendor"
fi
(cd "$src/mobilescan" && sha256sum -c SHA256SUMS)
version=$(php -r 'require $argv[1]; echo plugin_version_mobilescan()["version"];' "$src/mobilescan/setup.php")
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
find "$src/mobilescan" -name '*.php' -print0 | xargs -0 -n1 php -l
bash -n "$src/install.sh"
gh repo clone TeenKode/GLPI-MAX-inventory "$tmp/repo" -- --branch main
cd "$tmp/repo"
test -f .github/workflows/release.yml
if git ls-remote --exit-code origin "refs/tags/v$version" >/dev/null; then
  echo "Tag v$version already exists; refusing to overwrite it." >&2
  exit 1
fi
git rm -r --ignore-unmatch -- bin deploy src setup.php hook.php
test ! -e mobilescan
cp -a "$src/mobilescan" "$src/install.sh" "$src/README.md" .
git add -- mobilescan install.sh README.md
login=$(gh api user --jq .login)
uid=$(gh api user --jq .id)
git -c user.name="$login" -c user.email="$uid+$login@users.noreply.github.com" commit -m "Release GLPI Inventory $version: merge Mobile Scan and MAX"
git tag "v$version"
git push --atomic origin HEAD:main "refs/tags/v$version"
echo "Source and tag published. Review the release workflow:"
echo "https://github.com/TeenKode/GLPI-MAX-inventory/actions"
