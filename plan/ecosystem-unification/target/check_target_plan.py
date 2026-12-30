#!/usr/bin/env python3
"""Статический валидатор спецификационной системы plan/ecosystem-unification/target/ (v3.1)."""
from __future__ import annotations

import graphlib
import json
import re
import sys
from pathlib import Path
from typing import Any
from urllib.parse import unquote

ROOT = Path(__file__).resolve().parent

BANNED_TOKENS = [
    "TODO",
    "TBD",
    "FIXME",
    "XXX",
    "PLACEHOLDER",
    "AxiomaStudio",
    "Pest arch",
    "vlt_tombstones",
    "core/ai-tools",
    "core/panel/",
    "core/schedule/",
]

REQUIRED_PHASE_HEADINGS = [
    "## 1. Цель фазы, волна и зависимости",
    "## 2. Строгий writeSet и границы (In Scope / Out of Scope)",
    "## 3. Входы, выходы и гарантия нулевого разлома билда",
    "## 4. Спецификации, контракты и маршруты приёмки",
    "## 5. Точный инвентарь изменений и маппинг файлов",
    "## 6. Пошаговый план реализации и инварианты",
    "## 7. Матрица регрессии и отрицательные тесты",
    "## 8. Порядок отката и верификация приёмки",
    "## 9. Definition of Done",
]

EXTRA_ALLOWED_FILES = {
    "seams.v3.json",
    "check_target_plan.py",
    "journeys/README.md",
    "golden-vectors/README.md",
}

BASE_HANDOFF_KEYS = {
    "phase", "repo", "BASE_SHA", "CANDIDATE_SHA", "deferred", "checks", "nextPhaseNotes",
    "qaExitCode", "pgExitCode", "vendorVerifyExitCode", "gateExitCode",
}

EXPECTED_PHASE_COUNT = 14
TERMINAL_PHASE = "P14"
MAX_BRIEF_BYTES = 12288


def unique_pairs(pairs: list[tuple[str, Any]]) -> dict[str, Any]:
    out: dict[str, Any] = {}
    for k, v in pairs:
        if k in out:
            raise ValueError(f"Duplicate JSON key: {k}")
        out[k] = v
    return out


def load_json_strict(path: Path) -> dict[str, Any]:
    return json.loads(path.read_text(encoding="utf-8"), object_pairs_hook=unique_pairs)


def fail(errors: list[str], message: str) -> None:
    errors.append(message)


