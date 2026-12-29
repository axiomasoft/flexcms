#!/usr/bin/env python3
"""Sequential 12-phase supervisor for FlexCMS vNext (P01-P12).

Manages briefs, preflight checks, append-only state journal, disk pressure
(reusing w1.sample), and deterministic automated acceptance gates.
"""
from __future__ import annotations

import argparse
import fcntl
import fnmatch
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess
import sys
import time
from typing import Any

# Ensure local imports work when invoked as `python3 plan/supervisor-kit/vnext.py`
KIT_DIR = Path(__file__).resolve().parent
if str(KIT_DIR) not in sys.path:
    sys.path.insert(0, str(KIT_DIR))

import w1  # noqa: E402

REPO_ROOT = KIT_DIR.parent.parent
TARGET_DIR = REPO_ROOT / "plan" / "platform-architecture" / "target"
SEAMS_PATH = TARGET_DIR / "seams.v2.json"
OPS_PATH = TARGET_DIR / "operations.vnext.json"
BRIEFS_DIR = TARGET_DIR / "briefs"
ROLES_PATH = KIT_DIR / "roles-vnext.md"
QA_WRAPPER = KIT_DIR / "vnext-run-qa.sh"
DEFAULT_STATE = Path.home() / ".local" / "state" / "flexcms" / "vnext"
KEYS = ("S", "P", "N", "X", "B", "I")
MAX_BRIEF_BYTES = 12288


def require(condition: bool, message: str) -> None:
    if not condition:
        raise ValueError(message)


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def unique_pairs(pairs: list[tuple[str, Any]]) -> dict[str, Any]:
    result: dict[str, Any] = {}
    for key, value in pairs:
        require(key not in result, f"Duplicate JSON key: {key}")
        result[key] = value
    return result


def load_json(path: Path) -> dict[str, Any]:
    return json.loads(path.read_text(encoding="utf-8"), object_pairs_hook=unique_pairs)


def load_specs() -> tuple[dict[str, Any], dict[str, Any]]:
    seams = load_json(SEAMS_PATH)
    ops = load_json(OPS_PATH)
    require(ops.get("format") == "flexcms.vnext.operations.v1", "Unexpected operations format")
    require(ops.get("executionOrder") == seams.get("executionOrder"), "executionOrder mismatch")
    return seams, ops


def section_text(text: str, heading: str) -> str:
    match = re.search(rf"^## {re.escape(heading)}\s*$", text, re.M)
    require(match is not None, f"Missing section '## {heading}' in roles-vnext.md")
    end = re.search(r"^## ", text[match.end() :], re.M)
    return text[match.start() : match.end() + end.start() if end else None].strip()


def match_writeset(rel_path: str, patterns: list[str]) -> bool:
    """Match repository-relative POSIX path against writeSet glob patterns."""
    norm = PurePosixPath(rel_path).as_posix().lstrip("./")
    for pat in patterns:
        pat_norm = pat.lstrip("./")
        if pat_norm.endswith("/**"):
            prefix = pat_norm[:-3]
            if norm == prefix or norm.startswith(prefix + "/"):
                return True
        elif pat_norm.endswith("/*"):
            prefix = pat_norm[:-2]
            if norm.startswith(prefix + "/") and "/" not in norm[len(prefix) + 1 :]:
                return True
        elif fnmatch.fnmatchcase(norm, pat_norm):
            return True
    return False


