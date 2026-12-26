# Changelog fragments

One file per user-visible change, named after its issue or topic
(`changelog.d/android-ime-rotation.md`). The content is the CHANGELOG entry as
a Markdown list item, wrapped at 78 columns like the rest of `CHANGELOG.md`:

```markdown
- **Security:** a signed OTA manifest for an older bundle than the installed
  one is refused.
```

Start a security fix with `**Security:**`. A change with two or more entries
keeps them in one fragment, a blank line between two entries. Do not edit
`CHANGELOG.md`, and never a section that was already released. Two pull
requests that each add a fragment never conflict, while two that each add an
entry on top of `## Unreleased` always do, and resolving that conflict reruns
the whole CI of the pull request, macOS included.

The version pull request runs `scripts/changelog-release.py <version>`: it
writes the `## <version> - <date>` section of `CHANGELOG.md` and deletes the
fragments. Each fragment's text goes in as it is, the newest first (by the
commit that added it), and fragments that start with a security fix above the
rest. Entries still under a `## Unreleased` heading go below the fragments.
The release workflow (`scripts/release-ref.py`) refuses a release commit whose
`changelog.d/` still has fragments or whose `CHANGELOG.md` has no section for
the version, and so does `scripts/composer-package.sh validate-tag` for a
tag. CI validates the fragments (`--check`) and refuses a pull request
that writes a new entry straight into `## Unreleased` (`--no-new-entries`).
