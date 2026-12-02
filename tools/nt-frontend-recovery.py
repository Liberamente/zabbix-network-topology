#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Persistent recovery coordinator for isolated frontend experiments."""
import json
from pathlib import Path


class RecoveryError(RuntimeError):
    pass


class Recovery:
    """Requires an exclusive engine session and a stable adapter identity.

    The caller must ensure initially healthy dedicated services, exclusive
    target access, and verified metadata/health callbacks. No production CLI.
    """
    def __init__(self, engine, adapter, identity, write_json):
        if not isinstance(identity, str) or not identity:
            raise ValueError("Explicit stable adapter identity required")
        self.engine, self.adapter = engine, adapter
        self.identity, self.write_json = identity, write_json
        self.path = Path(engine.state) / "orchestration.json"

    def status(self):
        if self.path.is_symlink():
            raise RecoveryError("Unsafe orchestration journal")
        if not self.path.exists():
            return {"phase": "unmanaged"}
        data = json.loads(self.path.read_text())
        if (data.get("identity") != self.identity
                or data.get("modules") != str(self.engine.modules)
                or data.get("phase") not in ("stopping", "applying", "starting",
                                              "recovering", "committed", "restored")):
            raise RecoveryError("Invalid or foreign orchestration journal")
        return data

    def save(self, data, phase):
        data = {**data, "phase": phase}
        self.write_json(self.path, data)
        return data

    def install(self, distribution, commit, selection, update=False, pin=None):
        with self.engine.session():
            if self.status()["phase"] not in ("unmanaged", "committed", "restored"):
                raise RecoveryError("Recover pending orchestration first")
            self.adapter.assert_target()
            self.adapter.assert_healthy()
            prior = self.engine.status()
            if prior["phase"] not in ("unmanaged", "committed", "rolled_back"):
                raise RecoveryError("Pending filesystem transaction")
            self.engine.plan(distribution, commit, selection, update, pin)
            record = self.save({"identity": self.identity, "modules": str(self.engine.modules),
                                "prior": prior.get("transaction"), "prior_phase": prior["phase"],
                                "source_commit": commit}, "stopping")
            try:
                self.adapter.stop()
                self.adapter.assert_stopped()
                record = self.save(record, "applying")
                result = self.engine.apply(distribution, commit, selection, update, pin)
                self.adapter.prepare_files()
                self.engine.verify()
                record = self.save({**record, "candidate": result["transaction"]}, "starting")
                self.adapter.start()
                self.adapter.assert_healthy()
                self.engine.verify()
                self.save(record, "committed")
                return result
            except Exception as original:
                try:
                    self._recover(self.status())
                except Exception as failure:
                    raise RecoveryError("Recovery incomplete; journal retained") from failure
                raise RecoveryError("Installation failed; previous frontend restored") from original

    def recover(self):
        with self.engine.session():
            return self._recover(self.status())

    def _recover(self, record):
        if record["phase"] not in ("stopping", "applying", "starting", "recovering"):
            raise RecoveryError("No pending orchestration")
        self.adapter.assert_target()
        record = self.save(record, "recovering")
        self.adapter.stop()
        self.adapter.assert_stopped()
        current = self.engine.status()
        tx = current.get("transaction")
        if tx != record["prior"]:
            if (current.get("prior_transaction") != record["prior"]
                    or current.get("source_commit") != record["source_commit"]
                    or (record.get("candidate") and tx != record["candidate"])):
                raise RecoveryError("Unrelated transaction; refusing rollback")
            if current["phase"] in ("applying", "committed", "rolling_back"):
                self.engine.rollback()
            elif current["phase"] != "rolled_back":
                raise RecoveryError("Unexpected filesystem phase")
            self.engine.verify()
        elif current["phase"] != record["prior_phase"]:
            raise RecoveryError("Previous transaction phase changed")
        self.adapter.start()
        self.adapter.assert_healthy()
        return self.save(record, "restored")
