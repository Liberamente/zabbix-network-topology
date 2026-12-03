# Operator-managed Docker frontend update (P7.2-A8)

## Scope and evidence

A controlled update of an existing Zabbix 7.0.32 Ubuntu Docker frontend on
Linux with Python 3.9.25 succeeded using the offline transaction engine and
external operator-managed stop/start. The six component archives were installed
together, the transaction was committed, filesystem verification succeeded,
and the frontend returned healthy. The monitoring server was not restarted.
The operator confirmed Zabbix operation. The runtime bundle was unchanged.
This is evidence for that configuration, not certification of the universal
installer, authenticated per-module functionality, native systemd, SELinux,
or a production rollback. No SQL commands or module registration changes were
part of the update. The normal application may write to its database.
No private deployment identifiers or topology data belong in this runbook.

## Prerequisites

* Obtain an explicitly authorized maintenance window and a verified recent
  database backup; do not restore the database as part of file rollback.
* Authenticate the candidate artifact source, exact successful CI run and
  source SHA. Compare the candidate and reviewed integration commit.
* Compare old/new runtime code, module identities, manifest versions and
  compatibility; do not assume future candidates are migration-free.
* Use a dedicated local frontend with an exact writable bind mount of its
  modules directory. Check all consumers of the bind source, including other
  containers, aliases, host services and orchestrators. No concurrent writers.
* Establish an independent private backup of the six existing components,
  including metadata, and verify archive and inventory checksums.
* Keep distribution, backup and private state outside all served webroots;
  state and modules must be on the same filesystem. Require adequate space.
* Verify target ownership, modes and applicable ACLs. This observed pilot
  had SELinux disabled; enforcing systems require a separate validated policy.
* Require a healthy frontend, known full container ID and known local daemon.
  Pin those identities and recheck before each service operation.
* Ensure the repository is clean and pinned to the reviewed SHA. Run all
  distribution and frontend tests with PYTHONDONTWRITEBYTECODE=1.
* Arrange independent console access and recovery if SSH is interrupted.
  Never run the synthetic CLI against production.

## Procedure

Use the following command forms with operator-verified absolute paths and
full commit values. These are individual steps, not an unattended script.
Stop on every failed prerequisite. Before stopping the frontend, verify the
backup again, run the distribution validator and Docker preflight using actual
inspect metadata, and generate a plan with the six selected components.

```bash
export PYTHONDONTWRITEBYTECODE=1
python3 tools/nt-distribution-validate.py --distribution "$DIST" --expected-commit "$SHA"
python3 tools/nt-frontend-transaction.py plan --modules "$MODULES" --webroot "$WEBROOT" --state "$STATE" --distribution "$DIST" --expected-commit "$SHA" --widgets all --update-plan
```

Record the pre-operation journal and require unmanaged state for this first
pilot procedure. Do not reuse it for a subsequent update without a reviewed
journal lifecycle policy. Acquire exclusive operational access covering all
service and filesystem operations. Verify the pinned container and mount,
stop only the frontend, and verify it is stopped and no other reader/writer
can access the target. Leave the monitoring server and database running.

```bash
python3 tools/nt-frontend-transaction.py update --modules "$MODULES" --webroot "$WEBROOT" --state "$STATE" --distribution "$DIST" --expected-commit "$SHA" --widgets all --offline-confirmed
python3 tools/nt-frontend-transaction.py verify --modules "$MODULES" --webroot "$WEBROOT" --state "$STATE"
```

Verify metadata before restarting the same frontend container. Check actual
running and health status with a bounded timeout. Verify filesystem again,
compare build identity and component versions, check other modules remain
present, check server uptime and filtered frontend logs. Perform authenticated
functional checks including group/proxy scope, topology, port inventory and
widgets. Preserve evidence privately; a health check alone is not functional
certification. Do not rewrite candidate build-info into a release attestation.

## Recovery

If an error occurs after stopping the frontend, do not blindly restart or
repeat the update. Verify isolation and inspect the filesystem journal. Only
roll back the transaction created by this operation. If it is applying,
committed or rolling_back, and identity matches, use the engine rollback
with --offline-confirmed; then verify the restored inventory against the
independent pre-operation backup. If unmanaged, verify the original inventory
without invoking rollback. If already rolled_back, verify the restored state.
If journal, isolation, identity or inventory cannot be verified, stop and
escalate to manual recovery using the independent backup. Never overwrite
unrelated modules. Restart only after verification and check frontend health.
Preserve journal, backups and logs. No database restoration or migration is
part of this procedure.

The observed pilot used explicit Bash error checks rather than shell errexit.
It did not exercise a production rollback or interruption of the host.
The standalone engine lock does not protect the entire external stop/start
window against noncooperating operators. The persistent orchestration library
and service adapters require further real integration and metadata testing.
