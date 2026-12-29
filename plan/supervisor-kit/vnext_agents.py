#!/usr/bin/env python3
"""Launch one isolated CLI agent (codex or agy) for a single FlexCMS vNext phase."""
from __future__ import annotations

import argparse
import fcntl
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time
from typing import Any

KIT_DIR = Path(__file__).resolve().parent
if str(KIT_DIR) not in sys.path:
    sys.path.insert(0, str(KIT_DIR))

import vnext  # noqa: E402


def compact(obj: Any) -> str:
    return json.dumps(obj, ensure_ascii=False, separators=(",", ":"))


def build_agent_message(
    phase_id: str,
    role: str,
    ops: dict[str, Any],
    base_sha: str,
    handoff_path: Path,
    prev_notes: str = "",
    note_text: str = "",
) -> str:
    parts = [
        vnext.build_prompt(phase_id, role, ops),
        (
            "## Входы этого запуска\n\n"
            f"- `PHASE`: `{phase_id}`\n"
            f"- `BASE_SHA`: `{base_sha}`\n"
            f"- `HANDOFF_PATH`: `{handoff_path}` (запиши сюда валидный JSON после коммита)\n"
            f"- `QA_WRAPPER`: `plan/supervisor-kit/vnext-run-qa.sh`\n"
            f"- `COMMIT_PREFIX`: `{ops['phases'][phase_id]['commitPrefix']}`"
        ),
    ]
    if prev_notes.strip():
        parts.append(f"## Заметки предыдущей фазы\n\n{prev_notes.strip()}")
    if note_text.strip():
        parts.append(f"## Контекст / Ошибки gate\n\n{note_text.strip()}")
    parts.append(
        "## Обязательная схема handoff.json\n\n"
        "```json\n"
        "{\n"
        f'  "phase": "{phase_id}",\n'
        f'  "BASE_SHA": "{base_sha}",\n'
        '  "CANDIDATE_SHA": "<40-char git rev-parse HEAD>",\n'
        '  "qaExitCode": 0,\n'
        '  "pgExitCode": 0,\n'
        '  "vendorVerifyExitCode": 0,\n'
        '  "deferred": [],\n'
        '  "checks": {"S": "...", "P": "...", "N": "...", "X": "...", "B": "...", "I": "..."},\n'
        '  "nextPhaseNotes": "<=500 chars for the next phase agent"\n'
        "}\n"
        "```\n"
        "Плюс все обязательные дополнительные поля фазы из брифа выше."
    )
    return "\n\n".join(parts)


def build_cli_command(
    engine: str,
    model: str,
    effort: str,
    role: str,
    message: str,
    output_path: Path,
    sandbox: str | None = None,
    orchestrator: dict[str, str] | None = None,
) -> list[str]:
    is_writer = role in ("executor", "repair")
    if engine == "codex":
        sb = sandbox or ("danger-full-access" if is_writer else "read-only")
        return [
            "codex",
            "exec",
            "-m",
            model,
            "-c",
            f'model_reasoning_effort="{effort}"',
            "-c",
            'approval_policy="never"',
            "-s",
            sb,
            "-o",
            str(output_path),
            "-",
        ]
    if engine == "agy":
        mode = "auto" if is_writer else "plan"
        cmd = [
            "agy",
            "--model",
            model,
            "--mode",
            mode,
            "--disable-slash-commands",
        ]
        if is_writer:
            cmd.append("--dangerously-skip-permissions")
        if orchestrator and model.startswith("gemini-pro-orchestrator"):
            cmd.extend(["--settings", compact({"orchestrator": orchestrator})])
        cmd.extend(["-p", message])
        return cmd
    raise ValueError(f"Unsupported engine: {engine}")


