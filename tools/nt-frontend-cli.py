#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Unified experimental frontend CLI. Writes are restricted to synthetic labs.

Real service adapters are intentionally not exposed until the isolated
integration gate, ownership/SELinux policy and authenticated health checks
are implemented and certified.
"""
import argparse
import importlib.util
import json
import os
import stat
import sys
from pathlib import Path


def load(name):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).with_name(name + ".py"))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


tx = load("nt-frontend-transaction")
rec = load("nt-frontend-recovery")


def require(ok, message):
    if not ok:
        raise ValueError(message)


def lab_layout(root):
    require(root.is_absolute() and not root.is_symlink() and root.is_dir(), "Explicit absolute lab directory required")
    root = root.resolve()
    require(root != Path("/") and root.stat().st_uid == os.geteuid()
            and stat.S_IMODE(root.stat().st_mode) == 0o700, "Private operator-owned lab required")
    marker = root / ".nt-synthetic-lab"
    require(marker.is_file() and not marker.is_symlink()
            and marker.read_text() == "NT SYNTHETIC LAB ONLY\n", "Synthetic lab marker required")
    web, state = root / "webroot", root / "state"
    modules = web / "modules"
    for p in (web, modules, state):
        require(p.is_dir() and not p.is_symlink() and root in p.resolve().parents,
                "Invalid lab layout")
        require(not os.path.ismount(p), "Mounted lab target unsupported")
    return tx.Engine(modules, state, web)


class LabService:
    """Persistent synthetic service state; never invokes systemctl or Docker."""
    def __init__(self, engine):
        self.engine = engine
        self.path = engine.state / "synthetic-service.json"

    def assert_target(self):
        require(not self.path.is_symlink(), "Invalid synthetic state")

    def running(self):
        self.assert_target()
        if not self.path.exists():
            return True
        value = json.loads(self.path.read_text()).get("running")
        require(type(value) is bool, "Invalid synthetic service state")
        return value

    def stop(self):
        self.assert_target()
        tx.write_json(self.path, {"running": False})

    def assert_stopped(self):
        require(not self.running(), "Synthetic frontend still running")

    def prepare_files(self):
        self.assert_stopped()
        # The filesystem engine already verifies content/mode; this is not
        # a real ownership, ACL or SELinux validation.
        self.engine.verify()

    def start(self):
        self.assert_target()
        tx.write_json(self.path, {"running": True})

    def assert_healthy(self):
        require(self.running(), "Synthetic frontend not running")


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", choices=["check", "plan", "status", "verify",
                                            "install", "update", "recover"])
    parser.add_argument("--lab-root", type=Path, required=True)
    parser.add_argument("--distribution", type=Path)
    parser.add_argument("--expected-commit")
    parser.add_argument("--expected-manifest-sha256")
    parser.add_argument("--widgets", choices=["all", "none"], default="all")
    parser.add_argument("--update-plan", action="store_true")
    parser.add_argument("--synthetic-confirmed", action="store_true")
    args = parser.parse_args(argv)
    try:
        engine = lab_layout(args.lab_root)
        service = LabService(engine)
        recovery = rec.Recovery(engine, service, "synthetic:" + str(engine.modules), tx.write_json)
        selection = tx.v.IDS if args.widgets == "all" else (tx.v.MAIN,)
        if args.command in ("install", "update", "recover"):
            require(args.synthetic_confirmed, "Explicit synthetic lab confirmation required")
        if args.command in ("plan", "install", "update"):
            require(args.distribution is not None and args.expected_commit,
                    "Distribution and expected commit required")
        if args.command == "check":
            result = {"scope": "synthetic-lab-only", "runtime_verified": False,
                      "service_simulated_running": service.running()}
        elif args.command == "status":
            result = {"filesystem": engine.status(), "orchestration": recovery.status(),
                      "service_simulated_running": service.running()}
        elif args.command == "verify":
            service.assert_healthy()
            result = {"filesystem": engine.verify(), "orchestration": recovery.status()["phase"],
                      "runtime_verified": False}
        elif args.command == "plan":
            result = engine.plan(args.distribution, args.expected_commit, selection,
                                 args.update_plan, args.expected_manifest_sha256)
        elif args.command == "recover":
            result = recovery.recover()
        else:
            result = recovery.install(args.distribution, args.expected_commit, selection,
                                      args.command == "update", args.expected_manifest_sha256)
        print(json.dumps({"scope": "synthetic-lab-only", "result": result}, indent=2))
    except (ValueError, RuntimeError, OSError, TypeError, KeyError) as exc:
        print(f"FRONTEND=FAIL: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
