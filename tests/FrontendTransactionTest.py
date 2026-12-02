#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
import importlib.util
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from DistributionValidationTest import ValidationTest, COMMIT

spec = importlib.util.spec_from_file_location("engine", Path(__file__).resolve().parents[1] / "tools/nt-frontend-transaction.py")
engine = importlib.util.module_from_spec(spec)
spec.loader.exec_module(engine)


class TransactionTest(unittest.TestCase):
    def setUp(self):
        fixture = ValidationTest()
        fixture.setUp()
        self.addCleanup(fixture.doCleanups)
        self.dist = fixture.directory
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        root = Path(temp.name)
        self.webroot = root / "webroot"
        self.webroot.mkdir()
        self.modules = self.webroot / "modules"
        self.modules.mkdir()
        self.state = root / "state"
        self.state.mkdir(mode=0o700)
        self.e = engine.Engine(self.modules, self.state, self.webroot)

    def install(self):
        return self.e.apply(self.dist, COMMIT, engine.v.IDS)

    def test_plan_no_writes(self):
        self.e.plan(self.dist, COMMIT, engine.v.IDS, False)
        self.assertEqual(list(self.modules.iterdir()), [])
        self.assertEqual(list(self.state.iterdir()), [])

    def test_install_verify_rollback(self):
        self.install()
        self.assertEqual(self.e.verify(), "committed")
        self.e.rollback()
        self.assertEqual(self.e.verify(), "rolled_back")
        self.assertEqual(list(self.modules.iterdir()), [])

    def test_update_restore(self):
        self.install()
        old = self.modules / engine.v.MAIN / "local-note.txt"
        old.write_text("synthetic previous content")
        self.e.apply(self.dist, COMMIT, engine.v.IDS, True)
        self.assertFalse(old.exists())
        self.e.rollback()
        self.assertEqual(old.read_text(), "synthetic previous content")
        self.assertEqual(self.e.verify(), "rolled_back")

    def test_partial_update_failure(self):
        self.install()
        before = {i: self.e.current(i) for i in engine.v.IDS}
        rename = engine.os.rename
        def fail_once(src, dst):
            if src.parent.name == "stage" and src.name == engine.v.IDS[1]:
                raise OSError("synthetic copy failure")
            return rename(src, dst)
        with patch.object(engine.os, "rename", side_effect=fail_once):
            with self.assertRaisesRegex(OSError, "synthetic"):
                self.e.apply(self.dist, COMMIT, engine.v.IDS, True)
        self.assertEqual({i: self.e.current(i) for i in engine.v.IDS}, before)
        self.assertEqual(self.e.verify(), "rolled_back")

    def test_detect_drift(self):
        self.install()
        (self.modules / engine.v.MAIN / "Module.php").write_text("changed")
        with self.assertRaisesRegex(ValueError, "inventory mismatch"):
            self.e.verify()

    def test_reject_omitted_existing_widget(self):
        self.install()
        with self.assertRaisesRegex(ValueError, "must be included"):
            self.e.plan(self.dist, COMMIT, (engine.v.MAIN,), True)

    def test_state_inside_webroot_rejected(self):
        inside = self.webroot / "backup"
        inside.mkdir(mode=0o700)
        with self.assertRaisesRegex(ValueError, "outside the entire webroot"):
            engine.Engine(self.modules, inside, self.webroot)

    def test_invalid_input_no_snapshot(self):
        (self.dist / "extra").write_text("unexpected")
        with self.assertRaises(ValueError):
            self.install()
        self.assertEqual(list(self.state.glob("tx-*")), [])

    def test_interrupted_apply_recovery(self):
        self.install()
        before = {i: self.e.current(i) for i in engine.v.IDS}
        rename = engine.os.rename
        def interrupt(src, dst):
            if src.parent.name == "stage" and src.name == engine.v.IDS[1]:
                raise KeyboardInterrupt("synthetic process interruption")
            return rename(src, dst)
        with patch.object(engine.os, "rename", side_effect=interrupt):
            with self.assertRaises(KeyboardInterrupt):
                self.e.apply(self.dist, COMMIT, engine.v.IDS, True)
        self.assertEqual(self.e.status()["phase"], "applying")
        self.e.rollback()
        self.assertEqual({i: self.e.current(i) for i in engine.v.IDS}, before)
        self.assertEqual(self.e.verify(), "rolled_back")

    def test_interrupted_rollback_recovery(self):
        self.install()
        rename = engine.os.rename
        def interrupt(src, dst):
            if dst.parent.name == "displaced" and src.name == engine.v.IDS[-2]:
                raise KeyboardInterrupt("synthetic rollback interruption")
            return rename(src, dst)
        with patch.object(engine.os, "rename", side_effect=interrupt):
            with self.assertRaises(KeyboardInterrupt):
                self.e.rollback()
        self.assertEqual(self.e.status()["phase"], "rolling_back")
        self.e.rollback()
        self.assertEqual(list(self.modules.iterdir()), [])
        self.assertEqual(self.e.verify(), "rolled_back")

    def test_lock(self):
        with self.e.lock():
            with self.assertRaises(BlockingIOError):
                self.e.lock().__enter__()


if __name__ == "__main__":
    unittest.main()