def render_brief(phase_id: str, ops: dict[str, Any]) -> str:
    ph = ops["phases"][phase_id]
    order = ops["executionOrder"]
    idx = order.index(phase_id) + 1
    after = ph["after"] or "стартовая база vnext/architecture-v2"
    feeds = ph["feeds"] or "финал релиза"
    read_lines = "\n".join(
        f"- `plan/platform-architecture/target/{p}`" for p in ph["readMap"]
    )
    ws_lines = ", ".join(f"`{p}`" for p in ph["writeSet"])
    cmd_lines = "\n".join(ph["acceptanceCommands"])
    crit_lines = "\n".join(f"- **{k}:** {ph['criteria'][k]}" for k in KEYS)
    extra_lines = ", ".join(
        f"`{k} {spec['op']} {json.dumps(spec['value'])}`"
        for k, spec in ph["extraHandoffChecks"].items()
    )
    vendor_rule = (
        "ТОЛЬКО перенос 1-в-1 из `extra/corex/extra/vendors/` без изменения байтов"
        if ph["vendorReadOnlyMode"] == "move-only"
        else "СТРОГО read-only (0 изменённых файлов в `extra/vendors/`)"
    )
    body = f"""# {phase_id} ({idx}/12) · {ph['title']}

**Волна:** {ph['wave']} · **После:** {after} · **Передать:** {feeds}
**Полная спецификация:** `plan/platform-architecture/target/phases/{phase_id}.md`
**Ветка интеграции:** `{ops['integrationBranch']}` · **Коммит:** `{ph['commitPrefix']}...`
**Режим `extra/vendors/`:** {vendor_rule}

## Read Map (читать ТОЛЬКО эти файлы + реальный код)

{read_lines}
- `plan/platform-architecture/target/phases/{phase_id}.md`

## Разрешённый writeSet

{ws_lines}

## Критерии S P N X B I

{crit_lines}

## Команды приёмки (fail-fast)

```bash
{cmd_lines}
plan/supervisor-kit/vnext-run-qa.sh vendor-verify
plan/supervisor-kit/vnext-run-qa.sh qa
plan/supervisor-kit/vnext-run-qa.sh pg
```

## Дополнительные поля handoff.json

{extra_lines}
"""
    raw = body.encode("utf-8")
    require(len(raw) <= MAX_BRIEF_BYTES, f"Brief {phase_id} exceeds {MAX_BRIEF_BYTES} bytes ({len(raw)})")
    return body


def verify_or_render(render: bool = False) -> list[str]:
    seams, ops = load_specs()
    order = ops["executionOrder"]
    require(len(order) == 12, f"Expected 12 phases in executionOrder, got {len(order)}")
    require(ROLES_PATH.is_file(), f"Missing {ROLES_PATH}")
    roles_text = ROLES_PATH.read_text(encoding="utf-8")
    for role in ("executor", "repair", "diagnose", "review", "lean"):
        section_text(roles_text, role)

    sizes: list[int] = []
    out: list[str] = []
    BRIEFS_DIR.mkdir(parents=True, exist_ok=True)
    for pid in order:
        body = render_brief(pid, ops)
        path = BRIEFS_DIR / f"{pid}.md"
        if render:
            if not path.exists() or path.read_text(encoding="utf-8") != body:
                path.write_text(body, encoding="utf-8")
        else:
            require(path.is_file(), f"Missing brief {path}; run `vnext.py render`")
            require(path.read_text(encoding="utf-8") == body, f"Stale brief {path}; run `vnext.py render`")
        sizes.append(len(body.encode("utf-8")))
        out.append(pid)

    expected = {f"{pid}.md" for pid in order}
    actual = {p.name for p in BRIEFS_DIR.glob("*.md")}
    require(actual == expected, f"Unexpected briefs in {BRIEFS_DIR}: {sorted(actual ^ expected)}")
    require(seams.get("briefs") == [f"briefs/{pid}.md" for pid in order], "seams.v2.json briefs list mismatch")
    print(f"vNext OK: {len(out)} phases, briefs {min(sizes)}..{max(sizes)} bytes, executionOrder={order[0]}..{order[-1]}")
    return out


def brief_digest(phase_id: str, ops: dict[str, Any]) -> str:
    body = render_brief(phase_id, ops)
    path = BRIEFS_DIR / f"{phase_id}.md"
    require(path.is_file() and path.read_text(encoding="utf-8") == body, f"Brief {phase_id} missing/stale")
    return sha256_bytes(body.encode("utf-8"))