def main() -> int:
    errors: list[str] = []
    manifest_path = ROOT / "seams.v3.json"
    if not manifest_path.is_file():
        print("FAIL: seams.v3.json missing")
        return 1

    manifest = load_json_strict(manifest_path)
    if manifest.get("format") != "flexcms.ecosystem.target.v3":
        fail(errors, f"Unexpected manifest format: {manifest.get('format')}")

    expected_files: set[str] = set(EXTRA_ALLOWED_FILES)
    expected_files.update(manifest["coreDocs"])
    expected_files.update(manifest["specs"])
    expected_files.update(manifest.get("examples", []))
    expected_files.update(manifest["goldenVectors"])
    if "operationsManifest" in manifest:
        expected_files.add(manifest["operationsManifest"])
    expected_files.update(manifest.get("briefs", []))
    for section in ("adrs", "upstreamRequests", "contracts", "journeys", "phases"):
        for item in manifest[section]:
            expected_files.add(item["file"])

    for rel in sorted(expected_files):
        if not (ROOT / rel).is_file():
            fail(errors, f"Missing expected file: {rel}")

    actual_files = {
        str(p.relative_to(ROOT)).replace("\\", "/")
        for p in ROOT.rglob("*")
        if p.is_file() and "__pycache__" not in p.parts
    }
    orphans = sorted(actual_files - expected_files)
    if orphans:
        fail(errors, f"Orphan files not registered in seams.v3.json: {orphans}")

    phases = {p["id"]: p for p in manifest["phases"]}
    if len(phases) != EXPECTED_PHASE_COUNT:
        fail(errors, f"Expected {EXPECTED_PHASE_COUNT} phases, got {len(phases)}")
    deps = {pid: set(p["dependsOn"]) for pid, p in phases.items()}
    for pid, dset in deps.items():
        if not dset <= phases.keys():
            fail(errors, f"Phase {pid} depends on unknown phase(s): {sorted(dset - phases.keys())}")
    try:
        order = list(graphlib.TopologicalSorter(deps).static_order())
    except graphlib.CycleError as exc:
        fail(errors, f"Phase DAG has cycle: {exc}")
        order = []
    if order:
        ancestors: dict[str, set[str]] = {}
        for pid in order:
            ancestors[pid] = {pid}.union(*(ancestors[d] for d in deps[pid]))
        if ancestors.get(TERMINAL_PHASE) != set(phases.keys()):
            fail(errors, f"Not all phases reachable from {TERMINAL_PHASE}: {sorted(set(phases.keys()) - ancestors.get(TERMINAL_PHASE, set()))}")
        referenced_as_dep = {d for dset in deps.values() for d in dset}
        terminals = sorted(set(phases.keys()) - referenced_as_dep)
        if terminals != [TERMINAL_PHASE]:
            fail(errors, f"Expected sole terminal phase [{TERMINAL_PHASE!r}], got {terminals}")

        exec_order = manifest.get("executionOrder")
        if exec_order is not None:
            if len(exec_order) != len(phases) or set(exec_order) != set(phases.keys()):
                fail(errors, f"executionOrder must list all {EXPECTED_PHASE_COUNT} phases once")
            else:
                seen_order: set[str] = set()
                for pid in exec_order:
                    unmet = deps[pid] - seen_order
                    if unmet:
                        fail(errors, f"executionOrder violation: {pid} before {sorted(unmet)}")
                    seen_order.add(pid)

    ops_phases: dict[str, Any] = {}
    ops_name = manifest.get("operationsManifest")
    if ops_name:
        ops_path = ROOT / ops_name
        if not ops_path.is_file():
            fail(errors, f"Missing operationsManifest: {ops_name}")
        else:
            ops = load_json_strict(ops_path)
            if ops.get("format") != "flexcms.eco.operations.v1":
                fail(errors, f"Unexpected operations format: {ops.get('format')}")
            repos = ops.get("repos", {})
            if not repos:
                fail(errors, "operations.eco.json must declare non-empty repos map")
            if ops.get("executionOrder") != manifest.get("executionOrder"):
                fail(errors, "operations.eco.json executionOrder does not match seams.v3.json")
            ops_phases = ops.get("phases", {})
            if set(ops_phases.keys()) != set(phases.keys()):
                fail(errors, f"operations.eco.json phases mismatch: {sorted(ops_phases.keys())}")
            for pid, op in ops_phases.items():
                if pid not in phases:
                    continue
                op_repo = op.get("repo")
                if op_repo not in repos:
                    fail(errors, f"{pid}: unknown repo {op_repo!r}")
                if op_repo != phases[pid].get("repo"):
                    fail(errors, f"{pid}: repo differs between seams.v3.json and operations.eco.json")
                for ro in op.get("readOnlyRepos", []):
                    if ro not in repos:
                        fail(errors, f"{pid}: unknown readOnlyRepo {ro!r}")
                    if ro == op_repo:
                        fail(errors, f"{pid}: readOnlyRepos must not include writable repo {op_repo!r}")
                if op.get("dependsOn") != phases[pid].get("dependsOn"):
                    fail(errors, f"{pid}: dependsOn differs between seams and ops")
                if op.get("writeSet") != phases[pid].get("writeSet"):
                    fail(errors, f"{pid}: writeSet differs between seams and ops")
                vendor_prefix = repos.get(op_repo, {}).get("vendorReadOnlyPrefix", "")
                vendor_sync = bool(op.get("vendorSyncAllowed", False))
                vendor_del = list(op.get("vendorDeletions", []))
                if vendor_prefix:
                    for ws in op.get("writeSet", []):
                        if ws.startswith(vendor_prefix) and not vendor_sync:
                            if not any(ws.startswith(d) or d.startswith(ws.rstrip("*/")) for d in vendor_del):
                                fail(errors, f"{pid}: writeSet {ws!r} overlaps vendorReadOnlyPrefix {vendor_prefix!r} without vendorDeletions/vendorSyncAllowed")
                extra_checks = op.get("extraHandoffChecks", {})
                if not extra_checks:
                    fail(errors, f"{pid}: extraHandoffChecks must be non-empty")
                for key in extra_checks:
                    if key in BASE_HANDOFF_KEYS:
                        fail(errors, f"{pid}: extraHandoffChecks duplicates base handoff key {key!r}")
                for rel_read in op.get("readMap", []):
                    if not (ROOT / rel_read).is_file():
                        fail(errors, f"{pid}: readMap file missing: {rel_read}")
                for cmd in op.get("acceptanceCommands", []):
                    if re.search(r"grep[^\n]*\|\|\s*true", cmd):
                        fail(errors, f"{pid}: silent 'grep ... || true' in acceptanceCommands: {cmd}")
                    if re.search(r"grep[^\n]*;\s*test\s+\$\?\s+-eq\s+1", cmd):
                        fail(errors, f"{pid}: pipefail-broken 'grep ... ; test $? -eq 1' in acceptanceCommands (use '! git grep'): {cmd}")

    contract_ids = {c["id"] for c in manifest["contracts"]}
    journey_ids = {j["id"] for j in manifest["journeys"]}
    ur_ids = {u["id"] for u in manifest["upstreamRequests"]}
    for pid, p in phases.items():
        for cid in p["contracts"]:
            if cid not in contract_ids:
                fail(errors, f"Phase {pid} references unknown contract {cid}")
        for jid in p["journeys"]:
            if jid not in journey_ids:
                fail(errors, f"Phase {pid} references unknown journey {jid}")
        for uid in p["upstreamRefs"]:
            if uid not in ur_ids:
                fail(errors, f"Phase {pid} references unknown upstream request {uid}")

    json_count = 0
    for path in sorted(ROOT.rglob("*.json")):
        try:
            load_json_strict(path)
            json_count += 1
        except (json.JSONDecodeError, ValueError) as exc:
            fail(errors, f"Invalid JSON in {path.relative_to(ROOT)}: {exc}")

    ownership_text = (ROOT / "specs/ownership.md").read_text(encoding="utf-8")
    table_owners: dict[str, str] = manifest["tableOwners"]
    if not table_owners:
        fail(errors, "tableOwners is empty")
    for tbl, owner in sorted(table_owners.items()):
        if not owner:
            fail(errors, f"Table {tbl} has empty owner")
        if f"`{tbl}`" not in ownership_text:
            fail(errors, f"Table {tbl} in seams.v3.json is missing from specs/ownership.md")

    md_count = 0
    link_count = 0
    for path in sorted(ROOT.rglob("*.md")):
        md_count += 1
        rel = str(path.relative_to(ROOT)).replace("\\", "/")
        body = path.read_text(encoding="utf-8")

        for token in BANNED_TOKENS:
            if token in body:
                fail(errors, f"Banned token {token!r} found in {rel}")

        fences = re.findall(r"^```", body, re.M)
        if len(fences) % 2 != 0:
            fail(errors, f"Unbalanced code fences in {rel}: {len(fences)}")

        for idx, block in enumerate(re.findall(r"^```json\s*\n(.*?)^```", body, re.M | re.S), 1):
            try:
                json.loads(block, object_pairs_hook=unique_pairs)
            except (json.JSONDecodeError, ValueError) as exc:
                fail(errors, f"Invalid embedded JSON #{idx} in {rel}: {exc}")

        stripped = re.sub(r"^```[^\n]*\n.*?^```[ \t]*$", "", body, flags=re.M | re.S)

        width: int | None = None
        for lineno, line in enumerate(stripped.splitlines(), 1):
            if not line.startswith("|"):
                width = None
                continue
            cols = len(re.findall(r"(?<!\\)\|", line))
            if width is None:
                width = cols
            elif cols != width or not line.endswith("|"):
                fail(errors, f"Malformed table in {rel}:{lineno} (expected {width} pipes, got {cols})")

        for url in re.findall(r"\[[^\]\n]+\]\(([^)\n]+)\)", stripped):
            if url.startswith(("http://", "https://", "mailto:", "file://")):
                continue
            base, _, _anchor = unquote(url).partition("#")
            if not base:
                continue
            dest = (path.parent / base).resolve()
            if not dest.is_file():
                fail(errors, f"Broken link in {rel}: {url} -> {dest}")
            link_count += 1

        if rel.startswith("phases/P") and rel.endswith(".md"):
            pid = Path(rel).stem
            for heading in REQUIRED_PHASE_HEADINGS:
                if heading not in body:
                    fail(errors, f"Missing required heading {heading!r} in {rel}")
            sec8_match = re.search(r"## 8\. Порядок отката и верификация приёмки\n(.*?)(?=\n## 9\.|\Z)", body, re.S)
            if sec8_match:
                sec8 = sec8_match.group(1)
                if re.search(r"grep[^\n]*\|\|\s*true", sec8):
                    fail(errors, f"Silent 'grep ... || true' found in Section 8 of {rel}")
                if re.search(r"grep[^\n]*;\s*test\s+\$\?\s+-eq\s+1", sec8):
                    fail(errors, f"Pipefail-broken 'grep ... ; test $? -eq 1' found in Section 8 of {rel} (use '! git grep')")
                if pid in ops_phases:
                    for cmd in ops_phases[pid].get("acceptanceCommands", []):
                        if cmd not in sec8:
                            fail(errors, f"{pid}: acceptanceCommand missing from Section 8 of {rel}: {cmd}")

        if rel.startswith("briefs/P") and rel.endswith(".md"):
            size = len(body.encode("utf-8"))
            if size > MAX_BRIEF_BYTES:
                fail(errors, f"Brief {rel} exceeds {MAX_BRIEF_BYTES} bytes ({size})")

    if errors:
        print(f"VALIDATION FAILED ({len(errors)} error(s)):")
        for err in errors:
            print(f"  - {err}")
        return 1

    print(
        f"OK: {len(actual_files)} files ({md_count} md, {json_count} json), "
        f"{len(phases)} phases DAG clean (multi-repo v3.1), {len(table_owners)} tables verified, "
        f"{link_count} relative links resolved, 0 banned tokens."
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
