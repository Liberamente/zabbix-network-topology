#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Read-only preflight for explicit native or Docker bind-mounted frontend."""
import argparse
import json
import os
import re
import shutil
import sys
from pathlib import Path, PurePosixPath


def require(ok, message):
    if not ok:
        raise ValueError(message)


def docker_mount(data, destination):
    require(isinstance(data, list) and len(data) == 1, "Exactly one inspected container required")
    container = data[0]
    mounts = container.get("Mounts", [])
    dest = PurePosixPath(destination)
    require(dest.is_absolute() and ".." not in dest.parts and dest.name == "modules",
            "Invalid container modules destination")
    matches = [m for m in mounts if m.get("Destination") == str(dest)]
    require(len(matches) == 1, "Explicit modules bind mount required")
    m = matches[0]
    require(m.get("Type") == "bind" and m.get("RW") is True, "Writable bind mount required")
    for other in mounts:
        other_dest = PurePosixPath(other.get("Destination", "/"))
        require(dest not in other_dest.parents, "Nested mount inside modules is unsupported")
    source = Path(m.get("Source", ""))
    require(source.is_absolute(), "Absolute local bind source required")
    return source, container.get("State", {}).get("Running")


def check(modules, webroot, state, version, minimum_bytes):
    require(re.fullmatch(r"7\.(0|4)\.[0-9]+", version) is not None, "Supported test baseline: Zabbix 7.0 or 7.4")
    require(minimum_bytes >= 0, "Invalid free-space threshold")
    for path in (modules, webroot, state):
        require(path.is_dir() and not path.is_symlink(), f"Invalid directory: {path}")
    modules, webroot, state = (p.resolve() for p in (modules, webroot, state))
    require(webroot in modules.parents, "Modules must lie under explicit host webroot boundary")
    require(state != webroot and webroot not in state.parents and state not in webroot.parents,
            "State must be outside webroot")
    require(state.stat().st_uid == os.geteuid() and state.stat().st_mode & 0o077 == 0,
            "State must be private and operator-owned")
    require(modules.stat().st_dev == state.stat().st_dev, "Different filesystems")
    require(os.access(modules, os.W_OK | os.X_OK) and os.access(state, os.W_OK | os.X_OK),
            "Operator cannot write target or state")
    free = shutil.disk_usage(state).free
    require(free >= minimum_bytes, "Insufficient configured free-space threshold")
    return {"modules": str(modules), "webroot": str(webroot), "state": str(state),
            "zabbix_version": version, "free_bytes": free, "required_free_bytes": minimum_bytes,
            "scope": "filesystem-preflight-only"}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--mode", choices=["native", "docker"], required=True)
    parser.add_argument("--modules", type=Path, required=True)
    parser.add_argument("--webroot", type=Path, required=True)
    parser.add_argument("--state", type=Path, required=True)
    parser.add_argument("--zabbix-version", required=True)
    parser.add_argument("--minimum-free-bytes", type=int, required=True)
    parser.add_argument("--docker-inspect", type=Path)
    parser.add_argument("--container-modules", default="/usr/share/zabbix/modules")
    args = parser.parse_args()
    try:
        result = check(args.modules, args.webroot, args.state, args.zabbix_version, args.minimum_free_bytes)
        if args.mode == "docker":
            require(args.docker_inspect is not None, "Docker inspect JSON required")
            source, running = docker_mount(json.loads(args.docker_inspect.read_text()), args.container_modules)
            require(source.resolve() == args.modules.resolve(), "Bind source does not match modules directory")
            result["container_running_reported"] = running
        else:
            require(args.docker_inspect is None, "Docker metadata supplied for native mode")
        result["mode"] = args.mode
        result["runtime_verified"] = False
        print(json.dumps(result, indent=2))
    except (ValueError, OSError, TypeError, KeyError) as exc:
        print(f"PREFLIGHT=FAIL: {exc}", file=sys.stderr)
        return 1
    print("PREFLIGHT=PASS (filesystem only; no deployment authorization)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
