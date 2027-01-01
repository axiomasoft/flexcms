"""Offline checks for trusted revision selection and repeated p95 budget decisions."""
import json
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import regression as gate


HEAD, PARENT, EARLIER = ("a" * 40, "b" * 40, "c" * 40)
PAIR = dict(base=PARENT, candidate=HEAD)


def report():
    data = dict(format=1, status="ok", errors=[], samples=gate.SAMPLES, warmups=gate.WARMUPS,
                workloads=list(gate.suite.CASES), host={"cpus": 4}, qa_image=gate.suite.IMAGE,
                runner_sha256="runner", qa_script_sha256="qa", probe_sha256="probe",
                database_sha256="database", runs={})
    for side, commit in PAIR.items():
        run = dict(commit=commit, runtime={"php": "8.5"}, composer_lock_sha256="lock", workloads={})
        for name in gate.suite.CASES:
            sample = dict(wall_ms=250, php_peak_bytes=64 * gate.MIB, rss_peak_bytes=96 * gate.MIB)
            run["workloads"][name] = dict(
                status="ok", assertions=3, fixture_sha256="1" * 64,
                samples=[sample.copy() for _ in range(gate.SAMPLES)],
                summary={key: {"p95": value} for key, value in sample.items()})
        data["runs"][side] = run
    return data


class RegressionTest(unittest.TestCase):
    def setUp(self):
        # Synthetic failure cases must never emit actual workflow annotations.
        self.enterContext(patch("builtins.print"))

    def test_only_first_parent_ids_and_protected_head(self):
        history = [HEAD, PARENT, EARLIER]
        self.assertEqual(gate.resolve(history, "", "", HEAD, True), PAIR)
        self.assertEqual(gate.resolve(history, "", PARENT, HEAD, False)["base"], EARLIER)
        for base, candidate, checkout, http in (
            ("main", HEAD, HEAD, False), ("", "d" * 40, HEAD, False), ("", PARENT, HEAD, True),
            ("--help", HEAD, HEAD, False), (PARENT, PARENT, HEAD, False), ("", "", PARENT, False),
            (HEAD, EARLIER, HEAD, False), ("", "HEAD", HEAD, False),
        ):
            with self.assertRaises(ValueError):
                gate.resolve(history, base, candidate, checkout, http)

    def test_relative_threshold_also_requires_absolute_floor(self):
        self.assertEqual(gate.assess("admin", "wall_ms", 50, 62, True)["warnings"], [])
        self.assertEqual(gate.assess("admin", "wall_ms", 100, 120, True)["warnings"], ["increase"])
        self.assertEqual(gate.assess("admin", "wall_ms", 100, 126, True)["breaches"], ["relative"])
        memory = gate.assess("admin", "php_peak_bytes", 32 * gate.MIB, 41 * gate.MIB, True)
        self.assertEqual(memory["breaches"], ["relative"])

    def test_fixture_change_only_disables_relative_gate(self):
        warning = gate.assess("admin", "wall_ms", 250, 450, False)
        self.assertEqual(gate.decision([[warning]])[0], "warning")
        breach = gate.assess("admin", "rss_peak_bytes", 200 * gate.MIB, 400 * gate.MIB, False)
        self.assertEqual(breach["breaches"], ["cap"])
        self.assertEqual(gate.decision([[breach], [breach]])[0], "failed")

    def test_repeat_must_confirm_same_metric_and_rule(self):
        normal = gate.assess("admin", "wall_ms", 250, 255, True)
        breach = gate.assess("admin", "wall_ms", 250, 320, True)
        high = gate.assess("admin", "wall_ms", 5100, 5110, True)
        memory = gate.assess("admin", "php_peak_bytes", 200 * gate.MIB, 200 * gate.MIB, True)
        large = gate.assess("admin", "php_peak_bytes", 200 * gate.MIB, 260 * gate.MIB, True)
        self.assertEqual(gate.decision([[breach, memory], [normal, large]])[0], "warning")
        self.assertEqual(gate.decision([[breach], [high]])[0], "warning")
        with self.assertRaises(ValueError):
            gate.decision([[breach]])
        with self.assertRaises(ValueError):
            gate.decision([[breach], [large]])
        with patch.object(gate, "collect", return_value=([breach], {})) as collect:
            self.assertEqual(gate.evaluate(PAIR, False, [])[0], "failed")
            self.assertEqual(collect.call_count, 2)
        with patch.object(gate, "collect", side_effect=[([breach], {}), ([breach], {"host": "changed"})]):
            with self.assertRaises(ValueError):
                gate.evaluate(PAIR, False, [])

    def test_nearest_rank_from_raw_samples_and_incomplete_inputs(self):
        data = report()
        row = data["runs"]["candidate"]["workloads"]["admin"]
        row["samples"][-1]["wall_ms"] = 900
        rows, _ = gate.check_run(data, PAIR)
        self.assertEqual(gate.decision([rows])[0], "ok")
        row["samples"][-2]["wall_ms"] = 900
        with self.assertRaisesRegex(ValueError, "Wrong p95"):
            gate.check_run(data, PAIR)
        row["summary"]["wall_ms"]["p95"] = 900
        rows, _ = gate.check_run(data, PAIR)
        self.assertEqual(gate.decision([rows, rows])[0], "failed")
        for bad in (0, float("nan"), -1, True):
            row["samples"][-2]["wall_ms"] = bad
            with self.assertRaisesRegex(ValueError, "Invalid wall_ms"):
                gate.check_run(data, PAIR)
        row["samples"].pop()
        with self.assertRaisesRegex(ValueError, "Insufficient"):
            gate.check_run(data, PAIR)
        data["runs"]["base"]["workloads"].pop("search")
        with self.assertRaisesRegex(ValueError, "Incomplete"):
            gate.check_run(data, PAIR)

    def test_http_budget_and_correctness(self):
        data = dict(sha=HEAD, samples=40, correct=True, sql_budget_met=True)
        for mode in ("hot", "conditional", "concurrent", "misses"):
            data[mode] = {key: {"p95": value / 2} for key, value in gate.HTTP_CAPS.items()}
        data["hot"]["total_ms"]["p95"] = 700
        results = gate.check_http(data, HEAD)
        self.assertEqual(gate.decision([results, results])[0], "failed")
        data["sql_budget_met"] = False
        with self.assertRaises(ValueError):
            gate.check_http(data, HEAD)

    def test_successful_report_writes_summary_without_repeat(self):
        with tempfile.TemporaryDirectory() as folder:
            out = Path(folder) / "reports"
            with (patch.object(gate, "OUTPUT", out), patch("sys.argv", ["regression.py"]),
                  patch.dict(gate.os.environ, GITHUB_SHA=HEAD, PROBE_HTTP="false"),
                  patch.object(gate.subprocess, "check_output", return_value=f"{HEAD}\n{PARENT}\n"),
                  patch.object(gate.subprocess, "run") as run):
                run.side_effect = lambda *_a, **_kw: (out / "suite-1.json").write_text(json.dumps(report()))
                self.assertEqual(gate.main(), 0)
                self.assertEqual(run.call_count, 1)
            self.assertEqual(json.loads((out / "result.json").read_text())["status"], "ok")
            self.assertIn("admin", (out / "summary.md").read_text())


if __name__ == "__main__":
    unittest.main()
