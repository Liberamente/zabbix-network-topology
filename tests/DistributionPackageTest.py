#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Synthetic tests for the coordinated distribution package."""

import importlib.util
import json
import os
import shutil
import tempfile
import unittest
import zipfile
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[1] / "tools" / "build-distribution.py"
SPEC = importlib.util.spec_from_file_location("nt_distribution", SCRIPT)
dist = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(dist)
COMMIT = "a" * 40
VERSION = "5.5.27"


class DistributionPackageTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.main = self.root / "main"
        self.source = self.root / "source"
        for rel in sorted(dist.MAIN_REQUIRED):
            path = self.main / rel
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text("synthetic runtime file", encoding="utf-8")
        self.write_manifest(self.main, dist.MAIN_ID, VERSION)
        for directory, module_id in dist.WIDGETS:
            root = self.source / directory
            for rel in sorted(dist.WIDGET_FILES):
                path = root / rel
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text("synthetic widget file", encoding="utf-8")
            self.write_manifest(root, module_id, "1.0.0", widget=True)

    @staticmethod
    def write_manifest(root, module_id, version, widget=False):
        data = {"id": module_id, "version": version}
        if widget:
            data["type"] = "widget"
        (root / "manifest.json").write_text(json.dumps(data), encoding="utf-8")

    def build(self, output=None, main=None, source=None):
        output = output or self.root / "output"
        dist.build_distribution(main or self.main, source or self.source,
                                output, COMMIT, VERSION)
        return output

    def test_contract(self):
        output = self.build()
        directory = output / "distribution"
        manifest = json.loads((directory / "DISTRIBUTION-MANIFEST.json").read_text())
        self.assertEqual(manifest["source_commit"], COMMIT)
        self.assertEqual(manifest["status"], "candidate-not-a-release")
        self.assertEqual(len(manifest["components"]), 6)
        for i, record in enumerate(manifest["components"]):
            package = directory / record["archive"]
            self.assertEqual(record["sha256"], dist.sha256(package))
            self.assertEqual(record["size_bytes"], package.stat().st_size)
            self.assertEqual(record["requires"], [] if i == 0 else [dist.MAIN_ID])
            with zipfile.ZipFile(package) as archive:
                self.assertIsNone(archive.testzip())
                self.assertTrue(all(name.startswith(record["id"] + "/")
                                    for name in archive.namelist()))
                self.assertIn(record["id"] + "/manifest.json", archive.namelist())
                self.assertTrue(all(info.date_time == dist.ZIP_TIME
                                    for info in archive.infolist()))
        classic = next(output.glob("*.zip"))
        self.assertEqual(classic.read_bytes(), (directory / "network_topology.zip").read_bytes())
        sums = (directory / "SHA256SUMS").read_text().splitlines()
        self.assertEqual(len(sums), 7)
        for line in sums:
            checksum, name = line.split("  ", 1)
            self.assertEqual(checksum, dist.sha256(directory / name))

    def test_reproducible_across_staging_metadata(self):
        first = self.build()
        main = self.root / "main-replay"
        source = self.root / "source-replay"
        shutil.copytree(self.main, main)
        shutil.copytree(self.source, source)
        for root in (main, source):
            for path in root.rglob("*"):
                os.utime(path, (1700000000, 1700000000))
                if path.is_file():
                    path.chmod(0o600)
        second = self.build(self.root / "replay", main, source)
        a = {path.relative_to(first): path.read_bytes()
             for path in first.rglob("*") if path.is_file()}
        b = {path.relative_to(second): path.read_bytes()
             for path in second.rglob("*") if path.is_file()}
        self.assertEqual(a, b)

    def test_unexpected_widget_file_rejected(self):
        (self.source / "widget" / "private.bak").write_text("synthetic")
        with self.assertRaisesRegex(ValueError, "Unexpected widget files"):
            self.build()

    def test_missing_widget_file_rejected(self):
        (self.source / "widget" / "Widget.php").unlink()
        with self.assertRaisesRegex(ValueError, "Unexpected widget files"):
            self.build()

    def test_wrong_widget_id_rejected(self):
        self.write_manifest(self.source / "widget", "wrong_id", "1.0.0", True)
        with self.assertRaisesRegex(ValueError, "Unexpected manifest ID"):
            self.build()

    def test_symlink_rejected(self):
        (self.source / "widget" / "unexpected-link").symlink_to(self.main)
        with self.assertRaisesRegex(ValueError, "Non-regular archive entry"):
            self.build()

    def test_main_version_mismatch_rejected(self):
        self.write_manifest(self.main, dist.MAIN_ID, "1.0.0")
        with self.assertRaisesRegex(ValueError, "Manifest version mismatch"):
            self.build()


if __name__ == "__main__":
    unittest.main()
