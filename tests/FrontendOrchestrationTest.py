#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
import contextlib
import importlib.util
import unittest
from pathlib import Path

spec = importlib.util.spec_from_file_location(
    "orchestration", Path(__file__).resolve().parents[1] / "tools/nt-frontend-orchestrate.py")
o = importlib.util.module_from_spec(spec)
spec.loader.exec_module(o)


class FakeEngine:
    def __init__(self):
        self.journal = {"phase": "committed", "transaction": "previous"}
        self.fail = False
        self.rollbacks = 0

    def status(self):
        return dict(self.journal)

    def plan(self, *args):
        return {}

    def apply(self, *args):
        if self.fail:
            raise OSError("synthetic staging failure")
        self.journal = {"phase": "committed", "transaction": "candidate"}
        return self.status()

    def verify(self):
        assert self.journal["phase"] in ("committed", "rolled_back")

    def rollback(self):
        self.rollbacks += 1
        self.journal["phase"] = "rolled_back"


class FakeService:
    def __init__(self):
        self.running = True
        self.fail_health_once = False
        self.fail_stop_after_start = False
        self.starts = 0
        self.fail_prepare = False

    def assert_target(self):
        pass

    def stop(self):
        if self.starts and self.fail_stop_after_start:
            raise RuntimeError("synthetic isolation failure")
        self.running = False

    def assert_stopped(self):
        assert not self.running

    def prepare_files(self):
        assert not self.running
        if self.fail_prepare:
            raise RuntimeError("synthetic permission failure")

    def start(self):
        self.running = True
        self.starts += 1

    def assert_healthy(self):
        assert self.running
        if self.fail_health_once:
            self.fail_health_once = False
            raise RuntimeError("synthetic health failure")


class OrchestrationTest(unittest.TestCase):
    def setUp(self):
        self.engine = FakeEngine()
        self.service = FakeService()

    def run_install(self):
        return o.orchestrate(self.engine, self.service, None, "a" * 40, (),
                             maintenance_lease=contextlib.nullcontext())

    def test_success(self):
        self.assertEqual(self.run_install()["transaction"], "candidate")
        self.assertTrue(self.service.running)
        self.assertEqual(self.engine.rollbacks, 0)

    def test_failed_health_restores(self):
        self.service.fail_health_once = True
        with self.assertRaisesRegex(o.OrchestrationError, "previous filesystem restored"):
            self.run_install()
        self.assertEqual(self.engine.rollbacks, 1)
        self.assertTrue(self.service.running)

    def test_failed_prepare_restores(self):
        self.service.fail_prepare = True
        with self.assertRaisesRegex(o.OrchestrationError, "previous filesystem restored"):
            self.run_install()
        self.assertEqual(self.engine.rollbacks, 1)

    def test_staging_failure_preserves_previous_transaction(self):
        self.engine.fail = True
        with self.assertRaises(o.OrchestrationError):
            self.run_install()
        self.assertEqual(self.engine.rollbacks, 0)
        self.assertEqual(self.engine.journal["transaction"], "previous")
        self.assertTrue(self.service.running)

    def test_no_rollback_if_isolation_fails(self):
        self.service.fail_health_once = True
        self.service.fail_stop_after_start = True
        with self.assertRaisesRegex(o.OrchestrationError, "recovery not certified"):
            self.run_install()
        self.assertEqual(self.engine.rollbacks, 0)

    def test_pending_journal_rejected(self):
        self.engine.journal["phase"] = "applying"
        with self.assertRaisesRegex(o.OrchestrationError, "pending transaction"):
            self.run_install()
        self.assertTrue(self.service.running)


if __name__ == "__main__":
    unittest.main()
