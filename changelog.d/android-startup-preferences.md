- Android: a cold start no longer makes the main thread wait for
  SharedPreferences. The appearance mode and the text scale files start
  loading on the bundle install's thread when the process starts, instead of
  on the first read from `attachBaseContext` and `launchRuntime`, where the
  main thread slept up to 65 ms for the loader thread while the install's
  threads were being created. Android 12 and later no longer read the
  appearance mode in `attachBaseContext` at all: the system applies the
  per-app night mode there (board #1357).
