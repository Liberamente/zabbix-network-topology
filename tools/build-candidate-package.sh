#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail
version=$(node -p "require('./manifest.json').version")
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
commit=$(git rev-parse HEAD)
[[ "$commit" =~ ^[a-f0-9]{40}$ ]]
git diff --exit-code HEAD --
name="network-topology-liberamente-v$version-ci-$commit"
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
out=$(mktemp -d)
mkdir -p "$stage/source" "$stage/package/network_topology"
# Use the installer's exclusion policy, plus candidate-specific exclusions.
node -e 'const s=require("fs").readFileSync("deploy.sh","utf8"); for(const m of s.matchAll(/--exclude\s+\x27([^\x27]+)\x27/g)) console.log(m[1])' > "$stage/patterns"
mapfile -t patterns < "$stage/patterns"
((${#patterns[@]} >= 10))
args=()
for pattern in "${patterns[@]}"; do args+=(--exclude "$pattern"); done
# Only committed source, never arbitrary untracked local files.
git archive "$commit" | tar -xf - -C "$stage/source"
rsync -a --exclude='.env*' --exclude='BETA-RELEASE-CANDIDATE.md' "${args[@]}" "$stage/source/" "$stage/package/network_topology/"
printf 'CI build: %s\nSource commit: %s\nManifest version: %s\nStatus: NOT A RELEASE / DEPLOYMENT NOT ATTESTED\n' "$name" "$commit" "$version" > "$stage/package/network_topology/BETA-BUILD-INFO.txt"
for path in manifest.json Module.php assets/js/dist/nt-bundle.js assets/js/cytoscape.min.js assets/js/leaflet/leaflet.js; do
    test -s "$stage/package/network_topology/$path"
done
find "$stage/package" -type l -print > "$stage/symlinks"
test ! -s "$stage/symlinks" || { echo "Symlink in package" >&2; exit 1; }
(cd "$stage/package" && zip -qr "$out/$name.zip" network_topology)
unzip -t "$out/$name.zip" >/dev/null
unzip -Z1 "$out/$name.zip" > "$stage/entries"
if grep -Ei '(^|/)(\.git|\.github|node_modules|tests|tools|templates|screenshots|dashboards|widget|widget_health|widget_table|widget_kpi|widget_items)(/|$)|\.(map|bak|sh)$|/\.env|/\.gitlab-ci\.yml$|/nt_smtp_password$|/package(-lock)?\.json$' "$stage/entries"; then
    echo "Forbidden path inside webroot ZIP" >&2
    exit 1
fi
(cd "$out" && sha256sum "$name.zip" > "$name.zip.sha256" && sha256sum -c "$name.zip.sha256")
printf 'NT_ARTIFACT=%s\nNT_PACKAGE_DIR=%s\n' "$name" "$out" >> "${GITHUB_ENV:?GitHub Actions environment required}"
