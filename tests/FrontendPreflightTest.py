#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
import importlib.util
import tempfile
import unittest
from pathlib import Path

spec = importlib.util.spec_from_file_location("preflight", Path(__file__).resolve().parents[1] / "tools/nt-frontend-preflight.py")
p = importlib.util.module_from_spec(spec)
spec.loader.exec_module(p)


class PreflightTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        root = Path(temp.name)
        self.web = root / "web"
        self.modules = self.web / "modules"
        self.modules.mkdir(parents=True)
        self.state = root / "state"
        self.state.mkdir(mode=0o700)
        self.dest = "/usr/share/zabbix/modules"
        self.mount = {"Type": "bind", "Source": str(self.modules), "Destination": self.dest, "RW": True}

    def test_native(self):
        self.assertEqual(p.check(self.modules, self.web, self.state, "7.0.32", 0)["scope"], "filesystem-preflight-only")

    def test_version(self):
        with self.assertRaisesRegex(ValueError, "Supported test baseline"):
            p.check(self.modules, self.web, self.state, "6.0.1", 0)

    def test_space(self):
        with self.assertRaisesRegex(ValueError, "Insufficient"):
            p.check(self.modules, self.web, self.state, "7.0.32", 10**30)

    def test_docker_bind(self):
        self.assertEqual(p.docker_mount([{"Mounts": [self.mount]}], self.dest)[0], self.modules)

    def test_readonly_bind(self):
        self.mount["RW"] = False
        with self.assertRaisesRegex(ValueError, "Writable bind"):
            p.docker_mount([{"Mounts": [self.mount]}], self.dest)

    def test_named_volume(self):
        self.mount["Type"] = "volume"
        with self.assertRaisesRegex(ValueError, "Writable bind"):
            p.docker_mount([{"Mounts": [self.mount]}], self.dest)

    def test_nested_mount(self):
        nested = {**self.mount, "Destination": self.dest + "/nested"}
        with self.assertRaisesRegex(ValueError, "Nested mount"):
            p.docker_mount([{"Mounts": [self.mount, nested]}], self.dest)


if __name__ == "__main__":
    unittest.main()
