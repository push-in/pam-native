- App size (epic #702): release builds no longer package the `AGENTS.md`
  and `CLAUDE.md` guides that `pam init` writes for coding agents, the SDK's
  seven CLI launchers (`packages/native/bin`) or the repository's
  `ci/quarantine.txt`, none of which the device reads. The launchers are
  still staged while the release autoloader is written, because
  `pam composer` resolves its command through them, and removed right after;
  `ci/` leaves the Composer dist. Debug bundles (`pam dev`) are unchanged.
  The empty-app benchmark APK (arm64, pam 2.2.43) goes from 9,319,742 to
  9,302,372 bytes (board #1251).