def build_prompt(phase_id: str, role: str, ops: dict[str, Any]) -> str:
    roles_text = ROLES_PATH.read_text(encoding="utf-8")
    rule = section_text(roles_text, role).split("\n", 1)[1].strip()
    lean = section_text(roles_text, "lean").split("\n", 1)[1].strip()
    digest = brief_digest(phase_id, ops)
    if role in ("executor", "repair", "review"):
        content = render_brief(phase_id, ops)
        return f"vNext · {phase_id} · {role} · SHA-256 {digest}\n\n{rule}\n\n{lean}\n\n{content}"
    return f"vNext · {phase_id} · {role} · SHA-256 {digest}\n\n{rule}\n\nФаза: {phase_id} · {ops['phases'][phase_id]['title']}"


def init_state(state: Path) -> Path:
    resolved = state.expanduser().resolve()
    require(REPO_ROOT not in (resolved, *resolved.parents), "State directory must be outside Git repository")
    resolved.mkdir(parents=True, exist_ok=True, mode=0o700)
    os.chmod(resolved, 0o700)
    vols = resolved / "volumes.json"
    if not vols.exists():
        vols.write_text(
            json.dumps(
                [
                    {"path": "/tmp", "reserve": 2, "files": 10000},
                    {"path": str(REPO_ROOT), "reserve": 4, "files": 25000},
                ],
                indent=2,
            )
            + "\n",
            encoding="utf-8",
        )
    events = resolved / "events.jsonl"
    if not events.exists():
        events.write_text("", encoding="utf-8")
    (resolved / "runs").mkdir(exist_ok=True, mode=0o700)
    return resolved


def validate_state(state: Path) -> Path:
    resolved = state.expanduser().resolve(strict=True)
    require(resolved.is_dir(), f"State dir missing: {resolved}")
    require(REPO_ROOT not in (resolved, *resolved.parents), "State dir must be outside Git repo")
    require((resolved.stat().st_mode & 0o077) == 0, f"State dir must have mode 0700: {resolved}")
    return resolved


