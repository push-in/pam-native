# Native bundle exclusions

Put `.pamignore` in the application root to exclude design references and other
files that do not belong on the device. Both Android and iOS staging use it.

```text
# Exact project-relative files or directories
BASE LAYOUT/
docs/
tests/
```

Directory rules exclude descendants. `config/local.php` excludes only that file,
not `config/local.php.bak`. Blank lines and full-line comments are ignored. Paths
may contain spaces, but must be relative; traversal, absolute paths, wildcards and
negation are rejected. Existing built-in exclusions remain in force.

This is an explicit path list, not gitignore syntax. Avoid shipping reference
assets, secrets, local environment settings and test fixtures. Bundle integrity
hashes cover the resulting staged files as before.

## Release bundles leave the dev packages out

A release bundle (`pam mobile package`, or `pam mobile build` for release) leaves
out what only development needs:

- the packages Composer lists in `vendor/composer/installed.json` under
  `dev-package-names` (everything `require-dev` pulled in, such as PHPUnit and
  its dependencies);
- `phpunit.xml`, `phpunit.xml.dist` and `phpunit.dist.xml` at the root, and the
  test suites they and `autoload-dev` name: every `<directory>` and `<file>` of
  a `<testsuite>` in the first of those files, and every `autoload-dev` path
  (`tests/` in the `pam init` templates). A path that holds or sits inside an
  `autoload` path, `vendor/` or the entry script stays;
- `composer.lock` and the whole `vendor/bin` directory (command-line proxies;
  the device runs none);
- `AGENTS.md` and `CLAUDE.md` at the root (the guides `pam init` writes for
  coding agents);
- the JSON schemas and editor data of the SDK
  (`vendor/pushinbr/pam-native/packages/native/resources`) and its CLI
  launchers (`vendor/pushinbr/pam-native/packages/native/bin`). The launchers
  are removed after the autoloader dump below, because `pam composer` resolves
  its command through them.

`vendor/composer/installed.json` stays, because PAM Native finds the app root
and its plugins through it, but keeps only the runtime packages with their
`name`, `version`, `version_normalized`, `type`, `install-path` and `extra`.
`Composer\InstalledVersions` reads `installed.php`, which the dump below
writes. For a new `pam init --template native` app this takes the staged
bundle from 3,205,550 to 2,944,252 bytes (`installed.json` from 90,345 to
7,427).

The staged copy's autoloader is then written again with
`composer dump-autoload --no-dev --no-scripts --no-plugins`, so it names neither
those packages nor the `autoload-dev` namespaces, and the application's
`composer.json` settings (`optimize-autoloader`, `classmap-authoritative`) apply
as usual. This runs in the staged copy only: the project's `vendor/` stays as it
is. PAM's own Composer (`pam composer`) is used, or `composer` on the `PATH`;
`PAM_NATIVE_COMPOSER` names another program. Composer scripts and plugins do not
run. When `.pamignore` leaves `composer.json` or `vendor/composer/installed.json`
out, the project's copies are staged for the dump only, and whatever the dump
adds is removed again, so ignored files stay out of the bundle. A project with
`vendor/composer/installed.json` but no `composer.json` cannot be packaged for
release.

Debug bundles (`pam dev`, debug builds) keep everything, so tests and
development tools still work there.
A class of a dev package used at run time fails in release as it would after
`composer install --no-dev`: move that package to `require`.
