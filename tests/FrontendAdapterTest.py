#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
import importlib.util
import json
import tempfile
import unittest
from pathlib import Path

spec = importlib.util.spec_from_file_location("adapters", Path(__file__).resolve().parents[1] / "tools/nt-frontend-adapters.py")
a = importlib.util.module_from_spec(spec)
spec.loader.exec_module(a)


class AdapterTest(unittest.TestCase):
    def setUp(self):
        self.calls = []
        self.native_states = {"web.service": "active", "php.service": "active"}
        self.cid = "a" * 64
        self.running = True
        self.mount = {"Destination": "/usr/share/zabbix/modules", "Source": "/synthetic/modules",
                      "RW": True, "Type": "bind"}

    def run_native(self, argv):
        self.calls.append(argv)
        if argv[1] == "show":
            return "loaded" if "--property=LoadState" in argv else self.native_states[argv[-1]]
        self.native_states[argv[-1]] = "inactive" if argv[1] == "stop" else "active"
        return ""

    def run_docker(self, argv):
        self.calls.append(argv)
        if argv[1] == "inspect":
            state = {"Status": "running" if self.running else "exited", "Running": self.running,
                     "Paused": False, "Restarting": False}
            return "\n".join(json.dumps(x) for x in (self.cid, [self.mount], state))
        self.running = argv[1] == "start"
        return ""

    def native(self):
        return a.NativeAdapter(("web.service", "php.service"), lambda: True,
                               lambda: True, lambda: True, self.run_native)

    def docker(self):
        return a.DockerAdapter(self.cid, "/synthetic/modules", self.mount["Destination"],
                               lambda: True, lambda: True, lambda: True, self.run_docker)

    def test_native_order(self):
        n = self.native()
        n.stop()
        n.assert_stopped()
        n.prepare_files()
        n.start()
        n.assert_healthy()
        self.assertEqual([x[1:] for x in self.calls if x[1] in ("stop", "start")],
                         [["stop", "web.service"], ["stop", "php.service"],
                          ["start", "php.service"], ["start", "web.service"]])

    def test_native_invalid_unit(self):
        with self.assertRaises(RuntimeError):
            a.NativeAdapter(("--all.service",), None, None, None)

    def test_native_health_failure(self):
        n = self.native()
        n.health = lambda: False
        with self.assertRaisesRegex(RuntimeError, "Frontend health"):
            n.assert_healthy()

    def test_docker_lifecycle(self):
        d = self.docker()
        d.stop()
        d.assert_stopped()
        d.prepare_files()
        d.start()
        d.assert_healthy()

    def test_docker_changed_mount(self):
        d = self.docker()
        self.mount["RW"] = False
        with self.assertRaisesRegex(RuntimeError, "mount changed"):
            d.stop()
        self.assertFalse(any(x[1] == "stop" for x in self.calls))

    def test_docker_running_not_isolated(self):
        with self.assertRaisesRegex(RuntimeError, "isolation"):
            self.docker().assert_stopped()

    def test_lease_exclusive(self):
        with tempfile.TemporaryDirectory() as state:
            with a.maintenance_lease(state):
                with self.assertRaises(BlockingIOError):
                    with a.maintenance_lease(state):
                        pass


if __name__ == "__main__":
    unittest.main()
