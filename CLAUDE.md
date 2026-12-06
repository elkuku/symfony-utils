# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```shell
composer check                                  # PHPStan (level 8), PHP CS Fixer check, PHPUnit
vendor/bin/php-cs-fixer fix                     # apply the code style
shellcheck -x -P SCRIPTDIR resources/bin/{install,start,stop,deploy,maintenance} resources/scripts/*   # lint the shell scripts
```

## Dependencies

- Symfony/Doctrine packages are `suggest`ed, not required (only PHP >= 8.5 is). Don't move them to `require`;
  widen the `conflict` ranges in `composer.json` when supporting new major versions.
- The bundle (`src/ElkukuSymfonyUtilsBundle.php`) registers optional parts only when their bundle is there: the Twig
  function with `twig`, the Git profiler panel with `web_profiler`, the admin pages when `admin` is enabled. Keep it so.
- The Flex recipe (elkuku/recipes, `elkuku/symfony-utils/0.10`) registers the bundle and ships default
  `config/packages/elkuku_symfony_utils.yaml` and `config/routes/elkuku_symfony_utils.yaml`. Keep their defaults safe
  (nothing exposed, admin pages off) and in sync with the bundle's options; `recipes:install --force --reset` overwrites them.

## Code style

- PHP CS Fixer `@Symfony` and `@PHP8x5Migration(:risky)` plus: `declare(strict_types=1)` in every file, fully qualified native
  function calls (`\array_map`, `\sprintf`), camelCase test method names.
- PHPUnit fails on notices, warnings and deprecations.

## Scripts

- A Flex recipe in the separate repo [elkuku/recipes](https://github.com/elkuku/recipes) copies every file
  in `resources/bin/` into the project's `bin/`. Adding, renaming or removing a file there needs a matching
  change in `tests/ScriptsTest.php` (it checks the exact file lists and the executable bits), and projects only get
  it with `composer recipes:install elkuku/symfony-utils --force --reset`: keep `resources/bin/` stable.
- `resources/bin/install`, `start`, `stop` and `deploy` are stubs that run the real scripts in `resources/scripts/` from
  the project's `vendor/elkuku/symfony-utils/`, with `SYMFONY_UTILS_PROJECT_DIR` set to the project. Changes to the
  scripts go into `resources/scripts/`; projects get them with `composer update`.
- The `deploy` stub runs a copy of `resources/scripts/deploy`, because `composer install` may replace the package
  during the deploy: a new deploy script takes effect one deploy later.
- `functions.sh` is sourced and `maintenance.php` is required by the project's `public/index.php`: they must not
  be executable. The other scripts must be.
- `maintenance`, `maintenance.php` and the maintenance steps of `deploy` must work without `vendor/` (it is replaced
  during a deploy): plain shell, and plain PHP without Composer packages. That's why the maintenance scripts are
  complete copies in `resources/bin/`, not stubs.
- Each step must be skipped when the project doesn't use it (no Compose file, no migrations, no fixtures).
- Document script behaviour changes in `readme.md`.
