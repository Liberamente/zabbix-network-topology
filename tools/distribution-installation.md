# Coordinated distribution installation — validation gate (P7.2-A1)

This read-only gate consumes the candidate artifact produced by P7.1-B.
Obtain the artifact through the intended, successful GitHub Actions run.
Extract the **outer artifact** into a private staging directory outside the
webroot. Do not extract its component archives into the Zabbix frontend yet.

```bash
python3 tools/nt-distribution-validate.py \
  --distribution /path/to/distribution \
  --expected-commit FULL_40_CHARACTER_SOURCE_SHA
```

The optional `--expected-manifest-sha256` binds the manifest to a separately
trusted digest. A commit string or a checksum distributed together with the
archives is not a signature. A malicious producer can recompute all checksums;
authenticate the artifact source independently. Use a private, trusted staging
directory with no concurrent writers. The validator reads the complete bounded
archive into memory for checksum and ZIP inspection; it does not extract files,
change services, connect to Zabbix, or write a deployment journal.

Validation rejects unknown schema/status, inconsistent source SHA, missing or
extra components, invalid dependencies, archive size or hash mismatches,
unsafe paths, duplicate names, non-regular entries, encrypted or oversized
archives, forbidden development files, invalid manifests and CRC failures.
The main build-info must identify the expected commit and version.
Widget runtime files use the exact current five-widget allowlist.

The current candidate status is intentionally not accepted as a production
release authorization. Installation, filesystem transaction and rollback,
native/Docker service adapters, and runtime health checks are separate
P7.2 steps. Do not use a successful validation as evidence of deployment.

## Offline transaction engine (P7.2-A2)

Experimental filesystem-only engine for isolated testing. Requires Linux,
Python 3, explicit modules directory and a private, operator-owned state
 directory outside the entire webroot on the same filesystem. The frontend
must be quiesced before any write command; --offline-confirmed is an operator
assertion, not a service health check. Do not use in production before native
and Docker adapters, permissions/SELinux and runtime smoke tests are validated.

Commands: plan, install, update, verify, status, rollback. Supply --modules,
--webroot and --state for every command, and --distribution plus --expected-commit
for plan/install/update. --widgets all (default) or none; existing widgets
cannot be silently left behind. --update-plan selects update semantics for plan.
Write commands require --offline-confirmed. Backups and journal stay in the
private state directory. Rollback restores the last transaction, including
an interrupted apply, but refuses unexpected external modifications. Do not
remove state directories manually. The engine does not reload services,
register modules, alter DB/configuration, or remove legacy directories.
Multi-directory swaps are not globally atomic; maintenance isolation is required.

## P7.2-A3 — Preflight and recovery hardening

The transaction engine requires an explicit webroot and rejects state inside
that tree. This is a path containment check, not a proof of web server alias
configuration: the operator must independently verify all served roots and
bind mounts. Journal identity is bound to the explicit modules and webroot.
Older experimental journals without these fields are not supported.
Input files are validated before bounded private copying and revalidated
before extraction. Interruption tests simulate process interruption with
KeyboardInterrupt, not loss of power or filesystem failure.

The read-only preflight tool checks explicit native layout or Docker inspect
metadata, Zabbix version, state placement, same filesystem, available space,
and permissions. Docker inspection data must be collected independently from
the intended local daemon. Only a writable bind mount directly covering the
container modules directory is accepted; named volumes, remote daemons and
nested mounts require separate validation. Service stop/start, SELinux
relabeling, ownership policy and authenticated runtime checks remain pending.

## P7.2-A4 — Experimental orchestration contract

The coordinator defines service isolation, filesystem preparation, restart,
health verification and recovery ordering. Six synthetic scenarios exercise
success and failure paths. A failed staging operation must not roll back an
older unrelated transaction. If service isolation cannot be certified, the
coordinator refuses a filesystem rollback.

This is a library prototype, not an executable production installer. Real
native and Docker adapters, exclusive maintenance lease implementation,
service identity, SELinux/ownership policy, and authenticated frontend
health checks are still required. Process termination across service and
filesystem operations is not yet covered by a durable orchestration journal.
Do not call this coordinator against a live frontend.

## P7.2-A5 — Explicit service adapter primitives

Experimental library adapters use explicit systemd service units or a full
Docker container ID and exact writable local modules bind mount. No shell
interpolation or automatic unit discovery. Native stop order is explicit;
start order is reversed. Docker inspection selects identity, mounts and state
only. The separate maintenance lease serializes cooperating orchestrators
using the same private state directory. It does not exclude external service
managers or direct transaction commands.

Target validation, file ownership/SELinux preparation and authenticated
frontend health are mandatory caller callbacks; no default success callback
is supplied. Tests use synthetic command runners only. These primitives are
not a production installer. Durable orchestration journal, crash recovery,
service discovery and real isolated runtime tests remain pending. A stopped
service may remain stopped after an initial stop failure; manual recovery
must be available. Do not execute against production.

## P7.2-A6 — Persistent orchestration prototype

The new Recovery library records service transitions before stopping services,
applying files and restarting. Explicit recovery rolls back only the related
filesystem transaction, then checks the restored frontend. Standalone engine
mutations reject pending orchestration and share the engine session lock.
The session is single-threaded and for cooperating local processes using the
same state directory only; it is not a distributed or service-manager lock.
Initial frontend health and stable target identity must be verified by the
caller. Tests simulate interruption, not power loss. Production CLI, concrete
metadata and authenticated health policies, and isolated real-service tests
remain required. The older orchestration library is not a substitute for this
persistent coordinator. Do not mix the two in a deployment.

## P7.2-A7 — Unified synthetic laboratory CLI

The CLI integrates distribution planning, filesystem transactions and durable
service orchestration in a private synthetic lab. It never invokes systemctl
or Docker. Example on an isolated Linux test machine:

```bash
LAB=$(mktemp -d)
chmod 700 "$LAB"
printf 'NT SYNTHETIC LAB ONLY\n' > "$LAB/.nt-synthetic-lab"
mkdir -p "$LAB/webroot/modules"
mkdir -m 700 "$LAB/state"
python3 tools/nt-frontend-cli.py check --lab-root "$LAB"
python3 tools/nt-frontend-cli.py plan --lab-root "$LAB" --distribution "$DIST" --expected-commit "$SHA"
python3 tools/nt-frontend-cli.py install --lab-root "$LAB" --distribution "$DIST" --expected-commit "$SHA" --synthetic-confirmed
python3 tools/nt-frontend-cli.py verify --lab-root "$LAB"
```

Use status and recover for pending orchestration. Recovery is not a general
rollback of a completed deployment; the standalone offline engine provides
filesystem rollback separately. No production service adapter is exposed.
The lab marker is an operator assertion, not a security sandbox. Never point
it at existing frontend files. This is not a real Zabbix runtime test.
Actual authenticated health, service isolation, SELinux, ownership policy and
native/Docker isolated integration remain release blockers.

## P7.2-A8 — Operator-managed Docker pilot

See [Docker frontend update runbook](docker-frontend-update.md) for the
observed controlled update and its limitations. The synthetic CLI remains
unchanged; the pilot does not remove its production restrictions.
