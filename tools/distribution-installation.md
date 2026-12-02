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
