- Fixed (board #945): `pam dev` on Android stopped with "cannot bind hot
  reload server on 127.0.0.1:<port>: Address already in use (another `pam
  dev`?)" when no other session was running. The host port is the app's
  device port, 39100-39899, which lies inside the Linux ephemeral range, so
  any outgoing connection on the computer can hold it. Without
  `PAM_NATIVE_ANDROID_DEV_PORT`, `pam dev` and `dev:serve` now listen on a
  free port the OS picks when that one is taken, print it, and point
  `adb reverse` at it (the device port does not change). A port set through
  `PAM_NATIVE_ANDROID_DEV_PORT`, or `dev:serve` with
  `PAM_NATIVE_DEV_NO_ADB=1`, still stops with the error, which now says the
  port is taken by another program and what to do.
