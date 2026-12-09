# Contributing

Pull requests are welcome — bug fixes, features, documentation, translations.

One boundary: the Microsoft Graph transport under `src/Vendor/Solvetus/Missivus/` is vendored
**unchanged** from [missivus-matomo](https://github.com/Solvetus/missivus-matomo). Fixes to it go
upstream there first, never here.

Translations are made on [translate.wordpress.org](https://translate.wordpress.org/), and the
plugin package carries none. `languages/` holds the Portuguese, French, Spanish and Italian
translations made before that (AI-produced and reviewed by a person, not by native speakers of every
language): the `.po` files are the source to import there, and the `.mo` files are compiled from
them. Once the plugin is on translate.wordpress.org, corrections go there.

No CLA or DCO is required to contribute.

## Running the checks

The plugin itself has zero Composer dependencies; `composer.json` at the repo root is a dev-only
harness for tests and linting. Docker is all you need. CI runs the same commands:

```
tests/check.sh static          # vendor manifest, version numbers, lint
tests/check.sh unit 8.4        # PHPUnit, on PHP 8.3, 8.4 or 8.5
tests/check.sh phpcs           # WordPress Coding Standards
tests/gate/run.sh 8.4 latest   # real WordPress and WooCommerce: does any error leak?
```

They test the last commit. Put `MISSIVUS_TREE=worktree` in front to include uncommitted files.

`missivus.php` and `uninstall.php` must parse on PHP 7.4, so that an old PHP gets a notice and not a
fatal error. Everything else may use PHP 8.3.
