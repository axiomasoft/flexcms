#!/usr/bin/env python3
"""Compare protected first-parent revisions. Repeat a breach before failing the job."""
import argparse
import json
import math
import os
import re
import subprocess
import sys

import suite

SAMPLES = 24
WARMUPS = 2
MIB = 1024**2
OUTPUT = suite.ROOT / "build/performance/regression"
# Relative thresholds must also exceed the absolute delta floor. Caps apply even to changed tests.
BUDGETS = {
    "wall_ms": dict(percent=20, floor=25, cap=5000),
    "php_peak_bytes": dict(percent=12, floor=8 * MIB, cap=256 * MIB),
    "rss_peak_bytes": dict(percent=12, floor=8 * MIB, cap=384 * MIB),
}
HTTP_CAPS = {"total_ms": 500, "peak_bytes": 192 * MIB, "worker_max_rss_kib": 256 * 1024}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def resolve(history, base, candidate, trusted_head, http):
    """Compare exact IDs already on the protected mainline. Never resolve user-supplied revspecs."""
    require(history and history[0] == trusted_head, "Checkout does not match the workflow SHA")
    candidate = candidate or trusted_head
    require(candidate in history, "Candidate must be a full first-parent SHA")
    require(not http or candidate == trusted_head, "HTTP mode requires the checked-out candidate")
    ancestors = history[history.index(candidate) + 1:]
    require(ancestors, "Candidate has no previous mainline revision")
    base = base or ancestors[0]
    require(base in ancestors, "Base must be an earlier full first-parent SHA")
    return {"base": base, "candidate": candidate}


def positive(value):
    return type(value) in (float, int) and math.isfinite(value) and value > 0


def assess(name, metric, before, after, comparable):
    limits = BUDGETS[metric]
    change = after - before
    percent = 100 * change / before
    issues = []
    breaches = []
    if not comparable:
        issues.append("fixture_changed")
    elif change > limits["floor"] and percent > limits["percent"]:
        breaches.append("relative")
    elif change > limits["floor"] / 2 and percent > limits["percent"] / 2:
        issues.append("increase")
    if after > limits["cap"]:
        breaches.append("cap")
    elif after > limits["cap"] * 0.9:
        issues.append("near_cap")
    return dict(name=name, metric=metric, base=before, candidate=after, percent=percent,
                warnings=issues, breaches=breaches)


def check_run(report, pair):
    require(report["format"] == 1 and report["status"] in ("ok", "fixture_changed")
            and report["errors"] == [], "Unsuccessful or unsupported suite report")
    require(report["samples"] == SAMPLES and report["warmups"] == WARMUPS, "Invalid sampling plan")
    require(report["workloads"] == list(suite.CASES), "Unexpected workload matrix")
    runs = report["runs"]
    identity = {key: report[key] for key in ("host", "qa_image", "runner_sha256", "qa_script_sha256",
                                              "probe_sha256", "database_sha256")}
    require(identity["qa_image"] == suite.IMAGE, "Wrong QA image")
    require(runs["base"]["runtime"] == runs["candidate"]["runtime"], "Different runtimes within pair")
    for side, commit in pair.items():
        run = runs[side]
        require(run["commit"] == commit, f"Unexpected {side} commit")
        require(set(run["workloads"]) == set(suite.CASES), f"Incomplete {side} workload matrix")
        identity[side] = dict(runtime=run["runtime"], lock=run["composer_lock_sha256"], fixtures={})
    rows = []
    for name in suite.CASES:
        fixtures = []
        values = {}
        for side in pair:
            row = runs[side]["workloads"][name]
            require(row["status"] == "ok" and row["assertions"] > 0 and len(row["samples"]) == SAMPLES,
                    f"Insufficient successful observations for {side} {name}")
            require(re.fullmatch(r"[a-f0-9]{64}", row["fixture_sha256"]), "Invalid fixture hash")
            fixture = (row["fixture_sha256"], row["assertions"])
            identity[side]["fixtures"][name] = fixture
            fixtures.append(fixture)
            values[side] = {}
            for metric in BUDGETS:
                samples = [sample[metric] for sample in row["samples"]]
                require(all(positive(v) for v in samples), f"Invalid {metric} in {name}")
                p95 = suite.distribution(samples)["p95"]
                require(p95 == row["summary"][metric]["p95"], f"Wrong p95 for {metric} in {name}")
                values[side][metric] = p95
        for metric in BUDGETS:
            rows.append(assess(name, metric, values["base"][metric], values["candidate"][metric],
                               fixtures[0] == fixtures[1]))
    return rows, identity


def check_http(data, candidate):
    require(data["sha"] == candidate and data["samples"] == 40 and data["correct"] is True
            and data["sql_budget_met"] is True, "HTTP correctness or SQL budget failed")
    rows = []
    for mode in ("hot", "conditional", "concurrent", "misses"):
        for metric, cap in HTTP_CAPS.items():
            value = data[mode][metric]["p95"]
            require(positive(value), "Invalid HTTP counter")
            rows.append(dict(name=f"http/{mode}", metric=metric, candidate=value, base=None, percent=None,
                             breaches=["cap"] if value > cap else [],
                             warnings=["near_cap"] if 0.9 * cap < value <= cap else []))
    return rows


