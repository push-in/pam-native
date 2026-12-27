#!/usr/bin/env python3
"""The commit a PAM Native release builds, checked before any job runs.

release.yml runs only by ``workflow_dispatch`` with a version and the full SHA
of a commit on ``main``; it builds every asset from that commit into a draft
GitHub release, and the tag ``vX.Y.Z`` only appears when the draft is
published, with the iOS engine already attached (ADR 0035, #759). Until then
Packagist cannot see the version, so no application can install a release
whose engine is missing.

The release-ref job refuses the run, before anything is built, unless:

- ``version`` is ``X.Y.Z`` and ``commit`` is a full 40-character SHA;
- the checked-out ``HEAD`` is that commit;
- the commit is an ancestor of ``main`` (nothing unreviewed is released);
- the tag ``vX.Y.Z`` exists neither in the clone nor on the remote (a
  published version is never rebuilt);
- ``Protocol::SDK_VERSION`` and a ``## X.Y.Z - YYYY-MM-DD`` section of the
  CHANGELOG, at that commit, both name the version;
- no fragment is left in ``changelog.d/`` at that commit: the version pull
  request folds them into the section (``scripts/changelog-release.py``), and
  one left behind would be missing from the notes of this release.

It writes that CHANGELOG section, the body of the draft, to ``--notes``.

    python3 scripts/release-ref.py --version 1.59.0 --commit <sha> \\
        --main-ref origin/main --remote origin --notes release-notes.md
"""

from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

PROTOCOL = "packages/native/src/Protocol.php"
CHANGELOG = "CHANGELOG.md"
FRAGMENTS = "changelog.d"


class ReleaseRefError(Exception):
    pass


def git(repository: Path, *args: str, check: bool = True) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        ["git", "-C", str(repository), *args],
        check=check,
        capture_output=True,
        text=True,
    )


def show(repository: Path, commit: str, path: str) -> str:
    result = git(repository, "show", f"{commit}:{path}", check=False)
    if result.returncode != 0:
        raise ReleaseRefError(f"{path} is missing at {commit}")
    return result.stdout


def sdk_version(protocol: str) -> str | None:
    match = re.search(r"SDK_VERSION = '([^']*)'", protocol)
    return match.group(1) if match else None


def unfolded_fragments(repository: Path, commit: str) -> list[str]:
    """The ``changelog.d/*.md`` fragments at ``commit``, besides its README."""
    listing = git(repository, "ls-tree", "--name-only", f"{commit}:{FRAGMENTS}", check=False)
    if listing.returncode != 0:
        return []
    return sorted(name for name in listing.stdout.splitlines() if name.endswith(".md") and name != "README.md")


def changelog_section(changelog: str, version: str) -> str | None:
    """The body of the ``## <version> - <date>`` section, without its heading."""
    heading = re.compile(rf"^## {re.escape(version)} - \d{{4}}-\d{{2}}-\d{{2}}$")
    lines = changelog.splitlines()
    for index, line in enumerate(lines):
        if heading.fullmatch(line):
            body: list[str] = []
            for following in lines[index + 1 :]:
                if following.startswith("## "):
                    break
                body.append(following)
            return "\n".join(body).strip() + "\n"
    return None


def resolve(repository: Path, version: str, commit: str, main_ref: str, remote: str) -> str:
    """The release notes of ``version`` at ``commit``; raises ReleaseRefError when it cannot be released."""
    if not re.fullmatch(r"\d+\.\d+\.\d+", version):
        raise ReleaseRefError(f"version must be X.Y.Z without a v prefix: {version!r}")
    if not re.fullmatch(r"[0-9a-f]{40}", commit):
        raise ReleaseRefError(f"commit must be a full 40-character lowercase SHA: {commit!r}")
    if git(repository, "cat-file", "-e", f"{commit}^{{commit}}", check=False).returncode != 0:
        raise ReleaseRefError(f"{commit} is not a commit of this repository")
    head = git(repository, "rev-parse", "HEAD").stdout.strip()
    if head != commit:
        raise ReleaseRefError(f"the checkout is {head}, not {commit}")
    if git(repository, "rev-parse", "--verify", "--quiet", f"{main_ref}^{{commit}}", check=False).returncode != 0:
        raise ReleaseRefError(f"{main_ref} is not available in the clone")
    if git(repository, "merge-base", "--is-ancestor", commit, main_ref, check=False).returncode != 0:
        raise ReleaseRefError(f"{commit} is not on {main_ref}: release only commits of main")

    tag = f"v{version}"
    if git(repository, "rev-parse", "--verify", "--quiet", f"refs/tags/{tag}", check=False).returncode == 0:
        raise ReleaseRefError(f"tag {tag} already exists: a published version is never rebuilt")
    remote_tags = git(repository, "ls-remote", "--tags", remote, f"refs/tags/{tag}", check=False)
    if remote_tags.returncode != 0:
        raise ReleaseRefError(f"cannot list the tags of {remote}: {remote_tags.stderr.strip()}")
    if remote_tags.stdout.strip():
        raise ReleaseRefError(f"tag {tag} already exists on {remote}: a published version is never rebuilt")

    declared = sdk_version(show(repository, commit, PROTOCOL))
    if declared != version:
        raise ReleaseRefError(f"Protocol::SDK_VERSION at {commit} is {declared!r}, not {version!r}")
    notes = changelog_section(show(repository, commit, CHANGELOG), version)
    if notes is None or not notes.strip():
        raise ReleaseRefError(f"{CHANGELOG} at {commit} has no '## {version} - YYYY-MM-DD' section with content")
    left = unfolded_fragments(repository, commit)
    if left:
        paths = ", ".join(f"{FRAGMENTS}/{name}" for name in left)
        raise ReleaseRefError(
            f"{paths} at {commit} not folded into {CHANGELOG}: "
            f"run scripts/changelog-release.py {version} in the version pull request"
        )
    return notes


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--version", required=True)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--main-ref", default="origin/main")
    parser.add_argument("--remote", default="origin")
    parser.add_argument("--notes", required=True, type=Path)
    parser.add_argument("--repository", default=Path.cwd(), type=Path)
    args = parser.parse_args(argv[1:])
    try:
        notes = resolve(args.repository, args.version, args.commit, args.main_ref, args.remote)
    except ReleaseRefError as error:
        print(f"release-ref: {error}", file=sys.stderr)
        return 1
    args.notes.write_text(notes, encoding="utf-8")
    print(f"release-ref: v{args.version} builds {args.commit} (on {args.main_ref}, tag not yet created)")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
