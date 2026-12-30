#!/usr/bin/env python3
"""Multi-repo sequential 14-phase supervisor for FlexCMS + FlexCRM unification (P01-P14).

Supports operations.eco.json `repos` map (one writable repository per phase,
optional read-only sibling repo references), deterministic brief rendering with
absolute paths, append-only flock/fsync state journal, disk pressure checks via
w1.sample, vendorSyncAllowed/vendorDeletions enforcement, and fail-fast acceptance gates.
"""
from __future__ import annotations

import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import subprocess
import sys
import time
from typing import Any

KIT_DIR = Path(__file__).resolve().parent
if str(KIT_DIR) not in sys.path:
    sys.path.insert(0, str(KIT_DIR))

import w1  # noqa: E402

REPO_ROOT = KIT_DIR.parent.parent
TARGET_DIR = REPO_ROOT / "plan" / "ecosystem-unification" / "target"
SEAMS_PATH = TARGET_DIR / "seams.v3.json"
OPS_PATH = TARGET_DIR / "operations.eco.json"
BRIEFS_DIR = TARGET_DIR / "briefs"
ROLES_PATH = KIT_DIR / "roles-eco.md"
QA_WRAPPER = KIT_DIR / "eco-run-qa.sh"
DEFAULT_STATE = Path.home() / ".local" / "state" / "flexcms" / "eco"
KEYS = ("S", "P", "N", "X", "B", "I")
MAX_BRIEF_BYTES = 12288
BASE_HANDOFF_KEYS = frozenset({
    "phase", "repo", "BASE_SHA", "CANDIDATE_SHA", "deferred", "checks", "nextPhaseNotes",
    "qaExitCode", "pgExitCode", "vendorVerifyExitCode", "gateExitCode",
})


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
    require(ops.get("format") == "flexcms.eco.operations.v1", "Unexpected operations format")
    require(ops.get("executionOrder") == seams.get("executionOrder"), "executionOrder mismatch")
    for pid, ph in ops.get("phases", {}).items():
        repo_name = ph.get("repo")
        require(repo_name in ops.get("repos", {}), f"{pid}: unknown repo {repo_name!r}")
        for ro in ph.get("readOnlyRepos", []):
            require(ro in ops["repos"], f"{pid}: unknown readOnlyRepo {ro!r}")
            require(ro != repo_name, f"{pid}: readOnlyRepos must not include writable repo {repo_name!r}")
        extra = ph.get("extraHandoffChecks", {})
        require(bool(extra), f"{pid}: extraHandoffChecks must be non-empty")
        dups = sorted(set(extra.keys()) & BASE_HANDOFF_KEYS)
        require(not dups, f"{pid}: extraHandoffChecks duplicates base handoff key(s): {dups}")
    return seams, ops


def resolve_repo_path(repo_name: str, repo_cfg: dict[str, Any]) -> Path:
    """Resolve repository path via env override (`<REPO>_REPO_PATH`), absolute path, or relative to REPO_ROOT."""
    env_val = os.environ.get(f"{repo_name.upper()}_REPO_PATH", "").strip()
    if env_val:
        return Path(env_val).expanduser().resolve()
    raw = Path(repo_cfg["path"])
    if raw.is_absolute():
        return raw.resolve()
    return (REPO_ROOT / raw).resolve()


def plan_digest(target_dir: Path = TARGET_DIR) -> str:
    """Compute deterministic SHA-256 across all specification and brief files."""
    h = hashlib.sha256()
    files = sorted(
        p for p in target_dir.rglob("*")
        if p.is_file() and "__pycache__" not in p.parts
    )
    for path in files:
        rel = path.relative_to(target_dir).as_posix()
        h.update(rel.encode("utf-8"))
        h.update(b"\0")
        h.update(path.read_bytes())
        h.update(b"\0")
    return h.hexdigest()


def section_text(text: str, heading: str) -> str:
    match = re.search(rf"^## {re.escape(heading)}\s*$", text, re.M)
    require(match is not None, f"Missing section '## {heading}' in roles-eco.md")
    end = re.search(r"^## ", text[match.end() :], re.M)
    return text[match.start() : match.end() + end.start() if end else None].strip()


