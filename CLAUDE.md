# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```shell
composer check                                  # PHPStan (level 8), PHP CS Fixer check, PHPUnit
vendor/bin/php-cs-fixer fix                     # apply the code style
shellcheck -x -P SCRIPTDIR resources/bin/*      # lint the shell scripts
```

## Dependencies

- Symfony/Doctrine packages are `suggest`ed, not required (only PHP >= 8.5 is). Don't move them to `require`;
  widen the `conflict` ranges in `composer.json` when supporting new major versions.

## Code style

- PHP CS Fixer `@Symfony` and `@PHP8x5Migration(:risky)` plus: `declare(strict_types=1)` in every file, fully qualified native
  function calls (`\array_map`, `\sprintf`), camelCase test method names.
- PHPUnit fails on notices, warnings and deprecations.

## resources/bin scripts

- A Flex recipe in the separate repo [elkuku/recipes](https://github.com/elkuku/recipes) copies every file
  in `resources/bin/` into the project's `bin/`. Adding, renaming or removing a script needs a matching
  change in that recipe, and in `tests/ScriptsTest.php` (it checks the exact file list and the executable bits).
- `functions.sh` is sourced and `maintenance.php` is required by the project's `public/index.php`: they must not
  be executable. The other scripts must be.
- `maintenance`, `maintenance.php` and the maintenance steps of `deploy` must work without `vendor/` (it is replaced
  during a deploy): plain shell, and plain PHP without Composer packages.
- Each step must be skipped when the project doesn't use it (no Compose file, no migrations, no fixtures).
- Document script behaviour changes in `readme.md`.
