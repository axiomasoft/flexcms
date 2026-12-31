#!/usr/bin/env python3
"""Verify GitHub Actions workflows and composite actions comply with Axioma Soft pin rules.

Enforces:
1. Top-level ``permissions: {}`` on every workflow file (least-privilege default).
2. Every ``uses:`` reference is either a safe local ``./`` path, a Docker digest pin
   (``docker://...@sha256:<64 hex>``), or a full 40-char lowercase commit SHA followed
   by a version comment (``# vX.Y.Z``).
3. No ``pull_request_target`` trigger combined with checking out PR head refs.
4. No ``${{ github.event.* }}`` expressions interpolated directly inside ``run:`` scripts.
"""

from __future__ import annotations

import argparse
from dataclasses import dataclass
from pathlib import Path
import re
import sys

SHA_PIN_RE = re.compile(
    r"^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_./-]+)?@([0-9a-f]{40})\s+#\s*v?\d+(?:\.\d+)*(?:[-.][0-9A-Za-z.-]+)?\s*$"
)
DOCKER_PIN_RE = re.compile(r"^docker://[^\s@]+@sha256:[0-9a-f]{64}(?:\s+#.*)?$")
LOCAL_USE_RE = re.compile(r"^(?:\./|\$/)[A-Za-z0-9_./-]+(?:\s+#.*)?$")
USES_LINE_RE = re.compile(r"^\s*(?:-\s+)?uses\s*:\s*(.+?)\s*$")
RUN_LINE_RE = re.compile(r"^(\s*)(?:-\s+)?run\s*:\s*(.*)$")
GITHUB_EVENT_EXPR_RE = re.compile(r"\$\{\{\s*github\.event\.[^}]*\}\}")
PR_HEAD_CHECKOUT_RE = re.compile(
    r"(?:github\.event\.pull_request\.head|github\.head_ref|refs/pull/\d+/head|refs/pull/\$\{\{)",
    re.IGNORECASE,
)


@dataclass(frozen=True)
class Violation:
    file: str
    line: int
    rule: str
    message: str


def strip_inline_comment(value: str) -> str:
    in_single = False
    in_double = False
    for idx, ch in enumerate(value):
        if ch == "'" and not in_double:
            in_single = not in_single
        elif ch == '"' and not in_single:
            in_double = not in_double
        elif ch == "#" and not in_single and not in_double:
            return value[:idx].rstrip()
    return value.rstrip()


def unquote(value: str) -> str:
    if len(value) >= 2 and value[0] == value[-1] and value[0] in ("'", '"'):
        return value[1:-1]
    return value


def leading_indent(line: str) -> int:
    return len(line) - len(line.lstrip(" "))


def has_top_level_empty_permissions(lines: list[str]) -> tuple[bool, int | None, str]:
    found_line: int | None = None
    found_value = ""
    for idx, raw in enumerate(lines, start=1):
        stripped = raw.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if leading_indent(raw) != 0:
            continue
        match = re.match(r"^permissions\s*:\s*(.*)$", stripped)
        if not match:
            continue
        found_line = idx
        found_value = strip_inline_comment(match.group(1)).strip()
        if found_value == "{}":
            # Ensure no indented child keys follow a bare permissions line.
            return True, idx, found_value
        return False, idx, found_value or "<mapping>"
    return False, found_line, found_value


def has_pull_request_target(lines: list[str]) -> bool:
    in_on = False
    on_indent = 0
    for raw in lines:
        stripped = raw.strip()
        if not stripped or stripped.startswith("#"):
            continue
        indent = leading_indent(raw)
        if indent == 0:
            on_match = re.match(r"^['\"]?on['\"]?\s*:\s*(.*)$", stripped)
            if on_match:
                rhs = strip_inline_comment(on_match.group(1)).strip()
                if re.search(r"\bpull_request_target\b", rhs):
                    return True
                in_on = rhs == ""
                on_indent = 0
            else:
                in_on = False
            continue
        if in_on:
            if indent > on_indent and re.match(r"^(?:-\s+)?['\"]?pull_request_target['\"]?\s*(?::|$)", stripped):
                return True
    return False


def check_uses_value(rel_path: str, line_no: int, raw_value: str) -> Violation | None:
    cleaned = raw_value.strip()
    if (cleaned.startswith('"') or cleaned.startswith("'")) and "#" in cleaned:
        quote = cleaned[0]
        end_quote = cleaned.find(quote, 1)
        if end_quote != -1:
            target = cleaned[1:end_quote]
            comment = cleaned[end_quote + 1 :].strip()
            candidate = f"{target} {comment}".strip()
        else:
            candidate = cleaned
    else:
        candidate = cleaned

    if candidate.startswith(("./", "$/")):
        target_only = strip_inline_comment(candidate).strip()
        if ".." in Path(target_only).parts:
            return Violation(rel_path, line_no, "unsafe-local-uses", f"Local action path must not traverse parents: {target_only}")
        if LOCAL_USE_RE.match(candidate):
            return None
        return Violation(rel_path, line_no, "unpinned-uses", f"Invalid local action reference: {candidate}")

    if candidate.startswith("docker://"):
        if DOCKER_PIN_RE.match(candidate):
            return None
        return Violation(rel_path, line_no, "unpinned-docker-uses", f"Docker action must be pinned by @sha256 digest: {candidate}")

    if SHA_PIN_RE.match(candidate):
        return None

    return Violation(
        rel_path,
        line_no,
        "unpinned-uses",
        f"Action must be local './' or pinned to a 40-char commit SHA with '# vX.Y.Z' comment: {candidate}",
    )


