#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Offline frontend filesystem transaction. Run only during a maintenance window."""
import argparse
import contextlib
import fcntl
import importlib.util
import io
import json
import os
import shutil
import stat
import sys
import re
import uuid
import zipfile
from pathlib import Path

spec = importlib.util.spec_from_file_location("nt_validate", Path(__file__).with_name("nt-distribution-validate.py"))
v = importlib.util.module_from_spec(spec)
spec.loader.exec_module(v)


def require(ok, msg):
    if not ok:
        raise ValueError(msg)


def inventory(root):
    require(root.is_dir() and not root.is_symlink(), f"Not a regular directory: {root}")
    result = {}
    for p in sorted(root.rglob("*")):
        mode = p.lstat().st_mode
        rel = p.relative_to(root).as_posix()
        require(stat.S_ISREG(mode) or stat.S_ISDIR(mode), f"Special entry: {rel}")
        result[rel] = ["d", stat.S_IMODE(mode)] if stat.S_ISDIR(mode) else [
            "f", stat.S_IMODE(mode), v.digest(p.read_bytes())]
    return result


def sync_dir(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def sync_tree(root):
    for p in root.rglob("*"):
        if p.is_file():
            with p.open("rb") as stream:
                os.fsync(stream.fileno())
    for p in sorted((p for p in root.rglob("*") if p.is_dir()), key=lambda p: -len(p.parts)):
        sync_dir(p)
    sync_dir(root)


def write_json(path, data):
    tmp = path.with_suffix(".tmp")
    with tmp.open("w", encoding="utf-8") as stream:
        json.dump(data, stream, indent=2, sort_keys=True)
        stream.flush()
        os.fsync(stream.fileno())
    os.replace(tmp, path)
    sync_dir(path.parent)


class Engine:
    def __init__(self, modules, state, webroot):
        require(not modules.is_symlink() and modules.is_dir(), "Invalid modules directory")
        self.modules = modules.resolve()
        self.state = state.resolve()
        require(webroot.is_dir() and not webroot.is_symlink(), "Invalid explicit webroot")
        self.webroot = webroot.resolve()
        require(self.webroot in self.modules.parents, "Modules must be inside the declared webroot")
        require(self.state != self.webroot and self.webroot not in self.state.parents
                and self.state not in self.webroot.parents, "State must be outside the entire webroot")
        require(self.modules != self.state and self.modules not in self.state.parents
                and self.state not in self.modules.parents, "State and modules must be separate")
        require(not state.is_symlink(), "State must not be a symlink")
        require(self.state.is_dir(), "Create private state directory outside webroot first")
        require(self.state.stat().st_uid == os.geteuid()
                and self.state.stat().st_mode & 0o077 == 0, "State must be private and owned by operator")
        require(self.modules.stat().st_dev == self.state.stat().st_dev,
                "State and modules must be on the same filesystem for atomic renames")
        self.journal = self.state / "journal.json"
        self._session_active = False

    @contextlib.contextmanager
    def session(self):
        # Same lock as standalone mutations; session owner may call apply/rollback.
        require(not self._session_active, "Nested session is unsupported")
        with self.lock():
            self._session_active = True
            try:
                yield
            finally:
                self._session_active = False

    @contextlib.contextmanager
    def mutation(self):
        if self._session_active:
            yield
        else:
            with self.lock():
                pending = self.state / "orchestration.json"
                require(not pending.is_symlink(), "Unsafe orchestration journal")
                if pending.exists():
                    require(json.loads(pending.read_text()).get("phase") in ("committed", "restored"),
                            "Recover pending orchestration first")
                yield

    @contextlib.contextmanager
    def lock(self):
        fd = os.open(self.state / "lock", os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            yield
        finally:
            os.close(fd)

    def status(self):
        if not self.journal.exists():
            return {"phase": "unmanaged"}
        require(not self.journal.is_symlink(), "Journal must not be a symlink")
        data = json.loads(self.journal.read_text())
        require(data.get("phase") in ("applying", "committed", "rolling_back", "rolled_back"), "Invalid journal phase")
        require(isinstance(data.get("transaction"), str) and
                re.fullmatch(r"tx-[a-f0-9]{32}", data["transaction"]), "Invalid transaction ID")
        require(isinstance(data.get("ids"), list) and v.MAIN in data["ids"] and
                len(data["ids"]) == len(set(data["ids"])) and set(data["ids"]) <= set(v.IDS), "Invalid journal components")
        require(data.get("modules") == str(self.modules) and data.get("webroot") == str(self.webroot),
                "Journal belongs to a different frontend")
        return data

    def current(self, module_id):
        p = self.modules / module_id
        if not p.exists() and not p.is_symlink():
            return None
        result = inventory(p)
        mf = json.loads((p / "manifest.json").read_text())
        require(mf.get("id") == module_id, f"Foreign component at {p}")
        return result

    def plan(self, distribution, commit, selection, update, pin=None):
        data = v.validate(distribution, commit, pin)
        ids = [c["id"] for c in data["components"] if c["id"] in selection]
        require(v.MAIN in ids and set(ids) == set(selection), "Invalid component selection")
        # Existing optional widgets must be updated together, not left stale.
        for module_id in v.IDS:
            if module_id not in ids:
                require(self.current(module_id) is None, f"Existing widget must be included: {module_id}")
        previous = {i: self.current(i) for i in ids}
        if update:
            require(previous[v.MAIN] is not None, "Update requires an existing main module")
        else:
            require(all(x is None for x in previous.values()), "Install requires absent components")
        return {"source_commit": commit, "ids": ids, "previous": previous}

    def apply(self, distribution, commit, selection, update=False, pin=None):
        with self.mutation():
            prior = self.status()
            require(prior["phase"] in ("unmanaged", "committed", "rolled_back"), "Recover interrupted transaction first")
            # Validate before making any private snapshot, then revalidate the exact copied bytes.
            v.validate(distribution, commit, pin)
            # Reject special input entries without traversing arbitrary directory contents.
            tx = self.state / ("tx-" + uuid.uuid4().hex)
            tx.mkdir(mode=0o700)
            snapshot = tx / "distribution"
            snapshot.mkdir(mode=0o700)
            names = [v.MANIFEST, v.SUMS] + [i + ".zip" for i in v.IDS]
            for name in names:
                limit = v.MAX_METADATA if name in (v.MANIFEST, v.SUMS) else v.MAX_ARCHIVE
                with (snapshot / name).open("xb") as stream:
                    stream.write(v.read_regular(distribution / name, limit))
            sync_tree(snapshot)
            plan = self.plan(snapshot, commit, selection, update, pin)
            stage = tx / "stage"
            backup = tx / "backup"
            stage.mkdir()
            backup.mkdir()
            data = v.validate(snapshot, commit, pin)
            expected = {}
            for c in data["components"]:
                i = c["id"]
                if i not in plan["ids"]:
                    continue
                raw = v.read_regular(snapshot / c["archive"], v.MAX_ARCHIVE)
                require(v.digest(raw) == c["sha256"], "Archive changed")
                v.inspect_archive(raw, c, commit)
                with zipfile.ZipFile(io.BytesIO(raw)) as archive:
                    for member in archive.infolist():
                        path = stage / member.filename
                        if member.is_dir():
                            path.mkdir(parents=True, exist_ok=True)
                            path.chmod(0o755)
                        else:
                            path.parent.mkdir(parents=True, exist_ok=True)
                            with path.open("xb") as stream:
                                stream.write(archive.read(member))
                            path.chmod(0o644)
                expected[i] = inventory(stage / i)
            sync_tree(stage)
            journal = {**plan, "phase": "applying", "transaction": tx.name, "expected": expected,
                       "modules": str(self.modules), "webroot": str(self.webroot),
                       "prior_transaction": prior.get("transaction")}
            sync_dir(tx)
            sync_dir(self.state)
            write_json(self.journal, journal)
            try:
                for i in plan["ids"]:
                    require(self.current(i) == plan["previous"][i], f"Target changed: {i}")
                    if plan["previous"][i] is not None:
                        os.rename(self.modules / i, backup / i)
                        sync_dir(backup)
                        sync_dir(self.modules)
                    os.rename(stage / i, self.modules / i)
                    sync_dir(stage)
                    sync_dir(self.modules)
                require(all(self.current(i) == expected[i] for i in plan["ids"]), "Post-copy verification failed")
                journal["phase"] = "committed"
                write_json(self.journal, journal)
            except Exception:
                self._restore(journal)
                raise
            return journal

    def _restore(self, journal):
        tx = self.state / journal["transaction"]
        require(tx.is_dir() and not tx.is_symlink(), "Missing or unsafe transaction directory")
        backup = tx / "backup"
        require(backup.is_dir() and not backup.is_symlink(), "Missing or unsafe backup directory")
        displaced = tx / "displaced"
        displaced.mkdir(exist_ok=True)
        require(displaced.is_dir() and not displaced.is_symlink(), "Unsafe displaced directory")
        sync_dir(tx)
        journal["phase"] = "rolling_back"
        write_json(self.journal, journal)
        for i in reversed(journal["ids"]):
            before = journal["previous"][i]
            now = self.current(i)
            saved = backup / i
            if now == before and not saved.exists():
                continue
            if saved.exists():
                require(inventory(saved) == before, f"Backup changed: {i}")
            else:
                require(before is None, f"Missing backup: {i}")
            if now is not None:
                require(now == journal["expected"][i], f"Unexpected target content: {i}")
                require(not (displaced / i).exists(), f"Displaced target already exists: {i}")
                os.rename(self.modules / i, displaced / i)
                sync_dir(displaced)
                sync_dir(self.modules)
            if saved.exists():
                os.rename(saved, self.modules / i)
                sync_dir(backup)
                sync_dir(self.modules)
            require(self.current(i) == before, f"Restore verification failed: {i}")
        journal["phase"] = "rolled_back"
        write_json(self.journal, journal)
        return journal

    def rollback(self):
        with self.mutation():
            journal = self.status()
            require(journal["phase"] in ("committed", "applying", "rolling_back"), "No recoverable transaction")
            return self._restore(journal)

    def verify(self):
        journal = self.status()
        require(journal["phase"] in ("committed", "rolled_back"), "No completed transaction")
        expected = journal["expected"] if journal["phase"] == "committed" else journal["previous"]
        require(all(self.current(i) == expected[i] for i in journal["ids"]), "Runtime inventory mismatch")
        return journal["phase"]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", choices=["plan", "install", "update", "verify", "rollback", "status"])
    parser.add_argument("--modules", type=Path, required=True)
    parser.add_argument("--state", type=Path, required=True)
    parser.add_argument("--webroot", type=Path, required=True)
    parser.add_argument("--distribution", type=Path)
    parser.add_argument("--expected-commit")
    parser.add_argument("--expected-manifest-sha256")
    parser.add_argument("--widgets", choices=["all", "none"], default="all")
    parser.add_argument("--update-plan", action="store_true")
    parser.add_argument("--offline-confirmed", action="store_true")
    args = parser.parse_args()
    try:
        engine = Engine(args.modules, args.state, args.webroot)
        selection = v.IDS if args.widgets == "all" else (v.MAIN,)
        if args.command in ("plan", "install", "update"):
            require(args.distribution is not None and args.expected_commit, "Distribution and expected commit required")
            if args.command == "plan":
                result = engine.plan(args.distribution, args.expected_commit, selection, args.update_plan,
                                     args.expected_manifest_sha256)
            else:
                require(args.offline_confirmed, "Explicit offline maintenance confirmation required")
                result = engine.apply(args.distribution, args.expected_commit, selection,
                                      args.command == "update", args.expected_manifest_sha256)
        elif args.command == "rollback":
            require(args.offline_confirmed, "Explicit offline maintenance confirmation required")
            result = engine.rollback()
        elif args.command == "verify":
            result = engine.verify()
        else:
            result = engine.status()
        print(json.dumps(result, indent=2, sort_keys=True))
    except (OSError, ValueError, RuntimeError, zipfile.BadZipFile) as exc:
        print(f"TRANSACTION=FAIL: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
