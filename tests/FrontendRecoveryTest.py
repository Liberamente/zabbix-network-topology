#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
import importlib.util
import tempfile
import unittest
from pathlib import Path

from FrontendTransactionTest import TransactionTest, engine, COMMIT

spec = importlib.util.spec_from_file_location("recovery", Path(__file__).resolve().parents[1] / "tools/nt-frontend-recovery.py")
r = importlib.util.module_from_spec(spec)
spec.loader.exec_module(r)


class Service:
    def __init__(self):
        self.running = True
        self.interrupt_stop = False
        self.interrupt_start = False

    def assert_target(self):
        pass

    def assert_healthy(self):
        if not self.running:
            raise RuntimeError("Not running")

    def stop(self):
        self.running = False
        if self.interrupt_stop:
            self.interrupt_stop = False
            raise KeyboardInterrupt()

    def assert_stopped(self):
        if self.running:
            raise RuntimeError("Still running")

    def prepare_files(self):
        self.assert_stopped()

    def start(self):
        self.running = True
        if self.interrupt_start:
            self.interrupt_start = False
            raise KeyboardInterrupt()


class RecoveryTest(unittest.TestCase):
    def setUp(self):
        fixture = TransactionTest()
        fixture.setUp()
        self.addCleanup(fixture.doCleanups)
        self.e, self.dist = fixture.e, fixture.dist
        self.service = Service()
        self.r = r.Recovery(self.e, self.service, "synthetic-target", engine.write_json)

    def install(self):
        return self.r.install(self.dist, COMMIT, engine.v.IDS)

    def test_success(self):
        self.install()
        self.assertEqual(self.r.status()["phase"], "committed")
        self.assertTrue(self.service.running)

    def test_interrupted_stop(self):
        self.service.interrupt_stop = True
        with self.assertRaises(KeyboardInterrupt):
            self.install()
        self.assertEqual(self.r.status()["phase"], "stopping")
        self.r.recover()
        self.assertTrue(self.service.running)
        self.assertEqual(self.e.status()["phase"], "unmanaged")

    def test_interrupted_start(self):
        self.service.interrupt_start = True
        with self.assertRaises(KeyboardInterrupt):
            self.install()
        self.assertEqual(self.r.status()["phase"], "starting")
        self.r.recover()
        self.assertEqual(self.e.verify(), "rolled_back")
        self.assertTrue(self.service.running)

    def test_pending_blocks_direct_mutation(self):
        self.service.interrupt_stop = True
        with self.assertRaises(KeyboardInterrupt):
            self.install()
        with self.assertRaisesRegex(ValueError, "pending orchestration"):
            self.e.apply(self.dist, COMMIT, engine.v.IDS)

    def test_foreign_identity(self):
        self.install()
        foreign = r.Recovery(self.e, self.service, "other-target", engine.write_json)
        with self.assertRaisesRegex(r.RecoveryError, "foreign"):
            foreign.status()

    def test_session_excludes_second_engine(self):
        other = engine.Engine(self.e.modules, self.e.state, self.e.webroot)
        with self.e.session():
            with self.assertRaises(BlockingIOError):
                other.apply(self.dist, COMMIT, engine.v.IDS)


if __name__ == "__main__":
    unittest.main()