class VNextQueue:
    """Strictly sequential 12-phase state machine."""

    def __init__(self, ops: dict[str, Any]) -> None:
        self.ops = ops
        self.order: list[str] = list(ops["executionOrder"])
        self.rows: dict[str, dict[str, Any]] = {}
        self.finished: list[str] = []
        self.integration_branch: str = ops["integrationBranch"]
        self.complete: bool = False
        self.now: int = 0

    def next_phase(self) -> str | None:
        for pid in self.order:
            if self.rows.get(pid, {}).get("stage") != "done":
                return pid
        return None

    def active_phase(self) -> str | None:
        for pid in self.order:
            stage = self.rows.get(pid, {}).get("stage")
            if stage in ("active", "repair", "gate_failed", "paused"):
                return pid
        return None

    def apply(self, event: dict[str, Any]) -> None:
        kind = event["kind"]
        at = int(event["at"])
        require(at >= self.now, "Event timestamp moved backwards")
        self.now = at

        if kind == "complete":
            require(set(self.finished) == set(self.order), "Cannot complete before all 12 phases finish")
            self.complete = True
            return

        pid = event["phase"]
        require(pid in self.ops["phases"], f"Unknown phase: {pid}")
        nxt = self.next_phase()

        if kind == "start":
            require(self.active_phase() is None, f"Another phase is not finished: {self.active_phase()}")
            require(pid == nxt, f"Sequential violation: expected {nxt}, got {pid}")
            base = event["base"]
            require(bool(re.fullmatch(r"[0-9a-f]{40}", base)), "Invalid base SHA")
            self.rows[pid] = {
                "phase": pid,
                "stage": "active",
                "base": base,
                "attempt": 1,
                "candidate": None,
                "handoff": None,
                "handoffSha256": None,
                "nextPhaseNotes": "",
                "errors": [],
                "startedAt": at,
                "updatedAt": at,
            }
            return

        require(pid in self.rows, f"Phase {pid} has not started")
        row = self.rows[pid]
        stage = row["stage"]

        if kind == "progress":
            require(stage in ("active", "repair"), f"Invalid progress from {stage}")
            row["updatedAt"] = at
        elif kind == "gate_fail":
            require(stage in ("active", "repair"), f"Invalid gate_fail from {stage}")
            row["stage"] = "gate_failed"
            row["candidate"] = event.get("candidate")
            row["errors"] = list(event.get("errors", []))
            row["updatedAt"] = at
        elif kind == "repair":
            require(stage == "gate_failed", f"Invalid repair from {stage}")
            row["stage"] = "repair"
            row["attempt"] = int(row["attempt"]) + 1
            row["updatedAt"] = at
        elif kind == "diagnose":
            row["diagnosis"] = event.get("summary", "")
            row["updatedAt"] = at
        elif kind == "pause":
            require(stage in ("active", "repair", "gate_failed"), f"Invalid pause from {stage}")
            row["stage"] = "paused"
            row["reason"] = event.get("reason", "")
            row["updatedAt"] = at
        elif kind == "resume":
            require(stage == "paused", f"Invalid resume from {stage}")
            row["stage"] = "repair"
            row["attempt"] = int(row["attempt"]) + 1
            row["updatedAt"] = at
        elif kind == "gate_pass":
            require(stage in ("active", "repair"), f"Invalid gate_pass from {stage}")
            cand = event["candidate"]
            require(bool(re.fullmatch(r"[0-9a-f]{40}", cand)), "Invalid candidate SHA")
            row["stage"] = "approved"
            row["candidate"] = cand
            row["handoff"] = event.get("handoff")
            row["handoffSha256"] = event.get("handoffSha256")
            row["nextPhaseNotes"] = event.get("nextPhaseNotes", "")
            row["errors"] = []
            row["updatedAt"] = at
        elif kind == "finish":
            require(stage == "approved", f"Invalid finish from {stage}; gate_pass required first")
            integ = event["integration"]
            require(bool(re.fullmatch(r"[0-9a-f]{40}", integ)), "Invalid integration SHA")
            row["stage"] = "done"
            row["integration"] = integ
            row["finishedAt"] = at
            row["updatedAt"] = at
            if pid not in self.finished:
                self.finished.append(pid)
        else:
            raise ValueError(f"Unknown event kind: {kind}")

    def report(self, mode: str | None = None) -> dict[str, Any]:
        nxt = self.next_phase()
        active = self.active_phase()
        eligible = [nxt] if (nxt and active is None and mode in (None, "OK", "SERIAL")) else []
        alerts: list[str] = []
        for pid, row in self.rows.items():
            if row["stage"] == "paused":
                alerts.append(f"{pid} PAUSED: {row.get('reason', '')}")
            elif row["stage"] == "gate_failed":
                alerts.append(f"{pid} GATE_FAILED: {len(row.get('errors', []))} error(s)")
        return {
            "integrationBranch": self.integration_branch,
            "finished": list(self.finished),
            "finishedCount": len(self.finished),
            "totalPhases": len(self.order),
            "activePhase": active,
            "nextPhase": nxt,
            "eligible": eligible,
            "complete": self.complete or len(self.finished) == len(self.order),
            "alerts": alerts,
            "rows": {
                pid: {
                    k: r.get(k)
                    for k in ("stage", "attempt", "base", "candidate", "integration", "handoff", "nextPhaseNotes")
                }
                for pid, r in self.rows.items()
            },
        }


def replay_state(state: Path, ops: dict[str, Any]) -> VNextQueue:
    q = VNextQueue(ops)
    events_file = state / "events.jsonl"
    if events_file.exists():
        for lineno, line in enumerate(events_file.read_text(encoding="utf-8").splitlines(), 1):
            if not line.strip():
                continue
            try:
                q.apply(json.loads(line))
            except (KeyError, ValueError, TypeError) as exc:
                raise ValueError(f"Corrupt event line {lineno}: {exc}") from exc
    return q


def record_event(state: Path, event: dict[str, Any], ops: dict[str, Any]) -> dict[str, Any]:
    with (state / "queue.lock").open("a", encoding="utf-8") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        q = replay_state(state, ops)
        ev = dict(event)
        ev.setdefault("at", int(time.time()))
        q.apply(ev)
        events_file = state / "events.jsonl"
        with events_file.open("a", encoding="utf-8") as fh:
            fh.write(json.dumps(ev, ensure_ascii=False) + "\n")
            fh.flush()
            os.fsync(fh.fileno())
        return q.report()


