#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Read-only validation of a coordinated Network Topology distribution."""

import argparse
import hashlib
import io
import json
import re
import stat
import sys
import zipfile
from pathlib import Path

MAIN = "network_topology"
IDS = (
    MAIN, MAIN + "_widget", MAIN + "_health_widget",
    MAIN + "_table_widget", MAIN + "_kpi_widget", MAIN + "_items_widget",
)
MAIN_REQUIRED = {
    "manifest.json", "Module.php", "assets/js/dist/nt-bundle.js",
    "assets/js/cytoscape.min.js", "assets/js/leaflet/leaflet.js",
    "BETA-BUILD-INFO.txt",
}
WIDGET_REQUIRED = {
    "manifest.json", "Widget.php", "actions/WidgetView.php",
    "assets/js/widget.class.js", "includes/WidgetForm.php", "views/widget.view.php",
}
MANIFEST = "DISTRIBUTION-MANIFEST.json"
SUMS = "SHA256SUMS"
MAX_ARCHIVE = 100 * 1024 * 1024
MAX_METADATA = 1024 * 1024
MAX_MEMBERS = 10000
HEX = re.compile(r"[a-f0-9]{64}")
COMMIT = re.compile(r"[a-f0-9]{40}")
VERSION = re.compile(r"[0-9]+\.[0-9]+\.[0-9]+")
FORBIDDEN = {
    ".git", ".github", "node_modules", "tests", "tools", "templates",
    "screenshots", "dashboards", "widget", "widget_health", "widget_table",
    "widget_kpi", "widget_items", ".gitlab-ci.yml", "nt_smtp_password",
    "package.json", "package-lock.json",
}


class ValidationError(ValueError):
    pass


def require(condition, message):
    if not condition:
        raise ValidationError(message)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def read_regular(path, limit):
    mode = path.lstat().st_mode
    require(stat.S_ISREG(mode), f"Not a regular file: {path.name}")
    require(path.stat().st_size <= limit, f"File too large: {path.name}")
    with path.open("rb") as stream:
        data = stream.read(limit + 1)
    require(len(data) <= limit, f"File too large: {path.name}")
    return data


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, f"Duplicate JSON key: {key}")
        result[key] = value
    return result


def decode_json(data):
    result = json.loads(data.decode("utf-8"), object_pairs_hook=unique_object)
    require(isinstance(result, dict), "Expected JSON object")
    return result


def safe_member(info, module_id):
    name = info.orig_filename
    require(name == info.filename, "Invalid ZIP filename")
    require("\\" not in name and not any(ord(c) < 32 or ord(c) == 127 for c in name),
            f"Unsafe ZIP path: {name!r}")
    parts = name.rstrip("/").split("/")
    require(parts[0] == module_id and all(p not in ("", ".", "..") for p in parts),
            f"Unsafe ZIP path: {name!r}")
    require(not any(":" in p for p in parts), f"Unsafe ZIP path: {name!r}")
    require(len(parts) > 1 or info.is_dir(), "Component root must be a directory")
    mode = info.external_attr >> 16
    expected = stat.S_IFDIR if info.is_dir() else stat.S_IFREG
    require(info.create_system == 3 and stat.S_IFMT(mode) == expected,
            f"Non-regular ZIP entry: {name!r}")
    require(not info.flag_bits & 1, "Encrypted ZIP entries are not supported")
    require(info.compress_type in (zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED),
            "Unsupported ZIP compression")
    if len(parts) > 1:
        lower = [p.lower() for p in parts[1:]]
        require(not any(p in FORBIDDEN or p.startswith(".env") or
                        p.endswith((".map", ".bak", ".sh")) for p in lower),
                f"Forbidden ZIP path: {name!r}")
    return "/".join(parts)


