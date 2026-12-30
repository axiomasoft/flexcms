#!/usr/bin/env python3
"""Isolated single-agent launcher for multi-repo FlexCMS + FlexCRM phases (eco)."""
from __future__ import annotations

import fcntl
import json
import os
from pathlib import Path
import re
import signal
import subprocess
import sys
import time
from typing import Any

KIT_DIR = Path(__file__).resolve().parent
if str(KIT_DIR) not in sys.path:
    sys.path.insert(0, str(KIT_DIR))

import eco  # noqa: E402

FORBIDDEN_PROMPT_TERMS = ("orchestrator", "gemini-helium", "gemini-4-neon", "gemini-pro-orchestrator")
MAX_NOTE_BYTES = 16384
MAX_PREV_NOTES_BYTES = 2048
MAX_AGY_ARG_BYTES = 110_000
REVIEW_JSON_SCHEMA = json.dumps(
    {
        "type": "object",
        "required": ["verdict", "summary", "findings"],
        "properties": {
            "verdict": {"enum": ["pass", "changes"]},
            "summary": {"type": "string"},
            "findings": {"type": "array"},
        },
    },
    ensure_ascii=False,
    separators=(",", ":"),
)


def compact(obj: Any) -> str:
    return json.dumps(obj, ensure_ascii=False, separators=(",", ":"))


def _truncate_utf8(text: str, max_bytes: int) -> str:
    raw = text.encode("utf-8")
    if len(raw) <= max_bytes:
        return text
    marker = b"\n...[truncated]"
    budget = max(0, max_bytes - len(marker))
    clipped = raw[:budget].decode("utf-8", errors="ignore")
    return clipped + marker.decode("utf-8")


def compose_prompt(
    phase_id: str,
    role: str,
    base_sha: str,
    handoff_path: Path,
    ops: dict[str, Any],
    prev_notes: str = "",
    note_text: str = "",
    read_only_paths: dict[str, Path] | None = None,
    artifacts_dir: Path | None = None,
) -> str:
    ph = ops["phases"][phase_id]
    repo_name = ph["repo"]
    repo_cfg = ops["repos"][repo_name]
    ro_entries = []
    for r in ph.get("readOnlyRepos", []):
        p = read_only_paths[r] if read_only_paths and r in read_only_paths else eco.resolve_repo_path(r, ops["repos"][r])
        ro_entries.append(f"{r}={p}")
    ro_repos = ", ".join(ro_entries) or "none"
    base_prompt = eco.build_prompt(phase_id, role)
    header_lines = [
        "---",
        f"PHASE: {phase_id}",
        f"ROLE: {role}",
        f"REPO: {repo_name}",
        f"READ_ONLY_REPOS: {ro_repos}",
        f"BASE_SHA: {base_sha}",
        f"HANDOFF_PATH: {handoff_path}",
        f"FLEXCMS_ROOT: {eco.REPO_ROOT}",
        f"QA_WRAPPER: {eco.QA_WRAPPER}",
        f"COMMIT_PREFIX: {ph['commitPrefix']}",
        f"INTEGRATION_BRANCH: {repo_cfg['integrationBranch']}",
    ]
    if artifacts_dir is not None:
        header_lines.append(f"ARTIFACTS_DIR: {artifacts_dir}")
    header_lines.append("---")
    parts = [base_prompt, "\n".join(header_lines)]
    if prev_notes.strip():
        parts.append(f"## Previous Phase Notes\n\n{_truncate_utf8(prev_notes.strip(), MAX_PREV_NOTES_BYTES)}")
    if note_text.strip():
        parts.append(f"## GATE ERRORS / REPAIR NOTE\n\n{_truncate_utf8(note_text.strip(), MAX_NOTE_BYTES)}")
    full = "\n\n".join(parts).replace("$FLEXCMS_ROOT", str(eco.REPO_ROOT)).replace("$QA_WRAPPER", str(eco.QA_WRAPPER))
    lower = full.lower()
    for term in FORBIDDEN_PROMPT_TERMS:
        if re.search(re.escape(term), lower):
            raise ValueError(f"Prompt hygiene violation: forbidden meta term {term!r} leaked into prompt")
    return full


