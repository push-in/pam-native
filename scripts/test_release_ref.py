from __future__ import annotations

import contextlib
import importlib.util
import io
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("pam_release_ref", ROOT / "scripts" / "release-ref.py")
assert SPEC is not None and SPEC.loader is not None
REF = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(REF)

CHANGELOG = """# Changelog

## 1.59.0 - 2026-12-16

- Release process: the tag appears with the release.
- iOS: something else.

## 1.58.0 - 2026-12-15

- iOS: the host template no longer declares messaging.
"""


def protocol(version: str) -> str:
    return f"<?php\n\nfinal class Protocol\n{{\n    public const SDK_VERSION = '{version}';\n}}\n"


class ReleaseRefTest(unittest.TestCase):
    """Each case runs against a real clone of a throwaway "origin" repository."""

    def setUp(self) -> None:
        self.directory = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.directory, ignore_errors=True)
        self.origin = self.directory / "origin"
        self.run_git(self.directory, "init", "--quiet", "--initial-branch=main", str(self.origin))
        self.released = self.commit(self.origin, "1.58.0", "# Changelog\n\n" + CHANGELOG[CHANGELOG.index("## 1.58.0"):])
        self.run_git(self.origin, "tag", "v1.58.0", self.released)
        self.candidate = self.commit(self.origin, "1.59.0", CHANGELOG)
        self.clone = self.directory / "clone"
        self.run_git(self.directory, "clone", "--quiet", "--no-tags", str(self.origin), str(self.clone))
        self.run_git(self.clone, "checkout", "--quiet", "--detach", self.candidate)

    def run_git(self, cwd: Path, *args: str) -> str:
        return subprocess.run(
            ["git", "-c", "user.name=t", "-c", "user.email=t@example.invalid", *args],
            cwd=cwd,
            check=True,
            capture_output=True,
            text=True,
        ).stdout.strip()

    def commit(self, repository: Path, version: str, changelog: str) -> str:
        (repository / "packages" / "native" / "src").mkdir(parents=True, exist_ok=True)
        (repository / "packages" / "native" / "src" / "Protocol.php").write_text(protocol(version))
        (repository / "CHANGELOG.md").write_text(changelog)
        self.run_git(repository, "add", "-A")
        self.run_git(repository, "commit", "--quiet", "-m", f"release: {version}")
        return self.run_git(repository, "rev-parse", "HEAD")

    def resolve(self, version: str = "1.59.0", commit: str | None = None) -> str:
        return REF.resolve(self.clone, version, commit or self.candidate, "origin/main", "origin")

    def assertRefused(self, message: str, **kwargs: str) -> None:
        with self.assertRaises(REF.ReleaseRefError) as raised:
            self.resolve(**kwargs)
        self.assertIn(message, str(raised.exception))

    def test_a_main_commit_with_matching_version_and_changelog_is_released(self) -> None:
        notes = self.resolve()
        self.assertEqual(notes, "- Release process: the tag appears with the release.\n- iOS: something else.\n")

    def test_the_cli_writes_the_draft_body(self) -> None:
        notes = self.directory / "notes.md"
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            code = REF.main(
                ["release-ref.py", "--version", "1.59.0", "--commit", self.candidate,
                 "--repository", str(self.clone), "--notes", str(notes)]
            )
        self.assertEqual(code, 0)
        self.assertTrue(notes.read_text().startswith("- Release process:"))

    def test_the_cli_fails_without_writing_notes(self) -> None:
        notes = self.directory / "notes.md"
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            code = REF.main(
                ["release-ref.py", "--version", "1.58.0", "--commit", self.released,
                 "--repository", str(self.clone), "--notes", str(notes)]
            )
        self.assertEqual(code, 1)
        self.assertFalse(notes.exists())

    def test_a_v_prefix_or_prerelease_version_is_refused(self) -> None:
        self.assertRefused("version must be X.Y.Z", version="v1.59.0")
        self.assertRefused("version must be X.Y.Z", version="1.59.0-rc.1")

    def test_a_short_or_symbolic_commit_is_refused(self) -> None:
        self.assertRefused("full 40-character", commit=self.candidate[:12])
        self.assertRefused("full 40-character", commit="main")
        self.assertRefused("full 40-character", commit=self.candidate.upper())

    def test_an_unknown_commit_is_refused(self) -> None:
        self.assertRefused("is not a commit", commit="0" * 40)

    def test_the_checkout_must_be_the_commit(self) -> None:
        self.run_git(self.clone, "checkout", "--quiet", "--detach", self.released)
        self.assertRefused("the checkout is")

    def test_a_commit_off_main_is_refused(self) -> None:
        self.run_git(self.clone, "checkout", "--quiet", "-b", "feature", self.candidate)
        (self.clone / "extra.txt").write_text("unreviewed")
        self.run_git(self.clone, "add", "extra.txt")
        self.run_git(self.clone, "commit", "--quiet", "-m", "unreviewed")
        branch = self.run_git(self.clone, "rev-parse", "HEAD")
        self.assertRefused("is not on origin/main", commit=branch)

    def test_an_existing_remote_tag_is_refused(self) -> None:
        # The clone has no tags (--no-tags), so only ls-remote can see it.
        self.run_git(self.clone, "checkout", "--quiet", "--detach", self.released)
        self.assertRefused("already exists on origin", version="1.58.0", commit=self.released)

    def test_an_existing_local_tag_is_refused(self) -> None:
        self.run_git(self.clone, "tag", "v1.59.0", self.candidate)
        self.assertRefused("tag v1.59.0 already exists:")

    def test_a_tag_created_on_the_remote_after_the_clone_is_refused(self) -> None:
        self.run_git(self.origin, "tag", "v1.59.0", self.candidate)
        self.assertRefused("already exists on origin")

    def test_an_unreachable_remote_fails_closed(self) -> None:
        self.run_git(self.clone, "remote", "set-url", "origin", str(self.directory / "missing"))
        self.assertRefused("cannot list the tags of origin")

    def test_sdk_version_must_match(self) -> None:
        self.assertRefused("SDK_VERSION", version="1.59.1")

    def test_changelog_section_must_exist(self) -> None:
        commit = self.commit(self.origin, "1.60.0", CHANGELOG)
        self.run_git(self.clone, "fetch", "--quiet", "origin")
        self.run_git(self.clone, "checkout", "--quiet", "--detach", commit)
        self.assertRefused("no '## 1.60.0 - YYYY-MM-DD' section", version="1.60.0", commit=commit)

    def commit_fragments(self, *names: str) -> str:
        fragments = self.origin / "changelog.d"
        fragments.mkdir(exist_ok=True)
        for name in names:
            (fragments / name).write_text("- iOS: a change.\n")
        self.run_git(self.origin, "add", "-A")
        self.run_git(self.origin, "commit", "--quiet", "-m", "fragments")
        commit = self.run_git(self.origin, "rev-parse", "HEAD")
        self.run_git(self.clone, "fetch", "--quiet", "origin")
        self.run_git(self.clone, "checkout", "--quiet", "--detach", commit)
        return commit

    def test_a_fragment_left_in_changelog_d_is_refused(self) -> None:
        commit = self.commit_fragments("README.md", "ios-timers.md", "android-ime.md")
        self.assertRefused(
            "changelog.d/android-ime.md, changelog.d/ios-timers.md at "
            f"{commit} not folded into CHANGELOG.md: run scripts/changelog-release.py 1.59.0",
            commit=commit,
        )

    def test_changelog_d_with_only_its_readme_is_released(self) -> None:
        commit = self.commit_fragments("README.md")
        self.assertIn("- iOS: something else.", self.resolve(commit=commit))

    def test_an_unreleased_heading_is_not_a_release_section(self) -> None:
        self.assertIsNone(REF.changelog_section("# Changelog\n\n## Unreleased\n\n- x\n", "1.59.0"))
        self.assertIsNone(REF.changelog_section("## 1.59.0\n\n- no date\n", "1.59.0"))
        self.assertIsNone(REF.changelog_section("## 1.59.01 - 2026-12-16\n\n- x\n", "1.59.0"))

    def test_the_section_stops_at_the_next_heading(self) -> None:
        self.assertEqual(REF.changelog_section(CHANGELOG, "1.58.0"), "- iOS: the host template no longer declares messaging.\n")


if __name__ == "__main__":
    unittest.main()
