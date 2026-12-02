#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Experimental orchestration contract; no real service adapter is enabled.

A caller must supply an adapter bound to the exact frontend, and hold an
exclusive maintenance lease spanning filesystem and service operations.
This module is deliberately not a production command-line installer.
"""
from typing import Protocol


class ServiceAdapter(Protocol):
    def assert_target(self): ...
    def stop(self): ...
    def assert_stopped(self): ...
    def prepare_files(self): ...
    def start(self): ...
    def assert_healthy(self): ...


class OrchestrationError(RuntimeError):
    pass


def orchestrate(engine, adapter, distribution, commit, selection, *,
                update=False, pin=None, maintenance_lease):
    """Coordinate an offline transaction using a caller-owned maintenance lease.

    The lease must exclude other operators and service managers. Engine locks
    alone do not provide this guarantee. Recovery never swaps a running frontend.
    If isolation cannot be verified, leave the journal intact for manual recovery.
    """
    with maintenance_lease:
        adapter.assert_target()
        prior = engine.status()
        if prior["phase"] not in ("unmanaged", "committed", "rolled_back"):
            raise OrchestrationError("Recover the pending transaction first")
        engine.plan(distribution, commit, selection, update, pin)
        adapter.stop()
        adapter.assert_stopped()
        try:
            result = engine.apply(distribution, commit, selection, update, pin)
            adapter.prepare_files()
            engine.verify()
            adapter.start()
            adapter.assert_healthy()
            engine.verify()
            return result
        except Exception as original:
            try:
                adapter.stop()
                adapter.assert_stopped()
                current = engine.status()
                new_transaction = current.get("transaction") != prior.get("transaction")
                if new_transaction and current["phase"] in ("applying", "rolling_back", "committed"):
                    engine.rollback()
                    engine.verify()
                elif new_transaction and current["phase"] == "rolled_back":
                    engine.verify()
                elif current != prior:
                    raise OrchestrationError("Unexpected journal state; manual recovery required")
                # A failed fresh install may legitimately restore an empty
                # module directory. The adapter must check the frontend itself,
                # not require the absent candidate module to respond.
                adapter.start()
                adapter.assert_healthy()
            except Exception as recovery:
                raise OrchestrationError(
                    f"Installation failed: {original}; recovery not certified: {recovery}"
                ) from recovery
            raise OrchestrationError(f"Installation failed; previous filesystem restored: {original}") from original
