"""Check new Git commit messages against BracketSmith's Conventional Commits policy."""

import argparse
import json
import re
import subprocess
import sys
from pathlib import Path

TYPES = frozenset(
    "feat fix docs test refactor perf style build ci chore revert".split()
)
HEADER = re.compile(r"([A-Za-z]+)(?:\(([^()]+)\))?(!)?: (\S.*)\Z")
SHA = re.compile(r"[0-9a-f]{40}\Z")
GITHUB_MERGE = re.compile(r"Merge pull request #[1-9][0-9]* from \S+/\S+\Z")
BREAKING_MARKER = re.compile(r"^breaking[ -]change(?=$|:| #)", re.IGNORECASE)
BREAKING = re.compile(r"^BREAKING(?: |-)CHANGE: \S.*\Z")
TRAILER = re.compile(r"^(?:[A-Za-z0-9][A-Za-z0-9-]*|BREAKING CHANGE)(?:: | #)\S")


def validate_message(message, parents=()):
    """Return an error message, or None for valid/exempt messages."""
    lines = message.replace("\r\n", "\n").rstrip("\n").split("\n")
    subject = lines[0]
    # GitHub's default PR merge title is exempt only on a genuine two-parent
    # merge object. The exemption describes message shape, not author identity.
    if len(parents) == 2 and GITHUB_MERGE.fullmatch(subject):
        return None

    if any(ord(char) < 32 or ord(char) == 127 for char in subject):
        return "The subject contains a control character."
    match = HEADER.fullmatch(subject)
    if not match:
        return "Expected type(optional-scope)!: description."
    kind, scope, _, description = match.groups()
    if kind.lower() not in TYPES:
        return "The commit type is not listed in CONTRIBUTING.md."
    if scope is not None and (not scope.strip() or scope != scope.strip()):
        return "The optional scope must be nonempty and trimmed."
    if not description.strip():
        return "The description must be nonempty."
    if len(lines) > 1 and lines[1].strip():
        return "Separate the subject and body or footers with a blank line."

    # General body prose is free-form. Check explicit breaking-change trailers
    # (including the hyphenated synonym), without interpreting ordinary prose
    # as a malformed footer.
    block_start = 2
    for index in range(2, len(lines)):
        line = lines[index]
        if not line.strip():
            block_start = index + 1
        elif BREAKING_MARKER.match(line):
            if not BREAKING.fullmatch(line):
                return "Use uppercase BREAKING CHANGE: followed by a description."
            if index != block_start and not TRAILER.match(lines[block_start]):
                return "Separate the breaking-change footer from the body with a blank line."
    return None


def git(*args):
    return subprocess.check_output(["git", *args], text=True, encoding="utf-8")


def event_range(event_name, event):
    if event_name == "pull_request":
        pr = event["pull_request"]
        base, head = pr["base"]["sha"], pr["head"]["sha"]
    elif event_name == "push" and event["ref"] == "refs/heads/main":
        base, head = event["before"], event["after"]
    else:
        raise ValueError("Unsupported event or ref.")
    for commit in (base, head):
        if not isinstance(commit, str) or not SHA.fullmatch(commit) or commit == "0" * 40:
            raise ValueError("Missing or invalid commit boundary.")
    return base, head


def check_range(base, head):
    commits = git("rev-list", "--reverse", f"{base}..{head}").splitlines()
    failed = False
    for commit in commits:
        parents, message = git(
            "show", "-s", "--encoding=UTF-8", "--format=%P%x00%B", commit
        ).split("\0", 1)
        error = validate_message(message, parents.split())
        if error:
            # Do not echo arbitrary commit messages into workflow logs.
            print(f"Invalid commit {commit}: {error}", file=sys.stderr)
            failed = True
    print(f"Checked {len(commits)} new commit(s).")
    return 1 if failed else 0


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--event-name", required=True)
    parser.add_argument("--event-path", type=Path, required=True)
    args = parser.parse_args()
    try:
        event = json.loads(args.event_path.read_text(encoding="utf-8"))
        return check_range(*event_range(args.event_name, event))
    except (OSError, ValueError, TypeError, KeyError, subprocess.CalledProcessError):
        print("Could not validate the commit range; check the event and Git history.", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
