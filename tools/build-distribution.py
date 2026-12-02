#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Build a deterministic candidate distribution from committed, staged files."""

import argparse
import hashlib
import json
import platform
import re
import shutil
import stat
import zipfile
import zlib
from pathlib import Path

MAIN_ID = "network_topology"
MAIN_REQUIRED = (
    "manifest.json", "Module.php", "assets/js/dist/nt-bundle.js",
    "assets/js/cytoscape.min.js", "assets/js/leaflet/leaflet.js",
)
WIDGETS = (
    ("widget", "network_topology_widget"),
    ("widget_health", "network_topology_health_widget"),
    ("widget_table", "network_topology_table_widget"),
    ("widget_kpi", "network_topology_kpi_widget"),
    ("widget_items", "network_topology_items_widget"),
)
# Explicit runtime allowlist for the existing five widgets. Extend deliberately
# when a widget gains new runtime files; do not silently ship unknown files.
WIDGET_FILES = frozenset((
    "manifest.json", "Widget.php", "actions/WidgetView.php",
    "assets/js/widget.class.js", "includes/WidgetForm.php",
    "views/widget.view.php",
))
ZIP_TIME = (1980, 1, 1, 0, 0, 0)


def sha256(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def entries(root):
    if root.is_symlink() or not root.is_dir():
        raise ValueError(f"Invalid component directory: {root}")
    result = []
    for path in root.rglob("*"):
        rel = path.relative_to(root).as_posix()
        if "\\" in rel or any(ord(char) < 32 or ord(char) == 127 for char in rel):
            raise ValueError(f"Unsafe archive path: {rel!r}")
        mode = path.lstat().st_mode
        if not (stat.S_ISDIR(mode) or stat.S_ISREG(mode)):
            raise ValueError(f"Non-regular archive entry: {rel}")
        result.append((rel, path, stat.S_ISDIR(mode)))
    return sorted(result, key=lambda entry: entry[0])


def manifest(root, module_id, widget=False, expected_version=None):
    data = json.loads((root / "manifest.json").read_text(encoding="utf-8"))
    version = data.get("version")
    if data.get("id") != module_id:
        raise ValueError(f"Unexpected manifest ID for {module_id}")
    if widget and data.get("type") != "widget":
        raise ValueError(f"Unexpected manifest type for {module_id}")
    if not isinstance(version, str) or not re.fullmatch(r"[0-9]+\.[0-9]+\.[0-9]+", version):
        raise ValueError(f"Invalid manifest version for {module_id}")
    if expected_version is not None and version != expected_version:
        raise ValueError(f"Manifest version mismatch for {module_id}")
    return version


def zip_component(target, module_id, component_entries):
    def info(name, directory):
        item = zipfile.ZipInfo(name, ZIP_TIME)
        item.create_system = 3
        mode = (stat.S_IFDIR | 0o755) if directory else (stat.S_IFREG | 0o644)
        item.external_attr = (mode << 16) | (0x10 if directory else 0)
        return item

    with zipfile.ZipFile(target, "w", allowZip64=False) as archive:
        archive.writestr(info(module_id + "/", True), b"")
        for rel, path, directory in component_entries:
            name = module_id + "/" + rel + ("/" if directory else "")
            if directory:
                archive.writestr(info(name, True), b"")
            else:
                archive.writestr(
                    info(name, False), path.read_bytes(),
                    compress_type=zipfile.ZIP_DEFLATED, compresslevel=9,
                )
    with zipfile.ZipFile(target, "r") as archive:
        expected = [module_id + "/"] + [
            module_id + "/" + rel + ("/" if directory else "")
            for rel, _, directory in component_entries
        ]
        if archive.namelist() != expected or archive.testzip() is not None:
            raise ValueError(f"Invalid archive: {target.name}")


def build_distribution(main, source, output, commit, version):
    if not re.fullmatch(r"[0-9a-f]{40}", commit):
        raise ValueError("Invalid source commit")
    main_entries = entries(main)
    main_files = {rel for rel, _, directory in main_entries if not directory}
    if not set(MAIN_REQUIRED).issubset(main_files):
        raise ValueError("Missing required main-module file")
    main_version = manifest(main, MAIN_ID, expected_version=version)
    components = [(MAIN_ID, "module", main_version, main_entries)]
    for directory, module_id in WIDGETS:
        root = source / directory
        widget_entries = entries(root)
        widget_files = {rel for rel, _, is_dir in widget_entries if not is_dir}
        if widget_files != WIDGET_FILES:
            raise ValueError(
                f"Unexpected widget files for {module_id}: "
                f"missing={sorted(WIDGET_FILES - widget_files)}, "
                f"extra={sorted(widget_files - WIDGET_FILES)}"
            )
        widget_version = manifest(root, module_id, widget=True)
        components.append((module_id, "widget", widget_version, widget_entries))

    output.mkdir(parents=True, exist_ok=True)
    dist = output / "distribution"
    dist.mkdir()
    name = f"network-topology-liberamente-v{version}-ci-{commit}"
    classic = output / (name + ".zip")
    records = []
    for module_id, kind, component_version, component_entries in components:
        package = dist / (module_id + ".zip")
        zip_component(package, module_id, component_entries)
        if kind == "module":
            # Keep the existing single-module artifact contract. Both copies
            # must be the same bytes, not independent variants.
            shutil.copyfile(package, classic)
        records.append({
            "id": module_id,
            "kind": kind,
            "version": component_version,
            "install_dir": module_id,
            "archive": package.name,
            "requires": [] if kind == "module" else [MAIN_ID],
            "size_bytes": package.stat().st_size,
            "sha256": sha256(package),
        })

    metadata = {
        "schema_version": 1,
        "source_commit": commit,
        "status": "candidate-not-a-release",
        "toolchain": {
            "python": platform.python_version(),
            "zlib": zlib.ZLIB_RUNTIME_VERSION,
        },
        "components": records,
    }
    manifest_path = dist / "DISTRIBUTION-MANIFEST.json"
    manifest_path.write_bytes(
        (json.dumps(metadata, indent=2, sort_keys=True) + "\n").encode("utf-8")
    )
    checksum_paths = sorted(dist.iterdir(), key=lambda path: path.name)
    (dist / "SHA256SUMS").write_bytes(
        "".join(f"{sha256(path)}  {path.name}\n" for path in checksum_paths).encode("ascii")
    )
    (output / (name + ".zip.sha256")).write_bytes(
        f"{sha256(classic)}  {classic.name}\n".encode("ascii")
    )


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--main", type=Path, required=True)
    parser.add_argument("--source", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--version", required=True)
    args = parser.parse_args()
    build_distribution(args.main, args.source, args.output, args.commit, args.version)


if __name__ == "__main__":
    main()
