import contextlib
import io
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

from check_commits import check_range, event_range, validate_message


class MessageTests(unittest.TestCase):
    def test_valid_messages(self):
        cases = [
            "feat: support another option",
            "FIX(parser): preserve nested expressions",
            "docs: update README",
            "refactor(cli/format): extract a helper",
            "chore(merge): integrate fixes",
            "revert: undo a change",
            "feat!: change the public contract",
            "fix(api)!: remove a deprecated method",
            "feat: add a mode\n\nExplain the reasoning.\n\nAnother paragraph.",
            "fix: resolve a race\n\nReviewed-by: A\nRefs #12",
            "feat: change API\n\nBody.\n\nBREAKING CHANGE: migrate settings",
            "feat: change API\n\nBREAKING-CHANGE: migrate settings\nMore details.",
            "feat: change API\n\nRefs #12\nBREAKING CHANGE: migrate settings",
            "docs: document behavior\r\n\r\nBody.\r\n",
        ]
        for message in cases:
            with self.subTest(message=message):
                self.assertIsNone(validate_message(message))

    def test_invalid_messages(self):
        cases = [
            "",
            "Update README",
            "feature: add something",
            "fix(parser) missing colon",
            "fix:missing space",
            "fix: ",
            "feat(): empty scope",
            "feat( ): empty scope",
            "feat( cli): untrimmed scope",
            "fix: add\x1b[31mcontrol codes",
            "feat! (api): bad prefix",
            "fix: description\nbody immediately",
            "fix: description\n\nBreaking Change: incorrect case",
            "fix: description\n\nBREAKING CHANGE:",
            "fix: description\n\nBREAKING CHANGE #12",
            "fix: description\n\nBody.\nBREAKING CHANGE: no blank line",
            "fixup! fix: temporary change",
            "squash! feat: temporary change",
            "Merge pull request #3 from owner/branch",
        ]
        for message in cases:
            with self.subTest(message=message):
                self.assertIsNotNone(validate_message(message))

    def test_only_actual_two_parent_github_merge_is_exempt(self):
        title = "Merge pull request #3 from owner/branch"
        self.assertIsNone(validate_message(title + "\n\nPR title", ["a", "b"]))
        self.assertIsNotNone(validate_message(title, ["a"]))
        self.assertIsNotNone(validate_message(title, ["a", "b", "c"]))
        self.assertIsNotNone(validate_message("Merge branch 'feature'", ["a", "b"]))


class EventTests(unittest.TestCase):
    def test_pr_range(self):
        a, b = "a" * 40, "b" * 40
        self.assertEqual(
            (a, b),
            event_range("pull_request", {"pull_request": {"base": {"sha": a}, "head": {"sha": b}}}),
        )

    def test_main_push_range(self):
        a, b = "a" * 40, "b" * 40
        self.assertEqual(
            (a, b),
            event_range("push", {"ref": "refs/heads/main", "before": a, "after": b}),
        )

    def test_invalid_range_fails_closed(self):
        for base, ref in [
            ("0" * 40, "refs/heads/main"),
            ("HEAD", "refs/heads/main"),
            ("a" * 40, "refs/tags/v0.6.0"),
        ]:
            with self.subTest(base=base, ref=ref), self.assertRaises(ValueError):
                event_range("push", {"ref": ref, "before": base, "after": "b" * 40})


class GitRangeTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.cwd = Path.cwd()
        os.chdir(self.temp.name)
        self.addCleanup(os.chdir, self.cwd)
        self.git("init", "-b", "main")
        self.git("config", "user.name", "Validator Test")
        self.git("config", "user.email", "validator@example.invalid")
        self.git("config", "commit.gpgsign", "false")
        self.base = self.commit("Old history is not linted")

    def git(self, *args):
        return subprocess.check_output(["git", *args], text=True, stderr=subprocess.PIPE).strip()

    def commit(self, message):
        self.git("commit", "--allow-empty", "-m", message)
        return self.git("rev-parse", "HEAD")

    def validate(self, base, head):
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            return check_range(base, head)

    def test_legacy_history_is_ignored(self):
        head = self.commit("docs: update documentation")
        self.assertEqual(0, self.validate(self.base, head))

    def test_every_new_commit_is_checked(self):
        self.commit("not a conventional commit")
        head = self.commit("fix: a valid subsequent commit")
        self.assertEqual(1, self.validate(self.base, head))

    def test_pr_base_advancement_is_not_linted(self):
        self.git("checkout", "-b", "feature")
        head = self.commit("feat: add functionality")
        self.git("checkout", "main")
        advanced_base = self.commit("An old-style base commit")
        self.assertEqual(0, self.validate(advanced_base, head))

    def test_merge_does_not_hide_invalid_branch_commits(self):
        self.git("checkout", "-b", "feature")
        self.commit("not a conventional commit")
        self.git("checkout", "main")
        self.git("merge", "--no-ff", "-m", "Merge pull request #3 from owner/feature", "feature")
        self.assertEqual(1, self.validate(self.base, self.git("rev-parse", "HEAD")))

    def test_empty_range_is_valid(self):
        self.assertEqual(0, self.validate(self.base, self.base))


if __name__ == "__main__":
    unittest.main()
