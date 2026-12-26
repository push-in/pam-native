- Contributing: a pull request describes its user-visible change in a
  fragment, a new file in `changelog.d/` (see `changelog.d/README.md`),
  instead of adding it on top of `## Unreleased`, so merging one pull request
  no longer leaves the others in conflict on `CHANGELOG.md`. CI refuses a new
  entry written straight into `## Unreleased`. The version pull request runs
  `scripts/changelog-release.py X.Y.Z`, which writes the release's section
  from the fragments as they are written, the newest first. The release
  workflow and `scripts/composer-package.sh validate-tag` refuse a release
  that leaves a fragment behind or has no section for its version.
