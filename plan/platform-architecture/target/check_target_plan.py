#!/usr/bin/env python3
"""Статический валидатор спецификационной системы plan/platform-architecture/target/ (v2)."""
from __future__ import annotations

import graphlib
import json
import re
import sys
from pathlib import Path
from urllib.parse import unquote

ROOT = Path(__file__).resolve().parent

BANNED_TOKENS = [
    "TODO",
    "TBD",
    "FIXME",
    "Neon",
    "Geleom",
    "AxiomaStudio",
    "Pest arch",
    "deptrac",
    "удалить packman/plugins",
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
    "seams.v2.json",
    "check_target_plan.py",
    "journeys/README.md",
    "golden-vectors/README.md",
}


def fail(errors: list[str], message: str) -> None:
    errors.append(message)


def main() -> int:
    errors: list[str] = []
    manifest_path = ROOT / "seams.v2.json"
    if not manifest_path.is_file():
        print("FAIL: seams.v2.json missing")
        return 1

    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    if manifest.get("format") != "flexcms.target.v2":
        fail(errors, f"Unexpected manifest format: {manifest.get('format')}")

    # 1. Collect expected files and detect orphans/missing
    expected_files: set[str] = set(EXTRA_ALLOWED_FILES)
    expected_files.update(manifest["coreDocs"])
    expected_files.update(manifest["specs"])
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
        fail(errors, f"Orphan files not registered in seams.v2.json: {orphans}")

    # 2. Validate phase DAG (acyclic, single terminal P12, all reachable)
    phases = {p["id"]: p for p in manifest["phases"]}
    if len(phases) != 12:
        fail(errors, f"Expected 12 phases, got {len(phases)}")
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
        if ancestors.get("P12") != set(phases.keys()):
            fail(errors, f"Not all phases reachable from P12: {sorted(set(phases.keys()) - ancestors.get('P12', set()))}")
        referenced_as_dep = {d for dset in deps.values() for d in dset}
        terminals = sorted(set(phases.keys()) - referenced_as_dep)
        if terminals != ["P12"]:
            fail(errors, f"Expected sole terminal phase ['P12'], got {terminals}")

        # Check executionOrder is a valid topological linearization of phases
        exec_order = manifest.get("executionOrder")
        if exec_order is not None:
            if len(exec_order) != len(phases) or set(exec_order) != set(phases.keys()):
                fail(errors, f"executionOrder must list all 12 phases once, got {exec_order}")
            else:
                seen_order: set[str] = set()
                for pid in exec_order:
                    unmet = deps[pid] - seen_order
                    if unmet:
                        fail(errors, f"executionOrder violation: {pid} appears before dependencies {sorted(unmet)}")
                    seen_order.add(pid)

    # Validate operations.vnext.json consistency with seams.v2.json
    ops_name = manifest.get("operationsManifest")
    if ops_name:
        ops_path = ROOT / ops_name
        if not ops_path.is_file():
            fail(errors, f"Missing operationsManifest: {ops_name}")
        else:
            ops = json.loads(ops_path.read_text(encoding="utf-8"))
            if ops.get("executionOrder") != manifest.get("executionOrder"):
                fail(errors, "operations.vnext.json executionOrder does not match seams.v2.json")
            ops_phases = ops.get("phases", {})
            if set(ops_phases.keys()) != set(phases.keys()):
                fail(errors, f"operations.vnext.json phases mismatch: {sorted(ops_phases.keys())}")
            for pid, op in ops_phases.items():
                if pid not in phases:
                    continue
                if op.get("dependsOn") != phases[pid].get("dependsOn"):
                    fail(errors, f"{pid}: dependsOn differs between seams.v2.json and operations.vnext.json")
                if op.get("writeSet") != phases[pid].get("writeSet"):
                    fail(errors, f"{pid}: writeSet differs between seams.v2.json and operations.vnext.json")
                for rel_read in op.get("readMap", []):
                    if not (ROOT / rel_read).is_file():
                        fail(errors, f"{pid}: readMap file missing: {rel_read}")

    # Check phase cross-references exist in manifest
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

    # 3. Validate JSON files
    json_count = 0
    for path in sorted(ROOT.rglob("*.json")):
        try:
            json.loads(path.read_text(encoding="utf-8"))
            json_count += 1
        except json.JSONDecodeError as exc:
            fail(errors, f"Invalid JSON in {path.relative_to(ROOT)}: {exc}")

    # 4. Validate tableOwners against specs/ownership.md
    ownership_text = (ROOT / "specs/ownership.md").read_text(encoding="utf-8")
    table_owners: dict[str, str] = manifest["tableOwners"]
    if not table_owners:
        fail(errors, "tableOwners is empty")
    for tbl, owner in sorted(table_owners.items()):
        if not owner:
            fail(errors, f"Table {tbl} has empty owner")
        if f"`{tbl}`" not in ownership_text:
            fail(errors, f"Table {tbl} in seams.v2.json is missing from specs/ownership.md")

    # 5. Validate all Markdown files (fences, embedded JSON, tables, links, banned tokens, phase headings)
    md_count = 0
    link_count = 0
    for path in sorted(ROOT.rglob("*.md")):
        md_count += 1
        rel = str(path.relative_to(ROOT)).replace("\\", "/")
        body = path.read_text(encoding="utf-8")

        # Banned tokens
        for token in BANNED_TOKENS:
            if token in body:
                fail(errors, f"Banned token {token!r} found in {rel}")

        # Code fence balance
        fences = re.findall(r"^```", body, re.M)
        if len(fences) % 2 != 0:
            fail(errors, f"Unbalanced code fences in {rel}: {len(fences)}")

        # Embedded JSON blocks
        for idx, block in enumerate(re.findall(r"^```json\s*\n(.*?)^```", body, re.M | re.S), 1):
            try:
                json.loads(block)
            except json.JSONDecodeError as exc:
                fail(errors, f"Invalid embedded JSON #{idx} in {rel}: {exc}")

        # Strip fenced code blocks before table & link checks
        stripped = re.sub(r"^```[^\n]*\n.*?^```[ \t]*$", "", body, flags=re.M | re.S)

        # Markdown table column width consistency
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

        # Relative markdown links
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

        # Mandatory 9 headings for phase specs + no silent grep || true in Section 8
        if rel.startswith("phases/P") and rel.endswith(".md"):
            for heading in REQUIRED_PHASE_HEADINGS:
                if heading not in body:
                    fail(errors, f"Missing required heading {heading!r} in {rel}")
            sec8_match = re.search(r"## 8\. Порядок отката и верификация приёмки\n(.*?)(?=\n## 9\.|\Z)", body, re.S)
            if sec8_match and re.search(r"grep[^\n]*\|\|\s*true", sec8_match.group(1)):
                fail(errors, f"Silent 'grep ... || true' found in Section 8 of {rel}")

        # Compact byte cap for generated agent briefs
        if rel.startswith("briefs/P") and rel.endswith(".md"):
            size = len(body.encode("utf-8"))
            if size > 12288:
                fail(errors, f"Brief {rel} exceeds 12288 bytes ({size})")

    if errors:
        print(f"VALIDATION FAILED ({len(errors)} error(s)):")
        for err in errors:
            print(f"  - {err}")
        return 1

    print(
        f"OK: {len(actual_files)} files ({md_count} md, {json_count} json), "
        f"{len(phases)} phases DAG clean, {len(table_owners)} tables verified, "
        f"{link_count} relative links resolved, 0 banned tokens."
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