def _strip_dot_slash(path: str) -> str:
    while path.startswith("./"):
        path = path[2:]
    return path


def _glob_to_regex(pattern: str) -> re.Pattern[str]:
    """Compile a POSIX writeSet glob where `*` never crosses `/` and `**` crosses `/`."""
    pat = _strip_dot_slash(pattern)
    if pat.endswith("/**"):
        prefix = re.escape(pat[:-3])
        return re.compile(rf"^{prefix}(?:/.*)?$")
    parts: list[str] = ["^"]
    i = 0
    n = len(pat)
    while i < n:
        if pat[i : i + 3] == "**/":
            parts.append("(?:.*/)?")
            i += 3
        elif pat[i : i + 2] == "**":
            parts.append(".*")
            i += 2
        elif pat[i] == "*":
            parts.append("[^/]*")
            i += 1
        elif pat[i] == "?":
            parts.append("[^/]")
            i += 1
        else:
            parts.append(re.escape(pat[i]))
            i += 1
    parts.append("$")
    return re.compile("".join(parts))


def match_writeset(rel_path: str, patterns: list[str]) -> bool:
    """Match repository-relative POSIX path against writeSet glob patterns."""
    norm = _strip_dot_slash(PurePosixPath(rel_path).as_posix())
    return any(_glob_to_regex(pat).match(norm) is not None for pat in patterns)


def strict_int_check(value: Any, op: str, expected: Any) -> bool:
    if isinstance(value, bool) != isinstance(expected, bool):
        return False
    if op == "==":
        return value == expected
    if op == "!=":
        return value != expected
    if isinstance(value, bool) or isinstance(expected, bool):
        return False
    if op == "<=":
        return value <= expected
    if op == ">=":
        return value >= expected
    if op == "<":
        return value < expected
    if op == ">":
        return value > expected
    raise ValueError(f"Unsupported operator: {op}")


