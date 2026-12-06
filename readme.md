# Symfony Utilities

- **Dev environment scripts** for `bin/`, installed by a Flex recipe (see below).
- **Maintenance mode**: a static 503 page during deploys or on demand, with an IP allowlist (see below).
- **`UserAdminBaseCommand`**: an interactive `user-admin` console command. Extend it and implement `getRoles()` and `setRole()`.
  If your user entity has more required fields, override `fillNewUser()` to ask for them when a user is created.
  Needs `symfony/console`, `symfony/security-core`, `doctrine/orm` and `doctrine/doctrine-bundle`.
- **`ControllerBaseTest`**: a smoke test that requests every route of your controllers and checks the status codes.
  Needs `symfony/framework-bundle` and `symfony/browser-kit`.

The package itself only requires PHP 8.5. The packages the two classes need are suggested, not required,
so a project that only wants the scripts doesn't get Doctrine installed.

## Dev environment scripts

The package ships shell scripts for setting up, running and deploying a Symfony project.
A [Symfony Flex](https://symfony.com/doc/current/setup/flex.html) recipe copies them into the project's `bin/` folder.
`bin/install`, `bin/start`, `bin/stop` and `bin/deploy` are small stubs that run the real scripts from
`vendor/elkuku/symfony-utils/resources/scripts/`, so `composer update` brings their changes to the project.
The maintenance scripts are complete copies, because they must work while `vendor/` is replaced during a deploy:

| Script             | What it does                                                                                                                                             |
|--------------------|----------------------------------------------------------------------------------------------------------------------------------------------------------|
| `bin/install`      | `composer install`, starts the Docker Compose services, runs the Doctrine migrations, loads the fixtures on a fresh database, starts the Symfony server |
| `bin/start`        | Starts the Docker Compose services and the Symfony server                                                                                                |
| `bin/stop`         | Stops the Symfony server and the Docker Compose services                                                                                                 |
| `bin/deploy`       | Runs on the server: removes the prod cache, `composer install --no-dev`, `dump-env prod`, compiles the assets, runs the Doctrine migrations. Set `PHP_BIN`/`COMPOSER_BIN` to use other binaries, `DEPLOY_GIT_DIR` to write `sha.txt`. Runs `bin/deploy.pre`/`bin/deploy.pre-migrate`/`bin/deploy.post` if present. Shows the maintenance page meanwhile |
| `bin/maintenance`  | Turns maintenance mode on (optionally for everyone except some IP addresses) or off, or shows its status                                                |
| `bin/maintenance.php` | The maintenance check for `public/index.php`                                                                                                          |

Each step is skipped when the project doesn't use it (no `compose.yaml`, no Doctrine migrations, no fixtures).
Before migrating, `bin/install` waits up to 30 seconds for the database, so the Docker database service doesn't need a healthcheck.
Fixtures are only loaded when no migration had been run before, because loading them purges the database.

### Prod cache

Before `composer install`, `bin/deploy` removes `var/cache/prod`: the old compiled container may still list bundles of removed packages, which breaks Composer's `cache:clear`.
It first renames the folder to `var/cache/prod.old-<pid>` and then deletes that copy. The rename can't fail halfway, so a request that still writes into the cache doesn't stop the deploy.
If the copy can't be deleted, the deploy shows a warning and goes on; the next deploy removes it.
This runs after `bin/deploy.pre`, so a hook doesn't need to remove the cache itself.

### Server-specific deploy settings

`bin/deploy` uses `php` and `composer` from the `PATH`. If the server needs other binaries (e.g. Plesk with several PHP versions), put them into `bin/deploy.env` in your project. The recipe never touches that file:

```shell
PHP_BIN=/opt/plesk/php/8.5/bin/php
COMPOSER_BIN=/usr/lib/plesk-9.0/composer.phar
```

A deploy without a `.git` folder, e.g. by the Plesk Git extension, can't tell which commit it runs.
Set `DEPLOY_GIT_DIR` to the Git repository the code comes from, and `bin/deploy` writes the commit of its `HEAD` to `sha.txt` in the project folder.
For the Plesk Git extension, this is the bare repository of the site:

```shell
DEPLOY_GIT_DIR="$HOME/git/<project>.git"
```

If the repository can't be read, the deploy shows a warning and goes on. Add `sha.txt` to the project's `.gitignore`.

### Project-specific deploy steps

For steps of your own, add executable scripts to your project's `bin/` folder. The recipe never touches them:

| Script                   | Runs                                                                                      |
|--------------------------|-------------------------------------------------------------------------------------------|
| `bin/deploy.pre`         | before `composer install`, e.g. to back up the database                                   |
| `bin/deploy.pre-migrate` | right before the Doctrine migrations, e.g. to back up the database with a console command |
| `bin/deploy.post`        | after the Doctrine migrations, e.g. to restart workers or warm up caches                  |

They run in the project folder, with `APP_ENV=prod` and the `PHP_BIN` and `COMPOSER_BIN` from `bin/deploy.env` set, so a hook can call the console with `"$PHP_BIN" bin/console`.
`bin/deploy.pre-migrate` runs after `composer install` and the asset compile, even if the project has no migrations.
If a hook fails, or is not executable, the deploy stops with an error.

```shell
#!/bin/bash
# bin/deploy.post
"$PHP_BIN" bin/console messenger:stop-workers
```

### Maintenance mode

While `var/maintenance.lock` exists, every request gets status 503 and a static maintenance page.
To turn it on, require `bin/maintenance.php` at the top of `public/index.php`, before the autoloader:

```php
<?php

use App\Kernel;

require dirname(__DIR__).'/bin/maintenance.php';

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';
```

The check runs before the autoloader, so the page also shows while `bin/deploy` replaces `vendor/`.
It serves `templates/maintenance.html` if the project has one, otherwise a built-in page.
Keep that page self-contained (inline CSS, no files from `public/assets/`): the assets can change during a deploy.

**During deploys.** If `public/index.php` requires `bin/maintenance.php`, `bin/deploy` turns maintenance mode on before
`bin/deploy.pre` and turns it off after `bin/deploy.post`, but only if `bin/console about` works.
If a step fails, the site stays in maintenance mode; fix the problem and run `bin/deploy` again.

**On demand.** Turn it on for a manual change, and let your own IP addresses through to check the site:

```shell
bin/maintenance on 203.0.113.7 192.168.0.0/16 2001:db8::/32
bin/maintenance status
bin/maintenance off
```

The arguments are IPv4 or IPv6 addresses, or CIDR ranges. A new `on` replaces the allowed addresses of the last one.
While maintenance mode is on from `bin/maintenance`, `bin/deploy` leaves it on; turn it off yourself afterwards.
During a deploy, nobody is let through: the application may be half installed.

Only the `REMOTE_ADDR` of the request is compared. `X-Forwarded-For` is ignored, because any client can set it.
Behind a reverse proxy, `REMOTE_ADDR` must already hold the client address (e.g. Apache's `mod_remoteip`, which Plesk sets up),
otherwise allow the proxy's address, which lets everyone through.

### Requirements

The local scripts need the [Symfony CLI](https://symfony.com/download), and Docker with Compose v2 (`docker compose`) if the project has a Compose file. `bin/deploy` only needs PHP and Composer, and Git for `DEPLOY_GIT_DIR`.

`bin/deploy` runs its script from `vendor/`, so the package must be in `require`, not `require-dev`: the deploy installs the dependencies with `--no-dev`.
On the first deploy, when there's no `vendor/` yet, `bin/deploy` runs `composer install --no-dev` before it starts.
On a fresh clone, `bin/install` runs `composer install` first, too.

### Installing the scripts

The recipe lives in a custom Flex endpoint, [elkuku/recipes](https://github.com/elkuku/recipes). Add it to your project's `composer.json`:

```json
"extra": {
    "symfony": {
        "endpoint": [
            "https://api.github.com/repos/elkuku/recipes/contents/index.json?ref=flex/main",
            "flex://defaults"
        ]
    }
}
```

Then install the package, or, if it is already installed, install its recipe:

```shell
composer require elkuku/symfony-utils
# or
composer recipes:install elkuku/symfony-utils
```

Flex asks before overwriting scripts that already exist in `bin/`; add `--force` to replace them.

### Updating the scripts

`bin/install`, `bin/start`, `bin/stop` and `bin/deploy` run the scripts of the installed package, so updating it is enough:

```shell
composer update elkuku/symfony-utils
```

`composer install` may replace the package while `bin/deploy` runs, so `bin/deploy` runs a copy of its script that it makes
before it starts (in `var/`, removed at the end). So a deploy runs the script of the package version that was installed
before it, and a new version of the deploy script takes effect with the deploy after the one that installs it.

Only when the stubs or the maintenance scripts change (the release notes say so), copy them into `bin/` again:

```shell
composer recipes:install elkuku/symfony-utils --force --reset
```

Both options are needed. The recipe only says "copy `resources/bin/`" and rarely changes, so Flex sees it as already
installed and skips it, even with `--force`, while still printing "Files have been reset". `--reset` makes Flex run the
recipe again, and `--force` lets it overwrite the existing scripts. `composer recipes:update` doesn't help for the same reason.

This overwrites every script that comes from this package, so don't edit them in your project. Your own files
(`bin/deploy.env`, `bin/deploy.pre`, `bin/deploy.pre-migrate`, `bin/deploy.post`, `templates/maintenance.html`) are left alone.
Check the result with `git diff` and `git status`; a script removed from the package stays in `bin/` until you delete it.

#### Updating from 0.8 or older

Before 0.9, `bin/` held complete copies of all scripts. Run the `recipes:install` command above once to get the stubs,
and delete `bin/functions.sh`, which only the package scripts use now. If a `bin/deploy.pre` only removes `var/cache/prod`,
delete it too: `bin/deploy` does that itself now.

## Development

```shell
composer install
composer check   # PHPStan, PHP CS Fixer, PHPUnit
shellcheck -x -P SCRIPTDIR resources/bin/{install,start,stop,deploy,maintenance} resources/scripts/*
```

CI runs these on every push and pull request.