def compare_op(actual: Any, op: str, expected: Any) -> bool:
    if op == "==":
        if isinstance(expected, bool):
            return isinstance(actual, bool) and actual is expected
        if isinstance(expected, (int, float)) and isinstance(actual, bool):
            return False
        return bool(actual == expected)
    if isinstance(actual, bool) or not isinstance(actual, (int, float)):
        return False
    if op == "<=":
        return actual <= expected
    if op == ">=":
        return actual >= expected
    if op == "<":
        return actual < expected
    if op == ">":
        return actual > expected
    return False


def validate_handoff(
    handoff_path: Path,
    state: Path,
    phase_id: str,
    base_sha: str,
    candidate_sha: str,
    ops: dict[str, Any],
) -> tuple[list[str], str | None, str]:
    errors: list[str] = []
    if not handoff_path.is_file():
        return [f"Missing handoff.json: {handoff_path}"], None, ""
    resolved = handoff_path.resolve()
    if state.resolve() not in resolved.parents:
        errors.append(f"handoff.json must reside inside state dir {state}: {resolved}")
    raw = resolved.read_bytes()
    if not raw.strip():
        return errors + ["handoff.json is empty"], None, ""
    digest = sha256_bytes(raw)
    try:
        data = json.loads(raw.decode("utf-8"), object_pairs_hook=unique_pairs)
    except (json.JSONDecodeError, ValueError) as exc:
        return errors + [f"Invalid handoff.json: {exc}"], digest, ""

    if data.get("BASE_SHA") != base_sha:
        errors.append(f"handoff BASE_SHA mismatch: expected {base_sha}, got {data.get('BASE_SHA')}")
    if data.get("CANDIDATE_SHA") != candidate_sha:
        errors.append(f"handoff CANDIDATE_SHA mismatch: expected {candidate_sha}, got {data.get('CANDIDATE_SHA')}")
    if data.get("phase") not in (None, phase_id):
        errors.append(f"handoff phase mismatch: expected {phase_id}, got {data.get('phase')}")
    for code_field in ("qaExitCode", "pgExitCode", "vendorVerifyExitCode"):
        val = data.get(code_field)
        if isinstance(val, bool) or val != 0:
            errors.append(f"handoff {code_field} must be integer 0, got {val!r}")
    if data.get("deferred") != []:
        errors.append(f"handoff deferred must be empty list [], got {data.get('deferred')!r}")

    checks = data.get("checks")
    if not isinstance(checks, dict):
        errors.append("handoff checks must be an object with keys S,P,N,X,B,I")
    else:
        for key in KEYS:
            val = checks.get(key)
            if not isinstance(val, str) or not val.strip():
                errors.append(f"handoff checks.{key} must be a non-empty string")

    for field, rule in ops["phases"][phase_id].get("extraHandoffChecks", {}).items():
        if field not in data:
            errors.append(f"handoff missing required phase field '{field}'")
            continue
        if not compare_op(data[field], rule["op"], rule["value"]):
            errors.append(
                f"handoff field '{field}'={data[field]!r} failed check {rule['op']} {rule['value']!r}"
            )

    notes = data.get("nextPhaseNotes", "")
    if not isinstance(notes, str):
        errors.append("handoff nextPhaseNotes must be a string")
        notes = ""
    elif len(notes) > 500:
        errors.append(f"handoff nextPhaseNotes exceeds 500 chars ({len(notes)})")
    return errors, digest, notes


def git_out(tree: Path, *args: str) -> str:
    return subprocess.check_output(["git", "-C", str(tree), *args], text=True).strip()


