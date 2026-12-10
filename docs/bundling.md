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
  its dependencies), with their `vendor/bin` proxies;
- `phpunit.xml`, `phpunit.xml.dist` and `phpunit.dist.xml` at the root.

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

Debug bundles keep everything, so tests and development tools still work there.
A class of a dev package used at run time fails in release as it would after
`composer install --no-dev`: move that package to `require`.
