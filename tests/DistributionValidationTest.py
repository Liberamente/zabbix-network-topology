#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic distribution validation, including deliberately re-signed bad ZIPs."""

import hashlib
import importlib.util
import json
import stat
import tempfile
import unittest
import zipfile
from pathlib import Path


def load(name, filename):
    spec = importlib.util.spec_from_file_location(
        name, Path(__file__).resolve().parents[1] / "tools" / filename)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


builder = load("builder", "build-distribution.py")
validator = load("validator", "nt-distribution-validate.py")
COMMIT = "a" * 40


class ValidationTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        root = Path(temp.name)
        main = root / "main"
        source = root / "source"
        for rel in validator.MAIN_REQUIRED:
            path = main / rel
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text("synthetic runtime file")
        (main / "manifest.json").write_text(json.dumps({
            "id": validator.MAIN, "version": "5.5.27"}))
        (main / "BETA-BUILD-INFO.txt").write_text(
            f"Source commit: {COMMIT}\nManifest version: 5.5.27\n")
        for directory, module_id in builder.WIDGETS:
            widget = source / directory
            for rel in builder.WIDGET_FILES:
                path = widget / rel
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text("synthetic widget file")
            (widget / "manifest.json").write_text(json.dumps({
                "id": module_id, "version": "1.0.0", "type": "widget"}))
        builder.build_distribution(main, source, root / "output", COMMIT, "5.5.27")
        self.directory = root / "output" / "distribution"

    def validate(self, commit=COMMIT, pin=None):
        return validator.validate(self.directory, commit, pin)

    def metadata(self):
        return json.loads((self.directory / validator.MANIFEST).read_text())

    def reseal(self, metadata):
        for component in metadata["components"]:
            path = self.directory / component["archive"]
            component["sha256"] = hashlib.sha256(path.read_bytes()).hexdigest()
            component["size_bytes"] = path.stat().st_size
        (self.directory / validator.MANIFEST).write_text(json.dumps(metadata))
        (self.directory / validator.SUMS).write_text("".join(
            f"{hashlib.sha256(p.read_bytes()).hexdigest()}  {p.name}\n"
            for p in sorted(self.directory.iterdir()) if p.name != validator.SUMS))

    def inject_member(self, name, mode=stat.S_IFREG | 0o644):
        with zipfile.ZipFile(self.directory / "network_topology.zip", "a") as archive:
            info = zipfile.ZipInfo(name)
            info.create_system = 3
            info.external_attr = mode << 16
            archive.writestr(info, b"synthetic invalid entry")
        self.reseal(self.metadata())

    def test_valid(self):
        pin = validator.digest((self.directory / validator.MANIFEST).read_bytes())
        self.assertEqual(self.validate(pin=pin)["source_commit"], COMMIT)

    def test_wrong_commit(self):
        with self.assertRaisesRegex(validator.ValidationError, "Source commit mismatch"):
            self.validate("b" * 40)

    def test_wrong_pin(self):
        with self.assertRaisesRegex(validator.ValidationError, "Pinned manifest"):
            self.validate(pin="b" * 64)

    def test_changed_zip(self):
        with (self.directory / "network_topology.zip").open("ab") as stream:
            stream.write(b"changed")
        with self.assertRaisesRegex(validator.ValidationError, "SHA256 mismatch"):
            self.validate()

    def test_missing_component(self):
        (self.directory / "network_topology_widget.zip").unlink()
        with self.assertRaisesRegex(validator.ValidationError, "missing distribution"):
            self.validate()

    def test_extra_file(self):
        (self.directory / "extra.zip").write_bytes(b"synthetic")
        with self.assertRaisesRegex(validator.ValidationError, "Unexpected or missing"):
            self.validate()

    def test_wrong_dependency(self):
        data = self.metadata()
        data["components"][1]["requires"] = []
        self.reseal(data)
        with self.assertRaisesRegex(validator.ValidationError, "Invalid component mapping"):
            self.validate()

    def test_traversal(self):
        self.inject_member("network_topology/../escape.php")
        with self.assertRaisesRegex(validator.ValidationError, "Unsafe ZIP path"):
            self.validate()

    def test_absolute(self):
        self.inject_member("/network_topology/escape.php")
        with self.assertRaisesRegex(validator.ValidationError, "Unsafe ZIP path"):
            self.validate()

    def test_symlink(self):
        self.inject_member("network_topology/link", stat.S_IFLNK | 0o777)
        with self.assertRaisesRegex(validator.ValidationError, "Non-regular ZIP"):
            self.validate()

    def test_forbidden_file(self):
        self.inject_member("network_topology/private.bak")
        with self.assertRaisesRegex(validator.ValidationError, "Forbidden ZIP path"):
            self.validate()

    def test_duplicate_path(self):
        self.inject_member("network_topology/MANIFEST.JSON")
        with self.assertRaisesRegex(validator.ValidationError, "Duplicate ZIP path"):
            self.validate()

    def test_duplicate_checksum(self):
        path = self.directory / validator.SUMS
        path.write_text(path.read_text() + path.read_text().splitlines()[0] + "\n")
        with self.assertRaisesRegex(validator.ValidationError, "Duplicate checksum"):
            self.validate()


if __name__ == "__main__":
    unittest.main()
