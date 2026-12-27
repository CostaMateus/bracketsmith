#!/usr/bin/env python3
"""Compare installed packages on disposable source copies, without executing PHP source."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import tempfile


def digest(file):
    return hashlib.sha256(file.read_bytes()).hexdigest()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--baseline", required=True)
    parser.add_argument("--candidate", required=True)
    parser.add_argument("--corpus", required=True)
    parser.add_argument("--output", required=True)
    parser.add_argument("--paths", nargs="+", default=["src", "tests"])
    parser.add_argument("--target", default="8.4")
    args = parser.parse_args()
    corpus = Path(args.corpus).resolve()
    if any(Path(p).is_absolute() or ".." in Path(p).parts for p in args.paths):
        parser.error("Paths must be relative to the corpus")
    paths = sorted({p.relative_to(corpus) for folder in args.paths
                    for p in (corpus / folder).rglob("*.php") if p.is_file() and not p.is_symlink()})
    if not paths:
        parser.error("Empty corpus")
    def hashes(root):
        return {str(p): digest(root / p) for p in paths}
    original = hashes(corpus)
    proxies = {role: str(Path(getattr(args, role)).resolve()) for role in ("baseline", "candidate")}
    report = {"source": str(corpus), "input": original,
              "runtime": subprocess.check_output([args.php, "-v"], text=True).splitlines()[0],
              "versions": {role: subprocess.check_output([args.php, proxy, "--version"], text=True)
                           for role, proxy in proxies.items()},
              "normalization": ["human diagnostic message (codes and all other fields retained)"],
              "modes": {}}
    def normalize(value):
        if isinstance(value, dict):
            return {k: normalize(v) for k, v in value.items()
                    if not (k == "message" and "code" in value and "severity" in value)}
        if isinstance(value, list):
            return [normalize(v) for v in value]
        return value
    for mode, flags in (("core", ["--core"]),
                        ("safe", ["--full", "--target-php=" + args.target]),
                        ("legacy", ["--full", "--preset=bracketsmith-legacy", "--allow-risky", "--target-php=" + args.target])):
        pair = {}
        for role, proxy in proxies.items():
            with tempfile.TemporaryDirectory(prefix="bs-compare-") as temporary:
                root = Path(temporary)
                for path in paths:
                    (root / path).parent.mkdir(parents=True, exist_ok=True)
                    shutil.copyfile(corpus / path, root / path)
                assert hashes(root) == original
                phases = []
                for operation in (["--check"], ["--dry-run"], [], ["--check"]):
                    before = hashes(root)
                    cp = subprocess.run([args.php, proxy, *flags, *operation, "--output=json", *args.paths],
                                        cwd=root, capture_output=True, timeout=180)
                    output = json.loads(cp.stdout)
                    after = hashes(root)
                    if operation:
                        assert before == after, "Preview changed source"
                    phases.append({"operation": operation, "exit": cp.returncode,
                                   "report": normalize(output), "stderr_bytes": len(cp.stderr), "hashes": after})
                assert phases[2]["exit"] == 0 and phases[3]["exit"] == 0
                pair[role] = phases
        report["modes"][mode] = {"equal": pair["baseline"] == pair["candidate"], "results": pair}
    assert hashes(corpus) == original
    report["equal"] = all(m["equal"] for m in report["modes"].values())
    Path(args.output).write_text(json.dumps(report, indent=2))
    return 0 if report["equal"] else 1


if __name__ == "__main__":
    raise SystemExit(main())