def scan_file(path: Path, root: Path, is_workflow: bool) -> list[Violation]:
    rel_path = path.relative_to(root).as_posix()
    text = path.read_text(encoding="utf-8")
    lines = text.splitlines()
    violations: list[Violation] = []

    if is_workflow:
        ok, perm_line, perm_val = has_top_level_empty_permissions(lines)
        if not ok:
            if perm_line is None:
                violations.append(
                    Violation(
                        rel_path,
                        1,
                        "missing-permissions-empty",
                        "Workflow must declare top-level 'permissions: {}'.",
                    )
                )
            else:
                violations.append(
                    Violation(
                        rel_path,
                        perm_line,
                        "non-empty-top-level-permissions",
                        f"Workflow top-level permissions must be '{{}}', got '{perm_val}'.",
                    )
                )

    pr_target = is_workflow and has_pull_request_target(lines)
    in_run_block = False
    run_block_indent = 0
    in_checkout_with = False
    checkout_indent = 0
    with_indent = 0

    for line_no, raw in enumerate(lines, start=1):
        stripped = raw.strip()
        indent = leading_indent(raw)

        # Track multiline run: | / > blocks.
        if in_run_block:
            if not stripped:
                continue
            if indent > run_block_indent:
                if GITHUB_EVENT_EXPR_RE.search(raw):
                    violations.append(
                        Violation(
                            rel_path,
                            line_no,
                            "unsafe-github-event-in-run",
                            "Do not interpolate '${{ github.event.* }}' directly inside a run script; pass it via env:.",
                        )
                    )
                continue
            in_run_block = False

        if not stripped or stripped.startswith("#"):
            continue

        # Track pull_request_target + actions/checkout ref of PR head.
        if pr_target:
            if in_checkout_with:
                if indent <= checkout_indent:
                    in_checkout_with = False
                elif indent > with_indent and re.match(r"^ref\s*:", stripped):
                    if PR_HEAD_CHECKOUT_RE.search(stripped):
                        violations.append(
                            Violation(
                                rel_path,
                                line_no,
                                "pull-request-target-head-checkout",
                                "Do not check out PR head refs inside a pull_request_target workflow.",
                            )
                        )
                elif indent <= with_indent and re.match(r"^[A-Za-z0-9_-]+\s*:", stripped):
                    in_checkout_with = False
            elif re.match(r"^with\s*:", stripped) and indent > checkout_indent:
                if checkout_indent > 0:
                    in_checkout_with = True
                    with_indent = indent

        uses_match = USES_LINE_RE.match(raw)
        if uses_match:
            raw_val = uses_match.group(1).strip()
            violation = check_uses_value(rel_path, line_no, raw_val)
            if violation is not None:
                violations.append(violation)
            target_only = unquote(strip_inline_comment(raw_val).strip())
            if pr_target and target_only.startswith("actions/checkout@"):
                checkout_indent = indent
            else:
                checkout_indent = 0
                in_checkout_with = False
            continue

        run_match = RUN_LINE_RE.match(raw)
        if run_match:
            rhs = run_match.group(2).strip()
            if rhs in ("|", "|-", "|+", ">", ">-", ">+"):
                in_run_block = True
                run_block_indent = indent
            elif GITHUB_EVENT_EXPR_RE.search(rhs):
                violations.append(
                    Violation(
                        rel_path,
                        line_no,
                        "unsafe-github-event-in-run",
                        "Do not interpolate '${{ github.event.* }}' directly inside a run script; pass it via env:.",
                    )
                )

    return violations


def discover_files(root: Path) -> tuple[list[Path], list[Path]]:
    workflows_dir = root / ".github" / "workflows"
    actions_dir = root / ".github" / "actions"
    workflows: list[Path] = []
    actions: list[Path] = []

    if workflows_dir.is_dir():
        workflows = sorted(
            p for p in workflows_dir.iterdir() if p.is_file() and p.suffix in (".yml", ".yaml")
        )
    if actions_dir.is_dir():
        actions = sorted(
            p
            for p in actions_dir.glob("*/action.*")
            if p.is_file() and p.suffix in (".yml", ".yaml")
        )
    return workflows, actions


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Validate GitHub Actions workflow pins and security rules.")
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parent.parent, help="Repository root directory")
    parser.add_argument("--allow-empty", action="store_true", help="Exit 0 when no .github workflows or actions exist (default)")
    args = parser.parse_args(argv)

    root = args.root.resolve()
    workflows, actions = discover_files(root)

    if not workflows and not actions:
        print(f"OK: no .github workflows or actions found under {root} (nothing to check).")
        return 0

    violations: list[Violation] = []
    for wf in workflows:
        violations.extend(scan_file(wf, root, is_workflow=True))
    for act in actions:
        violations.extend(scan_file(act, root, is_workflow=False))

    total = len(workflows) + len(actions)
    if violations:
        print(f"FAIL: {len(violations)} workflow pin/security violation(s) across {total} file(s):")
        for v in violations:
            print(f"  {v.file}:{v.line} [{v.rule}] {v.message}")
        return 1

    print(f"OK: {len(workflows)} workflow(s) and {len(actions)} action(s) passed all pin & security checks.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
