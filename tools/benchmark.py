#!/usr/bin/env python3
"""Paired cold/clean/warm comparison on isolated copies (not a CI timing gate)."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import statistics
import subprocess
import tempfile
import time

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("--php", default="php")
parser.add_argument("--baseline", required=True, help="Installed v0.8.1 Composer proxy")
parser.add_argument("--candidate", required=True, help="Installed candidate Composer proxy")
parser.add_argument("--corpus", required=True, help="Project containing src and tests")
parser.add_argument("--output", required=True)
parser.add_argument("--repetitions", type=int, default=7)
parser.add_argument("--target", default="8.4")
parser.add_argument("--paths", nargs="+", default=["src", "tests"])
args = parser.parse_args()
corpus = Path(args.corpus).resolve()
proxies = {key: str(Path(value).resolve()) for key, value in
           (("baseline", args.baseline), ("candidate", args.candidate))}
paths = sorted(str(p.relative_to(corpus)) for folder in args.paths
               for p in (corpus / folder).rglob("*.php") if p.is_file() and not p.is_symlink())


def hashes(root):
    return {path: hashlib.sha256((root / path).read_bytes()).hexdigest() for path in paths}


if args.repetitions < 7 or not paths:
    parser.error("At least seven repetitions and a non-empty corpus are required")
if any(Path(folder).is_absolute() or ".." in Path(folder).parts for folder in args.paths):
    parser.error("Corpus paths must be relative")
original = hashes(corpus)
results = []
report = {"php": subprocess.check_output([args.php, "--version"], text=True).splitlines()[0],
          "platform": os.name, "corpus": corpus.name, "hashes": original, "runs": results,
          "target": args.target, "paths": args.paths, "proxies": proxies,
          "versions": {role: subprocess.check_output([args.php, proxy, "--version"], text=True)
                       for role, proxy in proxies.items()}}


def save():
    Path(args.output).write_text(json.dumps(report, indent=2))


for rep in range(args.repetitions):
    for mode in ("core", "safe", "legacy"):
        pair = {}
        for version in (("baseline", "candidate") if rep % 2 == 0 else ("candidate", "baseline")):
            with tempfile.TemporaryDirectory(prefix="bsm-benchmark-") as directory:
                root = Path(directory)
                for path in paths:
                    destination = root / path
                    destination.parent.mkdir(parents=True, exist_ok=True)
                    shutil.copyfile(corpus / path, destination)
                assert hashes(root) == original
                flags = ["--core"] if mode == "core" else ["--full", "--target-php=" + args.target]
                if mode == "legacy":
                    flags += ["--preset=bracketsmith-legacy", "--allow-risky"]
                cmd = [args.php, proxies[version], *flags, "--output=json", *args.paths]
                record = {"rep": rep, "mode": mode, "version": version, "flags": flags}
                def run(phase, extra=(), env=None):
                    start = time.perf_counter()
                    proc = subprocess.run(cmd + list(extra), cwd=root, env=env,
                                          capture_output=True, timeout=180)
                    record[phase] = {"seconds": time.perf_counter() - start, "exit": proc.returncode,
                                     "response": json.loads(proc.stdout)}
                    if proc.returncode:
                        raise RuntimeError(f"{phase}: {proc.stderr!r} {proc.stdout!r}")
                run("cold")
                pair[version] = hashes(root)
                record["output_hashes"] = pair[version]
                run("clean", ["--check"])
                assert hashes(root) == pair[version]
                if mode != "core" and os.name == "posix":
                    with tempfile.TemporaryDirectory(prefix=".bsm-benchmark-cache-", dir=Path.home()) as cache:
                        env = dict(os.environ, XDG_CACHE_HOME=cache)
                        run("cache_cold", ["--cache"], env)
                        run("cache_warm", ["--cache", "--check"], env)
                        assert record["cache_cold"]["response"]["result"]["cache"] == {"status": "miss", "write": "stored"}
                        assert record["cache_warm"]["response"]["result"]["cache"] == {"status": "hit", "write": "not_requested"}
                        assert hashes(root) == pair[version]
                results.append(record)
                save()
                print(rep, mode, version, record["cold"]["seconds"], flush=True)
        assert pair["baseline"] == pair["candidate"], f"Byte mismatch: {rep} {mode}"
        assert hashes(corpus) == original
report["medians"] = {f"{mode}/{version}/{phase}": statistics.median(
    r[phase]["seconds"] for r in results if r["mode"] == mode and r["version"] == version and phase in r)
    for mode in ("core", "safe", "legacy") for version in proxies
    for phase in ("cold", "clean", "cache_cold", "cache_warm")
    if any(r["mode"] == mode and r["version"] == version and phase in r for r in results)}
save()

report["comparison"] = {}
for mode in ("core", "safe", "legacy"):
    for phase in ("cold", "clean", "cache_cold", "cache_warm"):
        pair = {}
        for version in proxies:
            samples = [r[phase]["seconds"] for r in results
                       if r["mode"] == mode and r["version"] == version and phase in r]
            if samples:
                med = statistics.median(samples)
                pair[version] = {"median": med, "mad": statistics.median(abs(v - med) for v in samples),
                                 "min": min(samples), "max": max(samples), "count": len(samples)}
        if len(pair) == 2:
            baseline, candidate = pair["baseline"]["median"], pair["candidate"]["median"]
            pair["delta_seconds"] = candidate - baseline
            pair["delta_percent"] = (candidate / baseline - 1) * 100
            pair["material_regression"] = candidate > baseline * 1.10 and candidate - baseline > 0.100
            report["comparison"][f"{mode}/{phase}"] = pair
report["memory"] = {"php_managed_peak": None, "rss": None, "reason": "Not measured by the wall-clock harness."}
save()
