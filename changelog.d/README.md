# Changelog fragments

One file per user-visible change, named after its issue or topic
(`changelog.d/android-ime-rotation.md`). The content is the CHANGELOG entry as
a Markdown list item, wrapped like the rest of `CHANGELOG.md`:

```markdown
- **Security:** a signed OTA manifest for an older bundle than the installed
  one is refused.
```

Start a security fix with `**Security:**`. Two pull requests that each add a
fragment never conflict, while two that each add an entry on top of
`## Unreleased` always do, and resolving that conflict reruns the whole CI of
the pull request, macOS included.

The version pull request runs `scripts/changelog-release.py <version>`: it
renames `## Unreleased` in `CHANGELOG.md` to `## <version> - <date>`, appends
the fragments' entries (their security fixes first) and deletes the fragments.
The release workflow (`scripts/release-ref.py`) refuses a release commit whose
`changelog.d/` still has fragments or whose `CHANGELOG.md` has no section for
the version, and so does `scripts/composer-package.sh validate-tag` for a
tag. CI validates the fragments (`--check`) and refuses a pull request
that writes a new entry straight into `## Unreleased` (`--no-new-entries`).