def render_brief(phase_id: str, ops: dict[str, Any]) -> str:
    ph = ops["phases"][phase_id]
    order = ops["executionOrder"]
    idx = order.index(phase_id) + 1
    repo_name = ph["repo"]
    repo_cfg = ops["repos"][repo_name]
    after = ph["after"] or f"стартовая база {repo_cfg['integrationBranch']}"
    feeds = ph["feeds"] or "финал унификации"
    ro_repos = ", ".join(ph.get("readOnlyRepos", [])) or "нет"
    read_lines = "\n".join(
        f"- `$FLEXCMS_ROOT/plan/ecosystem-unification/target/{p}`" for p in ph["readMap"]
    )
    ws_lines = ", ".join(f"`{p}`" for p in ph["writeSet"])
    cmd_lines = "\n".join(ph["acceptanceCommands"])
    qa_lines = "\n".join(
        f"$QA_WRAPPER --repo {repo_name} {suite}"
        for suite in ph["qaSuites"]
    )
    crit_lines = "\n".join(f"- **{k}:** {ph['criteria'][k]}" for k in KEYS)
    extra_lines = ", ".join(
        f"`{k} {spec['op']} {json.dumps(spec['value'])}`"
        for k, spec in ph["extraHandoffChecks"].items()
    )
    vendor_prefix = repo_cfg["vendorReadOnlyPrefix"]
    vendor_sync = bool(ph.get("vendorSyncAllowed", False))
    vendor_dels = ph.get("vendorDeletions", [])
    if vendor_sync:
        vendor_mode = f"только через `composer vendor:sync` (`vendorSyncAllowed: true`)"
    elif vendor_dels:
        vendor_mode = f"read-only, кроме `D` (удаление) в {', '.join(f'`{d}`' for d in vendor_dels)}"
    else:
        vendor_mode = "СТРОГО read-only (0 ручных правок)"
    artifacts = ", ".join(f"`{a}`" for a in ph.get("artifacts", [])) or "нет"
    body = f"""# {phase_id} ({idx}/{len(order)}) · {ph['title']}

**Волна:** {ph['wave']} · **Репо (запись):** `{repo_name}` · **Read-only репо:** `{ro_repos}`
**После:** {after} · **Передать:** {feeds} · **Артефакты:** {artifacts}
**Полная спецификация:** `$FLEXCMS_ROOT/plan/ecosystem-unification/target/phases/{phase_id}.md`
**Ветка интеграции:** `{repo_cfg['integrationBranch']}` · **Коммит:** `{ph['commitPrefix']}...`
**Режим `{vendor_prefix}`:** {vendor_mode}

## Read Map (читать ТОЛЬКО эти файлы + реальный код)

{read_lines}
- `$FLEXCMS_ROOT/plan/ecosystem-unification/target/phases/{phase_id}.md`

## Разрешённый writeSet ({repo_name})

{ws_lines}

## Критерии S P N X B I

{crit_lines}

## Команды приёмки (fail-fast)

```bash
{cmd_lines}
{qa_lines}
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
    require(len(order) == len(seams["phases"]), "executionOrder length mismatch")
    require(ROLES_PATH.is_file(), f"Missing {ROLES_PATH}")
    roles_text = ROLES_PATH.read_text(encoding="utf-8")
    for role in ("executor", "repair", "diagnose", "review", "lean"):
        section_text(roles_text, role)

    if render:
        BRIEFS_DIR.mkdir(parents=True, exist_ok=True)
    changed: list[str] = []
    for pid in order:
        ph = ops["phases"][pid]
        require(ph["repo"] in ops["repos"], f"{pid}: unknown repo {ph['repo']}")
        text = render_brief(pid, ops)
        out = BRIEFS_DIR / f"{pid}.md"
        if render:
            if not out.is_file() or out.read_text(encoding="utf-8") != text:
                out.write_text(text, encoding="utf-8")
                changed.append(str(out.relative_to(REPO_ROOT)))
        else:
            require(out.is_file(), f"Missing brief {out}; run eco.py render")
            require(out.read_text(encoding="utf-8") == text, f"Stale brief {out}; run eco.py render")
    return changed


def build_prompt(phase_id: str, role: str) -> str:
    _, ops = load_specs()
    require(phase_id in ops["phases"], f"Unknown phase {phase_id}")
    roles_text = ROLES_PATH.read_text(encoding="utf-8")
    role_block = section_text(roles_text, role)
    lean_block = section_text(roles_text, "lean")
    brief_path = BRIEFS_DIR / f"{phase_id}.md"
    require(brief_path.is_file(), f"Missing brief {brief_path}; run eco.py render")
    brief = brief_path.read_text(encoding="utf-8")
    combined = f"{role_block}\n\n{lean_block}\n\n{brief}"
    return combined.replace("$FLEXCMS_ROOT", str(REPO_ROOT)).replace("$QA_WRAPPER", str(QA_WRAPPER))


class EcoQueue:
    """Append-only event log state machine for P01..P14."""

    def __init__(self, ops: dict[str, Any]) -> None:
        self.ops = ops
        self.order: list[str] = list(ops["executionOrder"])
        self.phases: dict[str, dict[str, Any]] = {
            pid: {
                "repo": ops["phases"][pid]["repo"],
                "stage": "pending",
                "attempts": 0,
                "base": None,
                "candidate": None,
                "handoff": None,
                "handoffSha256": None,
                "nextPhaseNotes": "",
                "lastError": "",
            }
            for pid in self.order
        }
        self.complete = False
        self.events = 0

    def apply(self, ev: dict[str, Any]) -> None:
        kind = ev.get("event")
        pid = ev.get("phase")
        if kind == "complete":
            self.complete = True
            self.events += 1
            return
        if kind == "plan_repin":
            self.events += 1
            return
        require(pid in self.phases, f"Unknown phase in event: {pid}")
        st = self.phases[pid]
        if kind == "start":
            st["stage"] = "running"
            st["attempts"] += 1
            st["base"] = ev.get("base")
        elif kind == "repair":
            st["stage"] = "running"
            st["attempts"] += 1
            st["lastError"] = ev.get("note", "")
        elif kind == "resume":
            st["stage"] = "running"
            st["attempts"] += 1
            if not st["base"] and ev.get("base"):
                st["base"] = ev["base"]
            if "note" in ev:
                st["lastError"] = ev["note"]
        elif kind == "reopen":
            st["stage"] = "pending"
            st["attempts"] = 0
            st["candidate"] = None
            st["handoff"] = None
            st["handoffSha256"] = None
            if ev.get("base"):
                st["base"] = ev["base"]
            st["lastError"] = ev.get("reason", "")
            self.complete = False
        elif kind == "gate_fail":
            st["stage"] = "failed"
            st["lastError"] = ev.get("error", "")
        elif kind == "gate_pass":
            st["stage"] = "gated"
            st["candidate"] = ev.get("candidate")
            st["handoff"] = ev.get("handoff")
            st["handoffSha256"] = ev.get("handoffSha256")
            st["nextPhaseNotes"] = ev.get("nextPhaseNotes", "")
            st["lastError"] = ""
        elif kind == "diagnose":
            st["lastError"] = ev.get("summary", st["lastError"])
        elif kind == "pause":
            st["stage"] = "paused"
            st["lastError"] = ev.get("reason", st["lastError"])
        elif kind == "finish":
            st["stage"] = "done"
        else:
            raise ValueError(f"Unknown event kind: {kind}")
        self.events += 1

    @classmethod
    def load(cls, state: Path, ops: dict[str, Any]) -> "EcoQueue":
        q = cls(ops)
        journal = state / "events.jsonl"
        if journal.is_file():
            for line in journal.read_text(encoding="utf-8").splitlines():
                if line.strip():
                    q.apply(json.loads(line))
        return q

    def next_phase(self) -> str | None:
        for pid in self.order:
            if self.phases[pid]["stage"] != "done":
                return pid
        return None


def init_state(state: Path) -> None:
    resolved = state.resolve()
    require(not str(resolved).startswith(str(REPO_ROOT.resolve()) + os.sep), "State dir must be outside git repo")
    resolved.mkdir(parents=True, exist_ok=True)
    os.chmod(resolved, 0o700)
    (resolved / "runs").mkdir(exist_ok=True)
    (resolved / "artifacts").mkdir(exist_ok=True)
    journal = resolved / "events.jsonl"
    if not journal.exists():
        journal.write_text("", encoding="utf-8")
    volumes = resolved / "volumes.json"
    if not volumes.exists():
        volumes.write_text(
            json.dumps(
                [
                    {"path": str(REPO_ROOT), "reserve": 4, "files": 20000},
                    {"path": "/tmp", "reserve": 2, "files": 10000},
                ],
                indent=2,
            )
            + "\n",
            encoding="utf-8",
        )


def append_event(state: Path, ev: dict[str, Any]) -> None:
    lock_path = state / "events.lock"
    journal = state / "events.jsonl"
    payload = dict(ev)
    payload.setdefault("ts", int(time.time()))
    with open(lock_path, "a+", encoding="utf-8") as lf:
        fcntl.flock(lf.fileno(), fcntl.LOCK_EX)
        with open(journal, "a", encoding="utf-8") as jf:
            jf.write(json.dumps(payload, ensure_ascii=False, sort_keys=True) + "\n")
            jf.flush()
            os.fsync(jf.fileno())


def _git(tree: Path, *args: str) -> subprocess.CompletedProcess[str]:
    return subprocess.run(["git", "-C", str(tree), *args], text=True, capture_output=True)


def parse_name_status_z(raw: str) -> list[tuple[str, str]]:
    """Parse `git diff --no-renames --name-status -z` output into `(status, path)` pairs."""
    tokens = [tok for tok in raw.split("\0") if tok != ""]
    pairs: list[tuple[str, str]] = []
    i = 0
    while i < len(tokens):
        status = tokens[i]
        i += 1
        code = status[0] if status else ""
        if code in ("R", "C") and i + 1 < len(tokens):
            pairs.append((code, tokens[i]))
            pairs.append((code, tokens[i + 1]))
            i += 2
        elif i < len(tokens):
            pairs.append((code, tokens[i]))
            i += 1
    return pairs


def _check_vendor_entry(
    status: str,
    path: str,
    vendor_prefix: str,
    vendor_sync_allowed: bool,
    vendor_deletions: list[str],
) -> str | None:
    if not vendor_prefix or not path.startswith(vendor_prefix):
        return None
    if vendor_sync_allowed:
        return None
    if status == "D" and any(path.startswith(d) for d in vendor_deletions):
        return None
    return f"Read-only vendor modified ({vendor_prefix}, status={status}): {path}"


def _run_acceptance_cmd(
    label: str,
    cmd: list[str] | str,
    tree: Path,
    timeout_seconds: int,
    shell: bool = False,
    extra_env: dict[str, str] | None = None,
) -> str | None:
    env = dict(os.environ)
    env["FLEXCMS_ROOT"] = str(REPO_ROOT)
    env["QA_WRAPPER"] = str(QA_WRAPPER)
    if extra_env:
        env.update(extra_env)
    try:
        proc = subprocess.run(
            ["bash", "-euo", "pipefail", "-c", cmd] if shell else cmd,
            cwd=str(tree),
            env=env,
            text=True,
            capture_output=True,
            timeout=timeout_seconds,
        )
    except subprocess.TimeoutExpired:
        return f"{label} timed out after {timeout_seconds}s"
    if proc.returncode != 0:
        detail = (proc.stderr or proc.stdout).strip()
        return f"{label} failed ({proc.returncode}): {detail}"
    return None


def run_gate(
    state: Path,
    phase_id: str,
    tree: Path,
    base_sha: str,
    handoff_path: Path,
    ops: dict[str, Any],
    run_acceptance: bool = False,
    extra_env: dict[str, str] | None = None,
) -> dict[str, Any]:
    errors: list[str] = []
    ph = ops["phases"][phase_id]
    repo_name = ph["repo"]
    repo_cfg = ops["repos"][repo_name]
    vendor_prefix = repo_cfg["vendorReadOnlyPrefix"]
    vendor_sync_allowed = bool(ph.get("vendorSyncAllowed", False))
    vendor_deletions = list(ph.get("vendorDeletions", []))
    qa_timeout = int(ops.get("qaTimeoutSeconds", 3600))

    head_res = _git(tree, "rev-parse", "HEAD")
    candidate = head_res.stdout.strip() if head_res.returncode == 0 else ""
    if not candidate or candidate == base_sha:
        errors.append("CANDIDATE_SHA must exist and differ from BASE_SHA")
    else:
        anc = _git(tree, "merge-base", "--is-ancestor", base_sha, candidate)
        if anc.returncode != 0:
            errors.append(f"BASE_SHA {base_sha[:12]} is not an ancestor of {candidate[:12]}")

    dirty = _git(tree, "status", "--porcelain")
    if dirty.returncode != 0 or dirty.stdout.strip():
        errors.append("Working tree is not clean (git status --porcelain non-empty)")

    diff_res = _git(tree, "diff", "--no-renames", "--name-status", "-z", f"{base_sha}..{candidate}")
    entries = parse_name_status_z(diff_res.stdout) if diff_res.returncode == 0 else []
    changed = [path for _, path in entries]
    if not entries:
        errors.append("Empty diff between BASE_SHA and CANDIDATE_SHA")
    else:
        for status, path in entries:
            if not match_writeset(path, ph["writeSet"]):
                errors.append(f"Out-of-writeSet file changed in {repo_name} (status={status}): {path}")
            vendor_err = _check_vendor_entry(status, path, vendor_prefix, vendor_sync_allowed, vendor_deletions)
            if vendor_err is not None:
                errors.append(vendor_err)

    handoff_sha = ""
    next_notes = ""
    if not handoff_path.is_file():
        errors.append(f"Missing handoff file: {handoff_path}")
    else:
        resolved_handoff = handoff_path.resolve()
        resolved_state = state.resolve()
        if not str(resolved_handoff).startswith(str(resolved_state) + os.sep):
            errors.append("handoff.json must reside inside state dir (outside git repo)")
        raw = handoff_path.read_bytes()
        handoff_sha = sha256_bytes(raw)
        try:
            data = json.loads(raw.decode("utf-8"), object_pairs_hook=unique_pairs)
        except Exception as exc:
            errors.append(f"Invalid handoff.json: {exc}")
            data = {}
        if data:
            if data.get("phase") != phase_id:
                errors.append(f"handoff phase mismatch: {data.get('phase')!r} != {phase_id!r}")
            if data.get("repo") != repo_name:
                errors.append(f"handoff repo mismatch: {data.get('repo')!r} != {repo_name!r}")
            if data.get("BASE_SHA") != base_sha:
                errors.append("handoff BASE_SHA mismatch")
            if data.get("CANDIDATE_SHA") != candidate:
                errors.append("handoff CANDIDATE_SHA mismatch")
            if data.get("deferred") != []:
                errors.append("handoff deferred must be []")
            checks = data.get("checks")
            if not isinstance(checks, dict):
                errors.append("handoff checks must be an object")
            else:
                for k in KEYS:
                    val = checks.get(k)
                    if not isinstance(val, str) or not val.strip():
                        errors.append(f"handoff checks.{k} must be a non-empty string")
            notes = data.get("nextPhaseNotes", "")
            if not isinstance(notes, str) or len(notes) > 500:
                errors.append("handoff nextPhaseNotes must be a string <= 500 chars")
            else:
                next_notes = notes
            if repo_name == "flexcms":
                for code_key in ("qaExitCode", "pgExitCode", "vendorVerifyExitCode"):
                    val = data.get(code_key)
                    if isinstance(val, bool) or val != 0:
                        errors.append(f"handoff {code_key} must be strict int 0 (got {val!r})")
            else:
                val = data.get("gateExitCode")
                if isinstance(val, bool) or val != 0:
                    errors.append(f"handoff gateExitCode must be strict int 0 (got {val!r})")
            for key, spec in ph.get("extraHandoffChecks", {}).items():
                if key not in data:
                    errors.append(f"handoff missing extra check field: {key}")
                elif not strict_int_check(data[key], spec["op"], spec["value"]):
                    errors.append(f"handoff {key}={data[key]!r} failed {spec['op']} {spec['value']!r}")

    if not errors and run_acceptance:
        merged_env: dict[str, str] = {}
        repo_env = repo_cfg.get("env", {})
        if isinstance(repo_env, dict):
            merged_env.update({str(k): str(v) for k, v in repo_env.items()})
        if extra_env:
            merged_env.update({str(k): str(v) for k, v in extra_env.items()})
        for cmd in ph.get("acceptanceCommands", []):
            err = _run_acceptance_cmd(
                f"Acceptance command [{cmd}]",
                cmd,
                tree,
                timeout_seconds=qa_timeout,
                shell=True,
                extra_env=merged_env,
            )
            if err is not None:
                errors.append(err)
        suites = list(ph.get("qaSuites", []))
        if repo_name == "flexcms" and "vendor-verify" not in suites:
            suites.insert(0, "vendor-verify")
        for suite in suites:
            err = _run_acceptance_cmd(
                f"QA suite ({repo_name}:{suite})",
                [str(QA_WRAPPER), "--repo", repo_name, suite],
                tree,
                timeout_seconds=qa_timeout,
                shell=False,
                extra_env=merged_env,
            )
            if err is not None:
                errors.append(err)

    return {
        "ok": len(errors) == 0,
        "phase": phase_id,
        "repo": repo_name,
        "base": base_sha,
        "candidate": candidate,
        "changedFiles": changed,
        "handoff": str(handoff_path),
        "handoffSha256": handoff_sha,
        "nextPhaseNotes": next_notes,
        "errors": errors,
    }


def preflight(state: Path | None = None) -> dict[str, Any]:
    _, ops = load_specs()
    verify_or_render(render=False)
    validator = TARGET_DIR / "check_target_plan.py"
    val_proc = subprocess.run([sys.executable, str(validator)], text=True, capture_output=True)
    require(val_proc.returncode == 0, f"check_target_plan.py failed:\n{val_proc.stdout}\n{val_proc.stderr}")

    repo_checks: dict[str, bool] = {}
    docker_images: dict[str, bool] = {}
    for rname, rcfg in ops["repos"].items():
        rpath = resolve_repo_path(rname, rcfg)
        repo_checks[rname] = rpath.is_dir() and (rpath / ".git").exists()
        img = rcfg.get("dockerImage")
        if img:
            try:
                insp = subprocess.run(["docker", "image", "inspect", img], capture_output=True, text=True, timeout=15)
                docker_images[img] = insp.returncode == 0
            except (OSError, subprocess.TimeoutExpired):
                docker_images[img] = False

    disk_mode = "UNKNOWN"
    if state is not None and (state / "volumes.json").is_file():
        snap = w1.sample(state)
        disk_mode = snap.get("mode", "UNKNOWN")

    qa_exec = os.access(QA_WRAPPER, os.X_OK)
    return {
        "ok": all(repo_checks.values()) and qa_exec,
        "repos": repo_checks,
        "dockerImages": docker_images,
        "diskMode": disk_mode,
        "planDigest": plan_digest(),
        "validator": val_proc.stdout.strip(),
        "qaWrapperExecutable": qa_exec,
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Multi-repo FlexCMS + FlexCRM supervisor (P01-P14)")
    sub = parser.add_subparsers(dest="cmd", required=True)

    sub.add_parser("check")
    sub.add_parser("render")
    p_prompt = sub.add_parser("prompt")
    p_prompt.add_argument("phase")
    p_prompt.add_argument("role", choices=("executor", "repair", "diagnose", "review", "lean"))

    p_pre = sub.add_parser("preflight")
    p_pre.add_argument("--state", default=str(DEFAULT_STATE))

    p_init = sub.add_parser("init")
    p_init.add_argument("state", nargs="?", default=str(DEFAULT_STATE))

    p_stat = sub.add_parser("status")
    p_stat.add_argument("state", nargs="?", default=str(DEFAULT_STATE))

    p_next = sub.add_parser("next")
    p_next.add_argument("state", nargs="?", default=str(DEFAULT_STATE))

    p_rec = sub.add_parser("record")
    p_rec.add_argument("state")
    p_rec.add_argument("event_json")

    p_gate = sub.add_parser("gate")
    p_gate.add_argument("state")
    p_gate.add_argument("phase")
    p_gate.add_argument("tree")
    p_gate.add_argument("base_sha")
    p_gate.add_argument("handoff")
    p_gate.add_argument("--run-acceptance", action="store_true")

    args = parser.parse_args(argv)
    if args.cmd == "check":
        verify_or_render(render=False)
        print("OK: eco specs, roles, and 14 briefs in sync.")
        return 0
    if args.cmd == "render":
        changed = verify_or_render(render=True)
        print(f"OK: rendered {len(changed)} changed brief(s).")
        return 0
    if args.cmd == "prompt":
        print(build_prompt(args.phase, args.role))
        return 0
    if args.cmd == "preflight":
        report = preflight(Path(args.state))
        print(json.dumps(report, ensure_ascii=False, indent=2))
        return 0 if report["ok"] else 1
    if args.cmd == "init":
        init_state(Path(args.state))
        print(f"OK: initialized {args.state}")
        return 0
    if args.cmd == "status":
        _, ops = load_specs()
        q = EcoQueue.load(Path(args.state), ops)
        print(json.dumps({"complete": q.complete, "events": q.events, "phases": q.phases}, ensure_ascii=False, indent=2))
        return 0
    if args.cmd == "next":
        _, ops = load_specs()
        q = EcoQueue.load(Path(args.state), ops)
        nxt = q.next_phase()
        print(nxt or "COMPLETE")
        return 0
    if args.cmd == "record":
        ev = load_json(Path(args.event_json))
        append_event(Path(args.state), ev)
        print("OK: event recorded")
        return 0
    if args.cmd == "gate":
        _, ops = load_specs()
        res = run_gate(
            Path(args.state),
            args.phase,
            Path(args.tree),
            args.base_sha,
            Path(args.handoff),
            ops,
            run_acceptance=args.run_acceptance,
        )
        print(json.dumps(res, ensure_ascii=False, indent=2))
        return 0 if res["ok"] else 1
    return 1


if __name__ == "__main__":
    sys.exit(main())
