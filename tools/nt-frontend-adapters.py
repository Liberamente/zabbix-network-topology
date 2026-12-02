#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Experimental service adapters; library only, not a production installer."""
import contextlib
import fcntl
import json
import os
import re
import subprocess
from pathlib import Path


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def execute(argv):
    return subprocess.run(argv, check=True, capture_output=True, text=True,
                          timeout=120).stdout.strip()


@contextlib.contextmanager
def maintenance_lease(state):
    state = Path(state)
    require(state.is_dir() and not state.is_symlink(), "Invalid state directory")
    st = state.stat()
    require(st.st_uid == os.geteuid() and st.st_mode & 0o077 == 0,
            "Private operator-owned state required")
    fd = os.open(state / "maintenance.lock", os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield
    finally:
        os.close(fd)


class NativeAdapter:
    """Explicit dedicated service units, never guessed from installed software.

    Callbacks must verify target mapping, frontend health, and file metadata.
    Unit ordering is supplied by the operator: stop in order, start in reverse.
    Shared units, socket activation and other frontend replicas are unsupported.
    """
    def __init__(self, units, target_check, prepare, health, run=execute):
        self.units = tuple(units)
        require(bool(self.units) and len(set(self.units)) == len(self.units),
                "Explicit unique service units required")
        require(all(re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.@-]*\.service", u)
                    for u in self.units), "Invalid systemd unit")
        self.target_check, self.prepare, self.health = target_check, prepare, health
        self.run = run

    def state(self, unit):
        return self.run(["systemctl", "show", "--property=ActiveState", "--value", unit])

    def assert_target(self):
        require(self.target_check() is True, "Native target not verified")
        for unit in self.units:
            require(self.run(["systemctl", "show", "--property=LoadState", "--value", unit])
                    == "loaded", "Unit is not loaded")

    def stop(self):
        self.assert_target()
        for unit in self.units:
            self.run(["systemctl", "stop", unit])

    def assert_stopped(self):
        require(all(self.state(u) == "inactive" for u in self.units), "Native isolation not verified")

    def prepare_files(self):
        self.assert_stopped()
        require(self.prepare() is True, "File metadata not verified")

    def start(self):
        self.assert_target()
        for unit in reversed(self.units):
            self.run(["systemctl", "start", unit])

    def assert_healthy(self):
        require(all(self.state(u) == "active" for u in self.units), "Native units not active")
        require(self.health() is True, "Frontend health not verified")


class DockerAdapter:
    """Pinned full container ID and exact local bind mount."""
    def __init__(self, container_id, modules, destination, target_check, prepare,
                 health, run=execute):
        require(re.fullmatch(r"[a-f0-9]{64}", container_id) is not None,
                "Full container ID required")
        require(destination.startswith("/") and destination.endswith("/modules")
                and ".." not in destination.split("/"), "Invalid modules destination")
        self.id, self.modules, self.destination = container_id, Path(modules).resolve(), destination
        self.target_check, self.prepare, self.health = target_check, prepare, health
        self.run = run

    def inspect(self):
        # Read only selected fields; never emit the container environment.
        raw = self.run(["docker", "inspect", "--type", "container", "--format",
                        "{{json .Id}}\n{{json .Mounts}}\n{{json .State}}", self.id])
        identity, mounts, state = (json.loads(x) for x in raw.splitlines())
        require(identity == self.id, "Container identity changed")
        matches = [m for m in mounts if m.get("Destination") == self.destination]
        require(len(matches) == 1, "Exact modules mount required")
        m = matches[0]
        require(m.get("Type") == "bind" and m.get("RW") is True
                and Path(m.get("Source", "")).resolve() == self.modules,
                "Modules mount changed")
        require(not any(x.get("Destination", "").startswith(self.destination + "/")
                        for x in mounts), "Nested modules mount")
        return state

    def assert_target(self):
        require(self.target_check() is True, "Local daemon and exclusive frontend target not verified")
        self.inspect()

    def stop(self):
        self.assert_target()
        self.run(["docker", "stop", self.id])

    def assert_stopped(self):
        state = self.inspect()
        require(state.get("Status") == "exited" and state.get("Running") is False,
                "Container isolation not verified")

    def prepare_files(self):
        self.assert_stopped()
        require(self.prepare() is True, "File metadata not verified")

    def start(self):
        self.assert_target()
        self.run(["docker", "start", self.id])

    def assert_healthy(self):
        state = self.inspect()
        require(state.get("Running") is True and state.get("Paused") is False
                and state.get("Restarting") is False, "Container not running normally")
        require(state.get("Health", {}).get("Status", "none") in ("healthy", "none"),
                "Container health check not healthy")
        require(self.health() is True, "Frontend health not verified")
