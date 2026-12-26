"""scripts/changelog-release.py: fragments become the release's CHANGELOG section."""

import importlib.util
import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("changelog_release", ROOT / "scripts/changelog-release.py")
assert SPEC is not None and SPEC.loader is not None
MODULE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(MODULE)

FLAT = """# Changelog

## Unreleased

This release keeps the HTTP behaviour of 2.2.28.

- **Security:** an old security entry
  that wraps.
- An old fix.

## 2.2.29 - 2026-12-08

- Released before.
"""

TYPED = """# Changelog

## Unreleased

### Fixed

- An old fix.

## 0.8.5 - 2026-12-09

### Fixed

- Released before.
"""


class ChangelogReleaseTest(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = Path(tempfile.mkdtemp(prefix="pam-changelog-"))
        (self.directory / "changelog.d").mkdir()

    def tearDown(self) -> None:
        shutil.rmtree(self.directory)

    def write(self, name: str, text: str) -> None:
        (self.directory / name).write_text(text, encoding="utf-8")

    def run_release(self, version: str = "2.2.30") -> str:
        self.assertEqual(MODULE.main([version, "--dir", str(self.directory), "--date", "2026-12-10"]), 0)
        return (self.directory / "CHANGELOG.md").read_text(encoding="utf-8")

    def test_flat_changelog_puts_fragments_security_first_above_its_kept_entries(self) -> None:
        self.write("CHANGELOG.md", FLAT)
        self.write("changelog.d/064-help.md", "- `pam help` covers every command.\n")
        self.write("changelog.d/306-host.md", "- **Security:** HTTP/1.1 refuses a duplicated Host.\n")
        self.write("changelog.d/README.md", "How to write a fragment.\n")
        result = self.run_release()
        section = result.split("## 2.2.30 - 2026-12-10\n\n", 1)[1].split("\n## 2.2.29", 1)[0]
        self.assertEqual(
            section,
            "This release keeps the HTTP behaviour of 2.2.28.\n\n"
            "- **Security:** HTTP/1.1 refuses a duplicated Host.\n\n"
            "- `pam help` covers every command.\n\n"
            "- **Security:** an old security entry\n  that wraps.\n"
            "- An old fix.\n",
        )
        self.assertNotIn("## Unreleased", result)
        self.assertIn("## 2.2.29 - 2026-12-08\n\n- Released before.\n", result)
        self.assertEqual([p.name for p in (self.directory / "changelog.d").iterdir()], ["README.md"])

    def test_typed_changelog_groups_fragments_under_their_headings(self) -> None:
        self.write("CHANGELOG.md", TYPED)
        self.write("changelog.d/218.md", "### Fixed\n\n- A new fix.\n")
        self.write("changelog.d/243.md", "### Security\n\n- A new security entry.\n")
        result = self.run_release("0.8.6")
        self.assertIn(
            "## 0.8.6 - 2026-12-10\n\n### Security\n\n- A new security entry.\n\n### Fixed\n\n- An old fix.\n- A new fix.\n\n## 0.8.5",
            result,
        )

    def test_a_heading_in_a_fragment_of_a_flat_changelog_fails(self) -> None:
        # One `### Fixed` fragment would turn the whole flat release into grouped headings.
        self.write("CHANGELOG.md", FLAT)
        self.write("changelog.d/218.md", "### Fixed\n\n- A new fix.\n")
        self.assertEqual(MODULE.main(["--check", "--dir", str(self.directory)]), 1)
        self.assertEqual(MODULE.main(["2.2.30", "--dir", str(self.directory), "--date", "2026-12-10"]), 1)
        self.assertEqual((self.directory / "CHANGELOG.md").read_text(encoding="utf-8"), FLAT)
        self.assertTrue((self.directory / "changelog.d/218.md").exists())
        self.write("CHANGELOG.md", TYPED)
        self.assertEqual(MODULE.main(["--check", "--dir", str(self.directory)]), 0)

    def test_without_unreleased_the_section_goes_above_the_last_release(self) -> None:
        self.write("CHANGELOG.md", "# Changelog\n\n## 2.2.29 - 2026-12-08\n\n- Released before.\n")
        self.write("changelog.d/a.md", "- New.\n")
        result = self.run_release()
        self.assertTrue(result.startswith("# Changelog\n\n## 2.2.30 - 2026-12-10\n\n- New.\n\n## 2.2.29"), result)

    def test_released_sections_come_back_byte_for_byte_from_a_fragment_or_unreleased(self) -> None:
        # The hand-written sections of CHANGELOG.md, as one fragment or left in ## Unreleased,
        # give the same bytes: wrapping, blank lines and entries without one between them stay.
        changelog = (ROOT / "CHANGELOG.md").read_text(encoding="utf-8")
        sections = re.findall(r"^## \d+\.\d+\.\d+ - [\d-]+\n\n(.*?)(?=^## |\Z)", changelog, re.MULTILINE | re.DOTALL)
        flat = [
            body for body in sections
            if all(line.startswith(("- ", "  ")) for line in body.splitlines() if line)
        ][:8]
        self.assertGreaterEqual(len(flat), 5)
        older = "## 0.0.1 - 2026-01-01\n\n- Older.\n"
        for body in flat:
            expected = "# Changelog\n\n## 9.9.9 - 2026-12-10\n\n" + body.rstrip("\n") + "\n\n" + older
            self.write("CHANGELOG.md", "# Changelog\n\n" + older)
            self.write("changelog.d/section.md", body)
            self.assertEqual(self.run_release("9.9.9"), expected)
            self.write("CHANGELOG.md", "# Changelog\n\n## Unreleased\n\n" + body.rstrip("\n") + "\n\n" + older)
            self.assertEqual(self.run_release("9.9.9"), expected)

    def test_nothing_to_release_and_prose_in_a_fragment_fail(self) -> None:
        self.write("CHANGELOG.md", "# Changelog\n\n## 2.2.29 - 2026-12-08\n\n- Released before.\n")
        self.assertEqual(MODULE.main(["2.2.30", "--dir", str(self.directory)]), 1)
        self.write("changelog.d/bad.md", "A sentence that is not an entry.\n")
        self.assertEqual(MODULE.main(["--check", "--dir", str(self.directory)]), 1)
        self.write("changelog.d/bad.md", "### Fixes\n\n- Unknown heading.\n")
        self.assertEqual(MODULE.main(["--check", "--dir", str(self.directory)]), 1)
        self.write("changelog.d/bad.md", "### Fixed\n\n- Known heading.\n")
        self.assertEqual(MODULE.main(["--check", "--dir", str(self.directory)]), 1)  # flat CHANGELOG
        self.write("CHANGELOG.md", TYPED)
        self.assertEqual(MODULE.main(["--check", "--dir", str(self.directory)]), 0)

    def test_two_fragments_never_touch_the_same_file(self) -> None:
        # The point of fragments: two pull requests add different files, so merging
        # one never makes the other conflict, and CHANGELOG.md is not edited by either.
        self.write("CHANGELOG.md", FLAT)
        before = (self.directory / "CHANGELOG.md").read_text(encoding="utf-8")
        self.write("changelog.d/one.md", "- One.\n")
        self.write("changelog.d/two.md", "- Two.\n")
        self.assertEqual((self.directory / "CHANGELOG.md").read_text(encoding="utf-8"), before)
        self.assertEqual(MODULE.main(["--check", "--dir", str(self.directory)]), 0)


class NoNewUnreleasedEntriesTest(unittest.TestCase):
    """CI refuses a pull request that writes its entry on top of ## Unreleased."""

    def setUp(self) -> None:
        self.directory = Path(tempfile.mkdtemp(prefix="pam-changelog-git-"))
        self.git("init", "--quiet")
        self.write("CHANGELOG.md", FLAT)
        self.write("packages/nimbus/CHANGELOG.md", TYPED)
        self.git("add", "--all")
        self.git("commit", "--quiet", "--message", "base")

    def tearDown(self) -> None:
        shutil.rmtree(self.directory)

    def git(self, *args: str) -> None:
        subprocess.run(
            ["git", "-C", str(self.directory), "-c", "user.name=t", "-c", "user.email=t@example.invalid", *args],
            check=True, capture_output=True,
        )

    def write(self, name: str, text: str) -> None:
        path = self.directory / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text, encoding="utf-8")

    def check(self) -> int:
        return MODULE.main(["--no-new-entries", "HEAD", "--dir", str(self.directory)])

    def test_an_entry_on_top_of_unreleased_fails_and_a_fragment_passes(self) -> None:
        self.write("changelog.d/one.md", "- One, as a fragment.\n")
        self.assertEqual(self.check(), 0)
        self.write("CHANGELOG.md", FLAT.replace("- **Security:** an old", "- Two, on top.\n- **Security:** an old", 1))
        self.assertEqual(MODULE.new_entries(self.directory, "HEAD"), {"CHANGELOG.md": ["- Two, on top."]})
        self.assertEqual(self.check(), 1)

    def test_a_reworded_entry_and_the_version_pull_request_pass(self) -> None:
        self.write("CHANGELOG.md", FLAT.replace("- An old fix.", "- An old fix, reworded."))
        self.assertEqual(self.check(), 0)
        self.write("changelog.d/one.md", "- One.\n")
        self.assertEqual(MODULE.main(["2.2.30", "--dir", str(self.directory), "--date", "2026-12-10"]), 0)
        self.assertEqual(self.check(), 0)

    def test_package_changelogs_count_and_a_new_package_does_not(self) -> None:
        self.write("packages/nimbus/CHANGELOG.md", TYPED.replace("- An old fix.\n", "- An old fix.\n- A new fix.\n", 1))
        self.assertEqual(MODULE.new_entries(self.directory, "HEAD"), {"packages/nimbus/CHANGELOG.md": ["- A new fix."]})
        self.assertEqual(self.check(), 1)
        self.git("checkout", "--quiet", "--", "packages/nimbus/CHANGELOG.md")
        self.write("packages/nimbus-new/CHANGELOG.md", "# Changelog\n\n## Unreleased\n\n- First release.\n")
        self.assertEqual(self.check(), 0)

    def test_fragments_go_newest_commit_first(self) -> None:
        # CHANGELOG.md lists the newest change first; a fragment's age is the commit that added it.
        for name, date in (("b-old.md", "2026-12-20T10:00:00Z"), ("a-new.md", "2026-12-21T10:00:00Z"),
                           ("c-new.md", "2026-12-21T10:00:00Z")):
            self.write(f"changelog.d/{name}", f"- {name}\n")
            self.git("add", f"changelog.d/{name}")
            subprocess.run(
                ["git", "-C", str(self.directory), "-c", "user.name=t", "-c", "user.email=t@example.invalid",
                 "commit", "--quiet", "--message", name],
                check=True, capture_output=True, env={**os.environ, "GIT_COMMITTER_DATE": date, "GIT_AUTHOR_DATE": date},
            )
        self.write("changelog.d/z-uncommitted.md", "- z-uncommitted.md\n")
        self.assertEqual(
            [p.name for p in MODULE.newest_first(MODULE.fragments(self.directory))],
            ["z-uncommitted.md", "a-new.md", "c-new.md", "b-old.md"],
        )
        result = MODULE.main(["2.2.30", "--dir", str(self.directory), "--date", "2026-12-22"])
        self.assertEqual(result, 0)
        self.assertIn(
            "## 2.2.30 - 2026-12-22\n\nThis release keeps the HTTP behaviour of 2.2.28.\n\n- z-uncommitted.md\n\n- a-new.md\n\n- c-new.md\n\n- b-old.md\n\n"
            "- **Security:** an old",
            (self.directory / "CHANGELOG.md").read_text(encoding="utf-8"),
        )

    def test_a_merge_commit_dates_its_fragments_from_the_merge(self) -> None:
        def commit(message: str, date: str, *args: str) -> None:
            subprocess.run(
                ["git", "-C", str(self.directory), "-c", "user.name=t", "-c", "user.email=t@example.invalid",
                 *args, "--quiet", "--message", message],
                check=True, capture_output=True, env={**os.environ, "GIT_COMMITTER_DATE": date, "GIT_AUTHOR_DATE": date},
            )
        # A branch written on the 20th, merged with a merge commit on the 22nd, after a squash on the 21st.
        self.git("checkout", "--quiet", "-b", "feature")
        self.write("changelog.d/a-merged-last.md", "- a-merged-last.md\n")
        self.git("add", "--all")
        commit("feature", "2026-12-20T10:00:00Z", "commit")
        self.git("checkout", "--quiet", "-")
        self.write("changelog.d/b-squashed.md", "- b-squashed.md\n")
        self.git("add", "--all")
        commit("squash", "2026-12-21T10:00:00Z", "commit")
        commit("merge feature", "2026-12-22T10:00:00Z", "merge", "--no-ff", "feature")
        self.assertEqual(
            [p.name for p in MODULE.newest_first(MODULE.fragments(self.directory))],
            ["a-merged-last.md", "b-squashed.md"],
        )

    def test_an_unknown_base_fails(self) -> None:
        self.assertEqual(MODULE.main(["--no-new-entries", "no-such-ref", "--dir", str(self.directory)]), 1)


if __name__ == "__main__":
    unittest.main()
