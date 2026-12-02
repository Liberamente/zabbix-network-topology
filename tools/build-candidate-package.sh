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

# Use the installer's exclusion policy, plus candidate-specific exclusions.
node -e 'const s=require("fs").readFileSync("deploy.sh","utf8"); for(const m of s.matchAll(/--exclude\s+\x27([^\x27]+)\x27/g)) console.log(m[1])' > "$stage/patterns"
mapfile -t patterns < "$stage/patterns"
((${#patterns[@]} >= 10))
args=()
for pattern in "${patterns[@]}"; do args+=(--exclude "$pattern"); done

build_one() {
    local root="$1" output="$2"
    mkdir -p "$root/source" "$root/package/network_topology" "$output"
    # Only committed source, never arbitrary untracked local files.
    git archive "$commit" | tar -xf - -C "$root/source"
    rsync -a --exclude='.env*' --exclude='BETA-RELEASE-CANDIDATE.md' "${args[@]}" "$root/source/" "$root/package/network_topology/"
    printf 'CI build: %s\nSource commit: %s\nManifest version: %s\nStatus: NOT A RELEASE / DEPLOYMENT NOT ATTESTED\n' "$name" "$commit" "$version" > "$root/package/network_topology/BETA-BUILD-INFO.txt"
    local path
    for path in manifest.json Module.php assets/js/dist/nt-bundle.js assets/js/cytoscape.min.js assets/js/leaflet/leaflet.js; do
        test -s "$root/package/network_topology/$path"
    done
    python3 tools/build-distribution.py \
        --main "$root/package/network_topology" --source "$root/source" \
        --output "$output" --commit "$commit" --version "$version"

    unzip -t "$output/$name.zip" >/dev/null
    unzip -Z1 "$output/$name.zip" > "$root/entries"
    if grep -Ei '(^|/)(\.git|\.github|node_modules|tests|tools|templates|screenshots|dashboards|widget|widget_health|widget_table|widget_kpi|widget_items)(/|$)|\.(map|bak|sh)$|/\.env|/\.gitlab-ci\.yml$|/nt_smtp_password$|/package(-lock)?\.json$' "$root/entries"; then
        echo "Forbidden path inside webroot ZIP" >&2
        exit 1
    fi
    (cd "$output" && sha256sum -c "$name.zip.sha256")
    (cd "$output/distribution" && sha256sum -c SHA256SUMS)
    cmp "$output/$name.zip" "$output/distribution/network_topology.zip"
}

# Independent extraction and staging; compare every output byte, not just
# archive contents. ZIPs, distribution manifest and checksums must all match.
build_one "$stage/first" "$out"
build_one "$stage/second" "$stage/replay"
diff -r "$out" "$stage/replay"
echo "REPRODUCIBLE_DISTRIBUTION=PASS"
printf 'NT_ARTIFACT=%s\nNT_PACKAGE_DIR=%s\n' "$name" "$out" >> "${GITHUB_ENV:?GitHub Actions environment required}"