def build_cli_command(
    engine: str,
    model: str,
    effort: str,
    role: str,
    tree: Path,
    prompt_text: str,
    orchestrator: dict[str, str] | None = None,
    add_dirs: list[Path] | None = None,
    json_schema: str | None = None,
) -> list[str]:
    if engine == "codex":
        sandbox = "danger-full-access" if role in ("executor", "repair") else "read-only"
        return [
            "codex",
            "exec",
            "-m",
            model,
            "-c",
            f"model_reasoning_effort={effort}",
            "-c",
            'approval_policy="never"',
            "-s",
            sandbox,
            "-C",
            str(tree),
            "-",
        ]
    if engine == "agy":
        prompt_bytes = len(prompt_text.encode("utf-8"))
        if prompt_bytes > MAX_AGY_ARG_BYTES:
            raise ValueError(f"agy prompt exceeds safe argv budget ({prompt_bytes} > {MAX_AGY_ARG_BYTES} bytes)")
        is_writer = role in ("executor", "repair")
        mode = "auto" if is_writer else "plan"
        cmd = [
            "agy",
            "--model",
            model,
            "--mode",
            mode,
            "--effort",
            effort,
            "--disable-slash-commands",
        ]
        if is_writer:
            cmd.append("--dangerously-skip-permissions")
        else:
            cmd.extend(["--sandbox", "--dangerously-skip-permissions"])
        seen_dirs: set[str] = set()
        for d in add_dirs or []:
            ds = str(d)
            if ds not in seen_dirs:
                seen_dirs.add(ds)
                cmd.extend(["--add-dir", ds])
        if orchestrator and model.startswith("gemini-pro-orchestrator"):
            cmd.extend(["--settings", compact({"orchestrator": orchestrator})])
        if role == "review" and json_schema:
            cmd.extend(["--json-schema", json_schema])
        cmd.extend(["-p", prompt_text])
        return cmd
    raise ValueError(f"Unsupported engine: {engine}")


