- **Security:** the hot reload server of `pam dev`, `dev:serve` and `ios:dev`
  answers only the session's debug app. It used to serve the project's sources
  and `vendor/` to anyone on 127.0.0.1: a web page after DNS rebinding,
  another local account, and a process holding the port while `pam dev` was
  down could serve its own `index.php` to the debug app. Each session now has
  a random token that the CLI hands to the app outside HTTP (`adb shell
  run-as` on Android, the simulator's data container on iOS); requests carry
  an HMAC signature over a nonce, the method and the request-target, answers
  an HMAC proof the app checks before using them, and a foreign `Host` (421),
  any `Origin` or `Sec-Fetch-*` header (403) or a bad, replayed or moved
  signature (401) is refused. `PAM_NATIVE_DEV_TOKEN` fixes the token for
  setups that deliver it themselves (`PAM_NATIVE_DEV_NO_ADB=1`). Debug apps
  installed before this change need a reinstall (`pam dev`) (board #112).