def inspect_archive(data, component, commit):
    module_id = component["id"]
    widget = module_id != MAIN
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        infos = archive.infolist()
        require(0 < len(infos) <= MAX_MEMBERS, "Invalid ZIP member count")
        require(sum(i.file_size for i in infos) <= MAX_ARCHIVE,
                "Uncompressed ZIP exceeds size limit")
        kinds = {}
        folded = set()
        files = {}
        for info in infos:
            name = safe_member(info, module_id)
            require(name.casefold() not in folded, f"Duplicate ZIP path: {name}")
            folded.add(name.casefold())
            kinds[name] = info.is_dir()
            if info.is_dir():
                require(info.file_size == 0, "Directory contains data")
            else:
                files[name[len(module_id) + 1:]] = info
        require(kinds.get(module_id) is True, "Missing component root directory")
        for name in kinds:
            if name != module_id:
                require(kinds.get(name.rsplit("/", 1)[0]) is True,
                        f"Missing or non-directory ZIP parent: {name}")
        required = WIDGET_REQUIRED if widget else MAIN_REQUIRED
        require(required <= files.keys(), f"Required files missing: {module_id}")
        if widget:
            require(set(files) == required, f"Unexpected widget files: {module_id}")
        require(all(files[p].file_size > 0 for p in required),
                f"Empty required file: {module_id}")
        require(files["manifest.json"].file_size <= MAX_METADATA, "Manifest too large")
        manifest = decode_json(archive.read(files["manifest.json"]))
        require(manifest.get("id") == module_id and
                manifest.get("version") == component["version"], "ZIP manifest mismatch")
        if widget:
            require(manifest.get("type") == "widget", "Invalid widget type")
        else:
            require(manifest.get("type") != "widget", "Invalid main module type")
            info = files["BETA-BUILD-INFO.txt"]
            require(info.file_size <= MAX_METADATA, "Build metadata too large")
            lines = archive.read(info).decode("utf-8").splitlines()
            require(f"Source commit: {commit}" in lines and
                    f"Manifest version: {component['version']}" in lines,
                    "Main build metadata mismatch")
        require(archive.testzip() is None, "ZIP CRC check failed")


def validate(directory, expected_commit, expected_manifest_sha=None):
    """Return metadata after complete validation; do not extract or write files."""
    require(isinstance(expected_commit, str) and COMMIT.fullmatch(expected_commit),
            "Expected commit must be a full lowercase Git SHA")
    require(directory.is_dir() and not directory.is_symlink(),
            "Invalid distribution directory")
    expected_names = {MANIFEST, SUMS} | {module_id + ".zip" for module_id in IDS}
    require({p.name for p in directory.iterdir()} == expected_names,
            "Unexpected or missing distribution entries")
    raw = read_regular(directory / MANIFEST, MAX_METADATA)
    if expected_manifest_sha is not None:
        require(HEX.fullmatch(expected_manifest_sha) and
                digest(raw) == expected_manifest_sha, "Pinned manifest digest mismatch")
    sums = {}
    for line in read_regular(directory / SUMS, MAX_METADATA).decode("ascii").splitlines():
        match = re.fullmatch(r"([a-f0-9]{64})  ([A-Za-z0-9_.-]+)", line)
        require(match is not None, "Invalid checksum line")
        checksum, name = match.groups()
        require(name not in sums, f"Duplicate checksum entry: {name}")
        sums[name] = checksum
    require(set(sums) == expected_names - {SUMS}, "Unexpected or missing checksum entries")
    require(sums[MANIFEST] == digest(raw), "Distribution manifest checksum mismatch")
    metadata = decode_json(raw)
    require(type(metadata.get("schema_version")) is int and
            metadata["schema_version"] == 1, "Unsupported distribution schema")
    require(metadata.get("source_commit") == expected_commit, "Source commit mismatch")
    require(metadata.get("status") == "candidate-not-a-release", "Unexpected package status")
    components = metadata.get("components")
    require(isinstance(components, list) and len(components) == len(IDS),
            "Incorrect component count")
    require(all(isinstance(c, dict) for c in components), "Invalid component record")
    require([c.get("id") for c in components] == list(IDS),
            "Unexpected component IDs or order")
    for component in components:
        module_id = component["id"]
        widget = module_id != MAIN
        archive_name = module_id + ".zip"
        version = component.get("version")
        require(isinstance(version, str) and VERSION.fullmatch(version), "Invalid component version")
        require(component.get("kind") == ("widget" if widget else "module") and
                component.get("install_dir") == module_id and
                component.get("archive") == archive_name and
                component.get("requires") == ([MAIN] if widget else []),
                f"Invalid component mapping: {module_id}")
        require(component.get("sha256") == sums[archive_name],
                f"Component checksum disagreement: {module_id}")
        data = read_regular(directory / archive_name, MAX_ARCHIVE)
        require(type(component.get("size_bytes")) is int and
                len(data) == component["size_bytes"] and digest(data) == sums[archive_name],
                f"Archive size or SHA256 mismatch: {module_id}")
        inspect_archive(data, component, expected_commit)
    return metadata


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--distribution", type=Path, required=True)
    parser.add_argument("--expected-commit", required=True)
    parser.add_argument("--expected-manifest-sha256")
    args = parser.parse_args()
    try:
        metadata = validate(args.distribution, args.expected_commit,
                            args.expected_manifest_sha256)
    except (ValueError, OSError, RuntimeError, zipfile.BadZipFile) as exc:
        print(f"DISTRIBUTION_VALIDATION=FAIL: {exc}", file=sys.stderr)
        return 1
    print(json.dumps(metadata, indent=2, sort_keys=True))
    print("DISTRIBUTION_VALIDATION=PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