def list_jobs(runs_dir: Path) -> list[dict[str, Any]]:
    if not runs_dir.is_dir():
        return []
    result: list[dict[str, Any]] = []
    for meta_path in sorted(runs_dir.glob("*/job.json"), key=lambda p: p.stat().st_mtime, reverse=True):
        here = meta_path.parent
        job = json.loads(meta_path.read_text(encoding="utf-8"))
        running_file = here / "running"
        status: Any = "unknown"
        if running_file.exists():
            with running_file.open("r", encoding="utf-8") as lock:
                try:
                    fcntl.flock(lock, fcntl.LOCK_SH | fcntl.LOCK_NB)
                    end = here / "exit.json"
                    status = json.loads(end.read_text(encoding="utf-8"))["code"] if end.exists() else "interrupted"
                except BlockingIOError:
                    status = "running"
        if status != "running" and len(result) >= 8:
            continue
        log_file = here / "log"
        age = int(time.time() - log_file.stat().st_mtime) if log_file.exists() else -1
        result.append({"run": here.name, "status": status, "logAgeSeconds": age, **job})
    return result


def launch(
    state: Path,
    tree: Path,
    phase_id: str,
    role: str,
    engine: str,
    model: str,
    effort: str,
    message: str,
    timeout_seconds: int = 3600,
    sandbox: str | None = None,
    orchestrator: dict[str, str] | None = None,
) -> tuple[int, Path]:
    runs = state / "runs"
    runs.mkdir(mode=0o700, exist_ok=True)
    key = f"{phase_id}-{role}"
    with (runs / f"{key}.lock").open("a", encoding="utf-8") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        here = Path(tempfile.mkdtemp(prefix=f"{key}-", dir=runs))
        prompt_file = here / "prompt"
        output_file = here / "result"
        log_file = here / "log"
        prompt_file.write_text(message, encoding="utf-8")
        cmd = build_cli_command(
            engine,
            model,
            effort,
            role,
            message,
            output_file,
            sandbox=sandbox,
            orchestrator=orchestrator,
        )
        with (here / "running").open("w", encoding="utf-8") as active, log_file.open("w", encoding="utf-8") as log:
            fcntl.flock(active, fcntl.LOCK_EX)
            with prompt_file.open("r", encoding="utf-8") as src, output_file.open("w", encoding="utf-8") as out:
                use_stdin = engine == "codex"
                proc = subprocess.Popen(
                    cmd,
                    cwd=tree,
                    stdin=src if use_stdin else subprocess.DEVNULL,
                    stdout=log if use_stdin else out,
                    stderr=log,
                    pass_fds=(lock.fileno(), active.fileno()),
                )
                meta: dict[str, Any] = {
                    "pid": proc.pid,
                    "phase": phase_id,
                    "role": role,
                    "engine": engine,
                    "model": model,
                    "effort": effort,
                    "tree": str(tree),
                    "startedAt": int(time.time()),
                }
                if orchestrator and engine == "agy" and model.startswith("gemini-pro-orchestrator"):
                    meta["orchestrator"] = orchestrator
                (here / "job.tmp").write_text(compact(meta), encoding="utf-8")
                (here / "job.tmp").replace(here / "job.json")
                print(compact({"run": str(here), **meta}), flush=True)
                try:
                    code = proc.wait(timeout=timeout_seconds)
                except subprocess.TimeoutExpired:
                    proc.terminate()
                    try:
                        proc.wait(timeout=15)
                    except subprocess.TimeoutExpired:
                        proc.kill()
                        proc.wait()
                    code = 124
            (here / "exit.json").write_text(compact({"code": code, "at": int(time.time())}), encoding="utf-8")
            return code, here


