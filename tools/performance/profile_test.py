"""Small profile integration checks. Larger profiles are only planned."""
import hashlib
import json
import os
import secrets
import shutil
import subprocess
import unittest
from collections import Counter, defaultdict
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
OUTPUT = ROOT / "build/performance/profiles"


def profile(*options, ok=True):
    runner = [] if os.environ.get("GITHUB_ACTIONS") == "true" else ["scripts/run-qa.sh", "exec"]
    result = subprocess.run(
        [*runner, "php", "tools/performance/profile.php", *options],
        cwd=ROOT, timeout=30, text=True, capture_output=True,
    )
    if ok:
        if result.returncode:
            raise AssertionError(result.stderr)
        return json.loads(result.stdout)
    if not result.returncode:
        raise AssertionError(f"Unexpected success: {options}")
    return result.stderr


def checksum(value, *, sort_keys=False):
    data = json.dumps(value, separators=(",", ":"), ensure_ascii=False, sort_keys=sort_keys)
    return hashlib.sha256(data.encode("utf-8")).hexdigest()


class ProfileTest(unittest.TestCase):
    @classmethod
    def create(cls, seed):
        name = "test-" + secrets.token_hex(8)
        report = profile("--profile=small", "--write", f"--seed={seed}", f"--name={name}")
        path = OUTPUT / name
        cls.addClassCleanup(shutil.rmtree, path)
        assert report["written"] and report["output"] == str(path.relative_to(ROOT))
        assert report["bytes"] == sum(f.stat().st_size for f in path.iterdir())
        return path, json.loads((path / "manifest.json").read_text())

    @classmethod
    def setUpClass(cls):
        cls.site_dir, cls.manifest = cls.create(42)

    def rows(self, stream):
        with (self.site_dir / (stream + ".jsonl")).open(encoding="utf-8") as file:
            for line in file:
                yield json.loads(line)

    def test_plans_never_create_files(self):
        for size, counts in {
            "small": (100, 500, 2, 1),
            "medium": (10000, 50000, 20, 5),
            "large": (100000, 500000, 100, 50),
            "enterprise": (1000000, 5000000, 500, 500),
        }.items():
            name = "plan-" + secrets.token_hex(8)
            plan = profile(f"--profile={size}", f"--name={name}")
            self.assertFalse(plan["written"])
            self.assertFalse((OUTPUT / name).exists())
            self.assertEqual(plan["counts"], dict(zip(("pages", "media", "editors", "sites"), counts)))

    def test_reproducibility_and_integrity(self):
        _, second = self.create(42)
        _, changed = self.create(43)
        self.assertEqual(self.manifest, second)
        self.assertNotEqual(self.manifest["streams"]["traffic.jsonl"], changed["streams"]["traffic.jsonl"])
        for stream, stats in self.manifest["streams"].items():
            data = (self.site_dir / stream).read_bytes()
            self.assertEqual(len(data), stats["bytes"])
            self.assertEqual(data.count(b"\n"), stats["rows"])
            self.assertEqual(hashlib.sha256(data).hexdigest(), stats["sha256"])

    def test_limits_and_existing_data(self):
        self.assertIn("overwrite", profile("--write", f"--name={self.site_dir.name}", ok=False))
        self.assertEqual(json.loads((self.site_dir / "manifest.json").read_text()), self.manifest)
        self.assertIn("budget", profile("--write", "--max-mib=1", ok=False))
        for option in ("--name=../test", "--max-mib=999999", "--seed=-2", "--profile=unknown"):
            self.assertTrue(profile("--write", option, ok=False))

    def test_revisions_routes_and_traffic(self):
        site, = self.rows("sites")
        release, = self.rows("releases")
        manifest = release["manifest"]
        self.assertEqual(release["hash"], checksum(manifest, sort_keys=True))
        site_id = site["context"]["scopeId"]
        self.assertEqual(site_id, manifest["siteId"])
        pages = {}
        for page in self.rows("pages"):
            self.assertEqual(page["site_id"], site_id)
            if page["parent_id"] is not None:
                self.assertIn(page["parent_id"], pages)
            pages[page["document_id"]] = page
        self.assertEqual(len(pages), 100)
        self.assertEqual(len(manifest["documents"]), 110)
        authors = {r["id"] for r in self.rows("editors")}
        self.assertEqual(len(authors), 2)
        grants = list(self.rows("grants"))
        self.assertEqual({row["context_key"] for row in grants}, {"site:" + site_id})
        self.assertEqual({g["subject_id"] for g in grants if g["permission"] == "cms.document.write"}, authors)
        self.assertEqual(sum(r["permission"] == "cms.publication.publish" for r in grants), 1)
        history = defaultdict(list)
        for row in self.rows("revisions"):
            doc = row["document"]
            self.assertEqual(row["hash"], checksum(doc))
            self.assertEqual(doc["siteId"], site_id)
            self.assertIn(row["authorId"], authors)
            key = doc["nodeId"], doc["locale"]
            rev = int(doc["revision"][1:])
            history[key].append(rev)
            self.assertEqual(doc["parentId"], pages[key[0]]["parent_id"])
            self.assertEqual(row["current"], manifest["documents"][key[0]][key[1]] == rev)
            blocks = doc["slots"]["main"][1]["slots"]["main"]
            self.assertTrue(2 <= len(blocks) <= 5)
        self.assertEqual(len(history), 200)
        for versions in history.values():
            self.assertTrue(2 <= len(versions) <= 4)
            self.assertEqual(versions, list(range(1, len(versions) + 1)))
        routes = {route["normalized_path"]: route for route in manifest["routes"]}
        self.assertEqual(len(routes), 200)
        self.assertIn("/", routes)
        self.assertIn("/en", routes)
        hot = set(list(pages)[:20])
        requests = list(self.rows("traffic"))
        self.assertEqual(len(requests), 1000)
        self.assertEqual(sum(r["hot"] for r in requests), 800)
        self.assertEqual(sum(r["locale"] == "ru" for r in requests), 750)
        for row in requests:
            route = routes[row["path"]]
            self.assertEqual((route["target"], route["locale"]), (row["target"], row["locale"]))
            self.assertEqual(row["host"], site["host"])
            self.assertEqual(row["hot"], row["target"] in hot)

    def test_project_readers_accept_serialized_documents_and_release(self):
        reader = r"""
        require 'vendor/autoload.php';
        $dir = $argv[1];
        $site = json_decode(file_get_contents($dir.'/sites.jsonl'), true, flags: JSON_THROW_ON_ERROR);
        $scope = Flex\Foundation\Context\ExecutionContext::fromScalarProjection($site['context']);
        $release = json_decode(file_get_contents($dir.'/releases.jsonl'), true, flags: JSON_THROW_ON_ERROR);
        $manifest = Flex\Publication\Data\Manifest::fromArray($release['manifest']);
        if ($manifest->manifestHash !== $release['hash']) {
            throw new RuntimeException('Invalid canonical release hash.');
        }
        foreach (new SplFileObject($dir.'/revisions.jsonl') as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $payload = $row['document'];
            $version = (int) substr($payload['revision'], 1);
            $doc = Flex\Content\Documents\DraftDocument::fromEnvelopeArray(
                $scope, Flex\Content\Documents\NodeKind::Page, $payload, $version
            );
            if ($doc->canonicalHash($payload['revision']) !== $row['hash']) {
                throw new RuntimeException('Invalid canonical document hash.');
            }
        }
        """
        subprocess.run(["scripts/run-qa.sh", "exec", "php", "-r", reader,
                        str(self.site_dir.relative_to(ROOT))], cwd=ROOT, timeout=30, check=True)

    def test_reference_targets_and_reuse(self):
        files = {f["id"]: f for f in self.rows("media")}
        pages = {p["document_id"] for p in self.rows("pages")}
        sections = {(s["nodeId"], s["locale"]) for s in self.rows("sections")}
        self.assertEqual(len(files), 500)
        self.assertEqual(sum(f["visibility"] == "protected" for f in files.values()), 50)
        self.assertEqual(len(sections), 20)
        used = Counter()
        for row in self.rows("references"):
            for ref in row["entries"]:
                target = ref["target"]
                if ref["kind"] == "file":
                    self.assertEqual(files[target]["visibility"], "public")
                    self.assertEqual(files[target]["scopeId"], row["siteId"])
                    used[target] += 1
                elif ref["kind"] == "section":
                    self.assertIn((target, row["locale"]), sections)
                else:
                    self.assertEqual(ref["kind"], "node")
                    self.assertIn(target, pages)
        self.assertGreaterEqual(max(used.values()), 20)


if __name__ == "__main__":
    unittest.main()