def launch(
    state: Path,
    phase_id: str,
    role: str,
    tree: Path,
    base_sha: str,
    handoff_path: Path,
    ops: dict[str, Any],
    engine: str = "agy",
    model: str | None = None,
    effort: str = "high",
    prev_notes: str = "",
    note_text: str = "",
    timeout_seconds: int = 3600,
    read_only_paths: dict[str, Path] | None = None,
    artifacts_dir: Path | None = None,
    orchestrator: dict[str, str] | None = None,
    extra_env: dict[str, str] | None = None,
) -> dict[str, Any]:
    eng_cfg = ops["engines"][engine]
    chosen_model = model or eng_cfg["defaultModel"]
    chosen_orch: dict[str, str] | None = None
    if engine == "agy" and chosen_model.startswith("gemini-pro-orchestrator"):
        base_orch = (
            orchestrator
            or ops["phases"][phase_id]["executor"].get("orchestrator")
            or eng_cfg.get("defaultOrchestrator")
        )
        if base_orch:
            chosen_orch = dict(base_orch)
    prompt_text = compose_prompt(
        phase_id,
        role,
        base_sha,
        handoff_path,
        ops,
        prev_notes=prev_notes,
        note_text=note_text,
        read_only_paths=read_only_paths,
        artifacts_dir=artifacts_dir,
    )

    runs_dir = state / "runs"
    runs_dir.mkdir(parents=True, exist_ok=True)
    lock_file = runs_dir / f"{phase_id}-{role}.lock"
    stamp = f"{phase_id}-{role}-{int(time.time())}"
    prompt_file = runs_dir / f"{stamp}.prompt"
    log_file = runs_dir / f"{stamp}.log"
    exit_file = runs_dir / f"{stamp}.exit.json"
    prompt_file.write_text(prompt_text, encoding="utf-8")

    add_dirs: list[Path] = [handoff_path.parent, eco.TARGET_DIR]
    if artifacts_dir is not None:
        add_dirs.append(artifacts_dir)
    if read_only_paths:
        add_dirs.extend(read_only_paths.values())

    cmd = build_cli_command(
        engine,
        chosen_model,
        effort,
        role,
        tree,
        prompt_text,
        orchestrator=chosen_orch,
        add_dirs=add_dirs,
        json_schema=REVIEW_JSON_SCHEMA if role == "review" else None,
    )
    env = dict(os.environ)
    env["FLEXCMS_ROOT"] = str(eco.REPO_ROOT)
    env["QA_WRAPPER"] = str(eco.QA_WRAPPER)
    env["PHASE_WORKTREE"] = str(tree)
    repo_name = ops["phases"][phase_id]["repo"]
    repo_env = ops["repos"][repo_name].get("env", {})
    if isinstance(repo_env, dict):
        env.update({str(k): str(v) for k, v in repo_env.items()})
    if "flexcrm" in ops.get("repos", {}):
        crm_path = read_only_paths["flexcrm"] if read_only_paths and "flexcrm" in read_only_paths else (
            tree if repo_name == "flexcrm" else eco.resolve_repo_path("flexcrm", ops["repos"]["flexcrm"])
        )
        env["FLEXCRM_ROOT"] = str(crm_path)
    if read_only_paths:
        for rname, rpath in read_only_paths.items():
            env[f"READ_ONLY_{rname.upper()}_ROOT"] = str(rpath)
    if artifacts_dir is not None:
        env["ECO_ARTIFACTS_DIR"] = str(artifacts_dir)
    if extra_env:
        env.update({str(k): str(v) for k, v in extra_env.items()})

    error_msg = ""
    with open(lock_file, "a+", encoding="utf-8") as lf:
        try:
            fcntl.flock(lf.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            meta = {
                "phase": phase_id,
                "role": role,
                "engine": engine,
                "model": chosen_model,
                "exitCode": 75,
                "error": f"Lock busy: {lock_file}",
                "prompt": str(prompt_file),
                "log": str(log_file),
            }
            exit_file.write_text(json.dumps(meta, indent=2) + "\n", encoding="utf-8")
            return meta
        stdin_src = open(prompt_file, "r", encoding="utf-8") if engine == "codex" else subprocess.DEVNULL
        try:
            with open(log_file, "w", encoding="utf-8") as out:
                proc = subprocess.Popen(
                    cmd,
                    cwd=str(tree),
                    env=env,
                    stdin=stdin_src,
                    stdout=out,
                    stderr=subprocess.STDOUT,
                    start_new_session=True,
                )
                try:
                    rc = proc.wait(timeout=timeout_seconds)
                except subprocess.TimeoutExpired:
                    os.killpg(proc.pid, signal.SIGTERM)
                    try:
                        proc.wait(timeout=15)
                    except subprocess.TimeoutExpired:
                        os.killpg(proc.pid, signal.SIGKILL)
                        proc.wait()
                    rc = 124
                    error_msg = f"Agent timed out after {timeout_seconds}s"
        finally:
            if engine == "codex" and stdin_src is not subprocess.DEVNULL:
                stdin_src.close()

    meta: dict[str, Any] = {
        "phase": phase_id,
        "role": role,
        "engine": engine,
        "model": chosen_model,
        "exitCode": rc,
        "prompt": str(prompt_file),
        "log": str(log_file),
    }
    if chosen_orch is not None:
        meta["orchestrator"] = chosen_orch
    if error_msg:
        meta["error"] = error_msg
    exit_file.write_text(json.dumps(meta, indent=2) + "\n", encoding="utf-8")
    return meta