def decision(attempts):
    """A breach must recur in the same workload, metric and comparison type."""
    require(len(attempts) in (1, 2), "Invalid attempt count")
    result = []
    first = attempts[0]
    second = attempts[-1]
    require(len(first) == len(second), "Repeat matrix changed")
    for old, new in zip(first, second):
        require((old["name"], old["metric"]) == (new["name"], new["metric"]), "Repeat order changed")
        common = set(old["breaches"]) & set(new["breaches"])
        if old["breaches"] and len(attempts) == 1:
            raise ValueError("An independent repeat is required")
        if common:
            status = "confirmed"
        elif old["breaches"] or new["breaches"] or old["warnings"] or new["warnings"]:
            status = "warning"
        else:
            status = "ok"
        result.append(dict(name=old["name"], metric=old["metric"], status=status, confirmed=sorted(common)))
    states = {row["status"] for row in result}
    status = "failed" if "confirmed" in states else "warning" if "warning" in states else "ok"
    return status, result


def collect(pair, http, index):
    output = OUTPUT / f"suite-{index}.json"
    subprocess.run([sys.executable, "-B", "tools/performance/suite.py",
                    "--base", pair["base"], "--candidate", pair["candidate"],
                    "--samples", str(SAMPLES), "--warmups", str(WARMUPS), "--json", output],
                   cwd=suite.ROOT, check=True)
    data = json.loads(output.read_text())
    rows, identity = check_run(data, pair)
    if http:
        path = OUTPUT / f"http-{index}.json"
        with path.open("x") as stream:
            subprocess.run(["scripts/run-qa.sh", "http", "--samples", "40"],
                           cwd=suite.ROOT, stdout=stream, check=True, timeout=300)
        http_data = json.loads(path.read_text())
        require(http_data["lock"] == data["runs"]["candidate"]["composer_lock_sha256"],
                "HTTP and suite dependency lock mismatch")
        rows.extend(check_http(http_data, pair["candidate"]))
        identity["http"] = {key: http_data[key] for key in ("machine", "cpus", "profile", "lock")}
    return rows, identity


def evaluate(pair, http, attempts):
    first, identity = collect(pair, http, 1)
    attempts.append(first)
    if any(row["breaches"] for row in first):
        print("::warning::Budget exceeded once. Repeating the paired measurement.", flush=True)
        second, other = collect(pair, http, 2)
        require(identity == other, "Runtime, workload, or dependency changed in repeat")
        attempts.append(second)
    return decision(attempts)


def render(result):
    pair = result["pair"]
    lines = [f"## Performance · {result['status']}", "",
             f"`{pair['base']}` → `{pair['candidate']}`", "",
             f"Suite p95 including setup · {SAMPLES} samples after {WARMUPS} warmups per side.",
             f"Paired attempts: {len(result['attempts'])}. HTTP is candidate-only when enabled.", ""]
    if result["status"] == "error":
        return "\n".join(lines + ["Measurement incomplete. Inspect the job log and JSON artifacts."])
    lines += ["| Workload | Metric | Base → candidate | Repeat | Decision |",
              "|---|---|---:|---:|---|"]

    def show(row):
        scale = MIB if row["metric"].endswith("bytes") else 1024 if row["metric"].endswith("kib") else 1
        prefix = f"{row['base']/scale:.1f} → " if row["base"] is not None else ""
        delta = f" ({row['percent']:+.1f}%)" if row["percent"] is not None else ""
        return f"{prefix}{row['candidate']/scale:.1f}{delta}"

    attempts = result["attempts"]
    alerts = set()
    for i, decision_row in enumerate(result["decisions"]):
        row = attempts[0][i]
        repeat = show(attempts[1][i]) if len(attempts) == 2 else "—"
        status = decision_row["status"]
        if status != "ok":
            alerts.add(row["name"])
        flags = sorted({flag for run in attempts for flag in run[i]["warnings"] + run[i]["breaches"]})
        metric = row["metric"].replace("_bytes", " MiB").replace("_kib", " MiB")
        lines.append(f"| {row['name']} | {metric} | {show(row)} | {repeat} | {status} {' '.join(flags)} |")
    if alerts:
        level = "error" if result["status"] == "failed" else "warning"
        print(f"::{level}::Review p95 or fixture changes for {', '.join(sorted(alerts))}")
    return "\n".join(lines) + "\n"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", default="")
    parser.add_argument("--candidate", default="")
    parser.add_argument("--plan", action="store_true", help="Resolve mainline commits without executing them")
    args = parser.parse_args()
    http = os.environ.get("PROBE_HTTP") == "true"
    history = subprocess.check_output(["git", "rev-list", "--first-parent", "HEAD"],
                                      cwd=suite.ROOT, text=True).splitlines()
    try:
        pair = resolve(history, args.base, args.candidate, os.environ.get("GITHUB_SHA", history[0]), http)
    except ValueError as exc:
        parser.error(str(exc))
    print(json.dumps({"pair": pair, "http": http}), flush=True)
    if args.plan:
        return 0
    OUTPUT.mkdir(parents=True, exist_ok=False)
    result = dict(pair=pair, attempts=[], thresholds=BUDGETS, http_caps=HTTP_CAPS if http else {})
    try:
        result["status"], result["decisions"] = evaluate(pair, http, result["attempts"])
    except (OSError, ValueError, TypeError, KeyError, subprocess.SubprocessError) as exc:
        result.update(status="error", error=str(exc))
        print(f"Performance measurement failed: {exc}", file=sys.stderr)
    (OUTPUT / "result.json").write_text(json.dumps(result, indent=2, allow_nan=False) + "\n")
    (OUTPUT / "summary.md").write_text(render(result), encoding="utf-8")
    return int(result["status"] not in ("ok", "warning"))


if __name__ == "__main__":
    sys.exit(main())