def run_gate(
    state: Path,
    phase_id: str,
    tree: Path,
    ops: dict[str, Any],
    base_override: str | None = None,
    handoff_override: Path | None = None,
    run_acceptance: bool = False,
) -> dict[str, Any]:
    errors: list[str] = []
    ph = ops["phases"][phase_id]
    tree = tree.resolve(strict=True)
    q = replay_state(state, ops)
    row = q.rows.get(phase_id, {})
    base_sha = base_override or row.get("base")
    if not base_sha or not re.fullmatch(r"[0-9a-f]{40}", base_sha):
        return {"passed": False, "phase": phase_id, "errors": [f"Missing/invalid BASE_SHA for {phase_id}"]}

    candidate_sha = git_out(tree, "rev-parse", "HEAD")
    if candidate_sha == base_sha:
        errors.append(f"No new commit: CANDIDATE_SHA == BASE_SHA ({base_sha[:12]})")
    rc = subprocess.call(["git", "-C", str(tree), "merge-base", "--is-ancestor", base_sha, candidate_sha])
    if rc != 0:
        errors.append(f"BASE_SHA {base_sha[:12]} is not an ancestor of HEAD {candidate_sha[:12]}")

    dirty = git_out(tree, "status", "--porcelain")
    if dirty:
        errors.append(f"Worktree is dirty:\n{dirty[:400]}")

    changed_raw = git_out(tree, "diff", "--name-only", f"{base_sha}..{candidate_sha}")
    changed_files = [line for line in changed_raw.splitlines() if line.strip()]
    if not changed_files:
        errors.append("Empty diff between BASE_SHA and CANDIDATE_SHA")

    for rel in changed_files:
        if not match_writeset(rel, ph["writeSet"]):
            errors.append(f"Out-of-scope file changed: {rel}")
        if ph["vendorReadOnlyMode"] == "strict-readonly" and rel.startswith("extra/vendors/"):
            errors.append(f"Read-only violation in extra/vendors/: {rel}")
        if ph["vendorReadOnlyMode"] == "move-only" and (
            rel.startswith("extra/vendors/commerz/") or rel.startswith("extra/vendors/themeply/")
        ):
            errors.append(f"Unexpected modification to existing vendor: {rel}")

    handoff_path = handoff_override
    if handoff_path is None and row.get("handoff"):
        handoff_path = Path(row["handoff"])
    handoff_sha: str | None = None
    notes = ""
    if handoff_path is not None:
        h_errors, handoff_sha, notes = validate_handoff(
            handoff_path, state, phase_id, base_sha, candidate_sha, ops
        )
        errors.extend(h_errors)
    else:
        errors.append("Missing --handoff path")

    acceptance_results: list[dict[str, Any]] = []
    if run_acceptance and not errors:
        cmds = list(ph["acceptanceCommands"]) + [f"{QA_WRAPPER} vendor-verify"]
        for cmd in cmds:
            proc = subprocess.run(
                ["bash", "-euo", "pipefail", "-c", cmd],
                cwd=tree,
                capture_output=True,
                text=True,
                timeout=600,
            )
            acceptance_results.append(
                {
                    "command": cmd,
                    "exitCode": proc.returncode,
                    "tail": (proc.stdout + proc.stderr)[-400:].strip(),
                }
            )
            if proc.returncode != 0:
                errors.append(
                    f"Acceptance command failed (exit {proc.returncode}): {cmd}\n"
                    f"{(proc.stdout + proc.stderr)[-300:].strip()}"
                )

    return {
        "passed": len(errors) == 0,
        "phase": phase_id,
        "base": base_sha,
        "candidate": candidate_sha,
        "changedFilesCount": len(changed_files),
        "changedFiles": changed_files,
        "handoff": str(handoff_path) if handoff_path else None,
        "handoffSha256": handoff_sha,
        "nextPhaseNotes": notes,
        "acceptance": acceptance_results,
        "errors": errors,
    }


