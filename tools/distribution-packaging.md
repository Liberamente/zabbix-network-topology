# Coordinated candidate packaging (P7.1-B)

The existing candidate-package workflow keeps its original main-only artifact
name and ZIP + .zip.sha256 file contract. It additionally uploads
`<NT_ARTIFACT>-distribution` with six ZIPs, one distribution manifest and
SHA256SUMS. Both copies of the main ZIP are byte-identical.

Each component ZIP has exactly one top-level directory equal to its Zabbix
manifest ID. Widgets have independent versions and depend on the enabled main
module; they are not standalone. The distribution is not an installer and
does not change module registration, dashboards or running systems.

`DISTRIBUTION-MANIFEST.json` schema 1 records the source commit, candidate
status, toolchain, component ID, kind, version, install directory, archive
name, dependency IDs, size and SHA256. SHA256SUMS covers the six archives and
the distribution manifest. Verify the SHA256SUMS from the distribution directory
before extraction. Trust in the checksum list depends on obtaining the
artifact from the intended CI run; checksums alone are not signatures.

The builder extracts only tracked files at the checked-out SHA. Main-module
exclusions retain the existing deployment policy; the five widgets use an
explicit runtime-file allowlist. Archive paths, non-regular entries, manifests,
CRC, required files and checksums are checked. Python normalizes member
ordering, timestamps, modes and ZIP metadata; deflate is fixed at level 9.
Two independently staged builds are compared byte-for-byte in CI. The
reproducibility claim is scoped to the same source commit and compatible
Python/zlib toolchain, which is recorded in the manifest.

Synthetic unit tests: `python3 tests/DistributionPackageTest.py`.
Full packaging (clean, compiled checkout, GitHub Actions environment):
`bash tools/build-candidate-package.sh`.

Installation/upgrade/rollback orchestration, Docker/native discovery and
proxy tools remain separate P7.2 work. Existing release/deployment tooling
is unchanged; never extract the complete distribution into the web root.