def main(argv: list[str] | None = None) -> int:
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("state", type=Path)
    parser.add_argument("role", choices=("status", "executor", "repair", "diagnose", "review"))
    parser.add_argument("phase", nargs="?")
    parser.add_argument("--tree", type=Path, default=vnext.REPO_ROOT)
    parser.add_argument("--base", default=None)
    parser.add_argument("--handoff", type=Path, default=None)
    parser.add_argument("--note", type=Path, default=None)
    parser.add_argument("--engine", choices=("codex", "agy"), default=None)
    parser.add_argument("--model", default=None)
    parser.add_argument("--effort", choices=("low", "medium", "high"), default=None)
    parser.add_argument("--planner", default=None, help="Orchestrator planner model display name")
    parser.add_argument("--exec-model", default=None, help="Orchestrator executor model display name")
    parser.add_argument("--sandbox", choices=("danger-full-access", "workspace-write", "read-only"), default=None)
    parser.add_argument("--timeout", type=int, default=None)
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args(argv)

    state = vnext.validate_state(args.state)
    if args.role == "status":
        print(compact(list_jobs(state / "runs")))
        return 0

    _, ops = vnext.load_specs()
    vnext.require(args.phase in ops["phases"], f"Phase P01..P12 required, got {args.phase}")
    ph = ops["phases"][args.phase]
    defaults = (
        ops["diagnoseAgent"]
        if args.role == "diagnose"
        else ops["reviewAgent"]
        if args.role == "review"
        else ph["executor"]
    )
    engine = args.engine or defaults["engine"]
    model = args.model or defaults["model"]
    effort = args.effort or defaults["effort"]
    orchestrator: dict[str, str] | None = None
    if engine == "agy" and model.startswith("gemini-pro-orchestrator"):
        base_orch = defaults.get("orchestrator") or ops["engines"]["agy"].get("defaultOrchestrator")
        if base_orch:
            orchestrator = dict(base_orch)
        if args.planner or args.exec_model:
            orchestrator = dict(orchestrator or {})
            if args.planner:
                orchestrator["planner"] = args.planner
            if args.exec_model:
                orchestrator["executor"] = args.exec_model
    timeout = args.timeout or int(ph["timeoutSeconds"])

    q = vnext.replay_state(state, ops)
    row = q.rows.get(args.phase, {})
    prev_id = ph.get("after")
    prev_notes = q.rows.get(prev_id, {}).get("nextPhaseNotes", "") if prev_id else ""
    tree = args.tree.resolve(strict=True)
    base_sha = args.base or row.get("base") or vnext.git_out(tree, "rev-parse", "HEAD")
    attempt = int(row.get("attempt", 1))
    handoff_path = args.handoff or (state / args.phase / f"attempt-{attempt}" / "handoff.json")
    handoff_path.parent.mkdir(parents=True, exist_ok=True)
    note_text = args.note.read_text(encoding="utf-8") if args.note else ""

    message = build_agent_message(
        phase_id=args.phase,
        role=args.role,
        ops=ops,
        base_sha=base_sha,
        handoff_path=handoff_path,
        prev_notes=prev_notes,
        note_text=note_text,
    )
    if args.dry_run:
        cmd = build_cli_command(
            engine,
            model,
            effort,
            args.role,
            "<PROMPT>",
            Path("<RESULT>"),
            sandbox=args.sandbox,
            orchestrator=orchestrator,
        )
        print(json.dumps({"command": cmd, "handoffPath": str(handoff_path), "promptBytes": len(message.encode())}, indent=2))
        print("\n--- PROMPT PREVIEW ---\n")
        print(message)
        return 0

    code, run_dir = launch(
        state=state,
        tree=tree,
        phase_id=args.phase,
        role=args.role,
        engine=engine,
        model=model,
        effort=effort,
        message=message,
        timeout_seconds=timeout,
        sandbox=args.sandbox,
        orchestrator=orchestrator,
    )
    print(compact({"exitCode": code, "runDir": str(run_dir)}))
    return code


if __name__ == "__main__":
    try:
        sys.exit(main())
    except BlockingIOError:
        sys.exit("Agent already running for this phase/role.")
    except (KeyError, ValueError, TypeError, OSError, subprocess.CalledProcessError) as exc:
        sys.exit(f"VNEXT AGENT · {exc}")