def cmd_preflight() -> int:
    verify_or_render(render=False)
    check_script = TARGET_DIR / "check_target_plan.py"
    proc = subprocess.run([sys.executable, "-B", str(check_script)], capture_output=True, text=True)
    require(proc.returncode == 0, f"check_target_plan.py failed:\n{proc.stdout}{proc.stderr}")
    mode, volumes = w1.sample(None)
    tools = {name: shutil.which(name) for name in ("git", "docker", "python3", "codex", "agy")}
    images: dict[str, bool] = {}
    for img in ("flexcms-t01:p1", "postgres:17-alpine"):
        images[img] = subprocess.call(
            ["docker", "image", "inspect", img],
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        ) == 0
    report = {
        "mode": mode,
        "volumes": volumes,
        "tools": tools,
        "dockerImages": images,
        "targetPlanCheck": proc.stdout.strip(),
    }
    print(json.dumps(report, ensure_ascii=False, indent=2))
    ok = (
        mode in ("OK", "SERIAL")
        and all(tools[t] for t in ("git", "docker", "python3"))
        and all(images.values())
    )
    return 0 if ok else 1


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="action", required=True)
    sub.add_parser("check")
    sub.add_parser("render")
    sub.add_parser("preflight")

    p_init = sub.add_parser("init")
    p_init.add_argument("state", nargs="?", type=Path, default=DEFAULT_STATE)

    p_brief = sub.add_parser("brief")
    p_brief.add_argument("phase")

    p_prompt = sub.add_parser("prompt")
    p_prompt.add_argument("phase")
    p_prompt.add_argument("role", choices=("executor", "repair", "diagnose", "review", "lean"))

    p_status = sub.add_parser("status")
    p_status.add_argument("state", nargs="?", type=Path, default=DEFAULT_STATE)
    p_status.add_argument("--compact", action="store_true")

    p_next = sub.add_parser("next")
    p_next.add_argument("state", nargs="?", type=Path, default=DEFAULT_STATE)

    p_record = sub.add_parser("record")
    p_record.add_argument("state", type=Path)
    p_record.add_argument("event", type=Path)

    p_gate = sub.add_parser("gate")
    p_gate.add_argument("state", type=Path)
    p_gate.add_argument("phase")
    p_gate.add_argument("--tree", required=True, type=Path)
    p_gate.add_argument("--base", default=None)
    p_gate.add_argument("--handoff", type=Path, default=None)
    p_gate.add_argument("--run-acceptance", action="store_true")

    args = parser.parse_args(argv)
    if args.action in ("check", "render"):
        verify_or_render(render=(args.action == "render"))
        return 0
    if args.action == "preflight":
        return cmd_preflight()
    _, ops = load_specs()
    if args.action == "init":
        path = init_state(args.state)
        print(json.dumps({"state": str(path), "initialized": True}))
        return 0
    if args.action == "brief":
        require(args.phase in ops["phases"], f"Unknown phase {args.phase}")
        print(render_brief(args.phase, ops), end="")
        return 0
    if args.action == "prompt":
        require(args.phase in ops["phases"], f"Unknown phase {args.phase}")
        print(build_prompt(args.phase, args.role, ops))
        return 0
    if args.action == "status":
        state = validate_state(args.state)
        mode, volumes = w1.sample(state)
        q = replay_state(state, ops)
        rep = q.report(mode=mode)
        rep["mode"] = mode
        if not args.compact:
            rep["volumes"] = volumes
        print(json.dumps(rep, ensure_ascii=False, indent=2 if not args.compact else None))
        return 0
    if args.action == "next":
        state = validate_state(args.state)
        q = replay_state(state, ops)
        print(json.dumps({"nextPhase": q.next_phase(), "activePhase": q.active_phase()}))
        return 0
    if args.action == "record":
        state = validate_state(args.state)
        ev = load_json(args.event)
        rep = record_event(state, ev, ops)
        print(json.dumps(rep, ensure_ascii=False))
        return 0
    if args.action == "gate":
        state = validate_state(args.state)
        require(args.phase in ops["phases"], f"Unknown phase {args.phase}")
        res = run_gate(
            state=state,
            phase_id=args.phase,
            tree=args.tree,
            ops=ops,
            base_override=args.base,
            handoff_override=args.handoff,
            run_acceptance=args.run_acceptance,
        )
        print(json.dumps(res, ensure_ascii=False, indent=2))
        return 0 if res["passed"] else 1
    return 2


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (KeyError, ValueError, TypeError, OSError, subprocess.CalledProcessError) as exc:
        sys.exit(f"VNEXT STOP · {exc}")
