#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
import contextlib
import importlib.util
import io
import tempfile
import unittest
from pathlib import Path

from DistributionValidationTest import ValidationTest, COMMIT

spec = importlib.util.spec_from_file_location("cli", Path(__file__).resolve().parents[1] / "tools/nt-frontend-cli.py")
cli = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cli)


class FrontendCLITest(unittest.TestCase):
    def setUp(self):
        fixture = ValidationTest()
        fixture.setUp()
        self.addCleanup(fixture.doCleanups)
        self.dist = fixture.directory
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name).resolve()
        (self.root / ".nt-synthetic-lab").write_text("NT SYNTHETIC LAB ONLY\n")
        self.modules = self.root / "webroot" / "modules"
        self.modules.mkdir(parents=True)
        self.state = self.root / "state"
        self.state.mkdir(mode=0o700)

    def invoke(self, command, *args):
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            return cli.main([command, "--lab-root", str(self.root), *args])

    def dist_args(self):
        return ["--distribution", str(self.dist), "--expected-commit", COMMIT]

    def test_check_status_no_writes(self):
        self.assertEqual(self.invoke("check"), 0)
        self.assertEqual(self.invoke("status"), 0)
        self.assertEqual(list(self.state.iterdir()), [])

    def test_plan_no_writes(self):
        self.assertEqual(self.invoke("plan", *self.dist_args()), 0)
        self.assertEqual(list(self.state.iterdir()), [])
        self.assertEqual(list(self.modules.iterdir()), [])

    def test_install_requires_confirmation(self):
        self.assertEqual(self.invoke("install", *self.dist_args()), 1)
        self.assertEqual(list(self.modules.iterdir()), [])

    def test_install_update_verify(self):
        args = [*self.dist_args(), "--synthetic-confirmed"]
        self.assertEqual(self.invoke("install", *args), 0)
        self.assertEqual(self.invoke("verify"), 0)
        self.assertEqual(self.invoke("update", *args), 0)
        self.assertEqual(self.invoke("verify"), 0)

    def test_no_pending_recovery(self):
        self.assertEqual(self.invoke("recover", "--synthetic-confirmed"), 1)

    def test_missing_marker(self):
        (self.root / ".nt-synthetic-lab").unlink()
        self.assertEqual(self.invoke("check"), 1)

    def test_symlink_modules(self):
        self.modules.rmdir()
        self.modules.symlink_to(self.state, target_is_directory=True)
        self.assertEqual(self.invoke("check"), 1)


if __name__ == "__main__":
    unittest.main()
