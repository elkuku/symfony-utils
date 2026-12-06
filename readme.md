# Symfony Utilities

- **Dev environment scripts** for `bin/`, installed by a Flex recipe (see below).
- **Maintenance mode**: a static 503 page during deploys or on demand, with an IP allowlist (see below).
- **A bundle** (see below) with a `/system/info/` endpoint for monitoring, optional About and deploy log pages for admins,
  the deployed commit for templates (`git_commit()`) and a Git panel in the profiler toolbar.
- **`UserAdminBaseCommand`**: an interactive `user-admin` console command. Extend it and implement `getRoles()` and `setRole()`.
  If your user entity has more required fields, override `fillNewUser()` to ask for them when a user is created.
  Needs `symfony/console`, `symfony/security-core`, `doctrine/orm` and `doctrine/doctrine-bundle`.
- **`ControllerBaseTest`**: a smoke test that requests every route of your controllers and checks the status codes.
  Needs `symfony/framework-bundle` and `symfony/browser-kit`.

The package itself only requires PHP 8.5. The packages the bundle and the two classes need are suggested, not required,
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
Set `DEPLOY_GIT_DIR` to the Git repository the code comes from, and `bin/deploy` writes the commit of its `HEAD` to `sha.txt` in the project folder:
the hash, then its author, date (ISO 8601) and subject, one per line.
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

## Bundle

From 0.10, the Flex recipe registers `Elkuku\SymfonyUtils\ElkukuSymfonyUtilsBundle` in `config/bundles.php`.
It replaces [elkuku/kuku-sf-system-tools-bundle](https://github.com/elkuku/SFSystemToolsBundle), see
[Moving from kuku-sf-system-tools-bundle](#moving-from-kuku-sf-system-tools-bundle).
It also adds `config/packages/elkuku_symfony_utils.yaml` with every option at its default (nothing exposed, admin pages
off) and `config/routes/elkuku_symfony_utils.yaml`, which imports `/system/info/` and has the admin routes commented out.
`recipes:install --force --reset` (see [Updating the scripts](#updating-the-scripts)) overwrites these two files too:
check `git diff` afterwards and bring your settings back, e.g. with `git checkout -p config/`.

### Deployed commit

`git_commit()` in Twig returns the full hash of the commit the project runs, or `null` if it is unknown:

```twig
{% if git_commit() %}v {{ git_commit()|slice(0, 7) }}{% endif %}
```

`git_commit_details()` returns its `author`, `date` (ISO 8601) and `subject`, or `null`. E.g. the commit message as a tooltip:

```twig
{% if git_commit() %}
    <span title="{{ git_commit_details().subject ?? '' }}">v {{ git_commit()|slice(0, 7) }}</span>
{% endif %}
```

On a server, it is the commit `bin/deploy` wrote to `sha.txt` (set `DEPLOY_GIT_DIR`, see above). Without `sha.txt`,
e.g. locally, it is read from `.git/` of the project folder or, like Git does, of its nearest parent folder with one
(for an app in a subfolder of the repository; branch refs, `packed-refs`, a detached `HEAD` and worktrees work), and the
details with `git log` (only where Git is installed). A `sha.txt` written before 0.10.1 holds only the hash: the details
come with the next deploy after the update, as the deploy runs the script of the previous version.
In PHP, inject `Elkuku\SymfonyUtils\Git\GitInfo` for `commit()`, `commitDetails()` and `branch()`.
The functions need `symfony/twig-bundle`.

With `symfony/web-profiler-bundle`, the profiler toolbar gets a Git panel: the branch, the commit and the author, date and
message of the commit (`git_commit_details()`).

### System info

```yaml
# config/routes/elkuku_symfony_utils.yaml
elkuku_symfony_utils_info:
  resource: '@ElkukuSymfonyUtilsBundle/config/routes.yaml'
  prefix: /system/info
```

`/system/info/` returns the Symfony and PHP versions as JSON, e.g. for the KuKu project checker. They are hidden (`N/A`)
unless you expose them:

```yaml
# config/packages/elkuku_symfony_utils.yaml
elkuku_symfony_utils:
  expose_sf_version: true
  expose_php_version: true
  expose_db_version: true    # adds db_platform and db_version, needs Doctrine DBAL
  expose_last_deploy: true   # adds last_deploy, read from admin.deploy_log
```

The endpoint is public, so only expose what you are fine with anyone seeing. With everything exposed:

```json
{
  "sf_version": "8.2.0",
  "php_version": "8.5.13",
  "db_platform": "mariadb",
  "db_version": "12.3.4-MariaDB-deb12",
  "last_deploy": {"at": "2026-11-23T15:45:02+00:00", "status": "ok"}
}
```

`db_platform` is one of `mariadb`, `mysql`, `postgresql`, `sqlite`, `sqlserver` or `oracle`, and `db_version` is what the
server reports. Both are `null` if the database can't be reached. `last_deploy` is the newest run of the deploy log:
`at` is its start (`null` if its date line can't be read) and `status` is `ok`, `errors` or `unfinished`; it is `null`
without a deploy log. The keys are left out when not exposed.

### About and deploy log pages

- **About**: cards with the Symfony version and its maintenance dates, PHP settings and extensions, the database
  (platform, server version and whether the configured `serverVersion` matches it, if Doctrine DBAL is installed) and the
  server (host, OS, web server, free disk space, load). Values that need attention are flagged. The output of the `about`
  console command is below, folded.
- **Deploy log**: the runs of `bin/deploy` from its log file. A calendar marks the days with runs in the color of their
  status (deployed, finished with errors, did not finish); next to it are the details of one run, the newest by default:
  when it ran, the other runs of that day, and its output split into the deploy steps, with `[OK]` lines in green and
  errors in red.

They need `symfony/twig-bundle` and `symfony/security-bundle` (and `symfony/console` for the About page).
Enable them in the bundle configuration; all settings are optional:

```yaml
elkuku_symfony_utils:
  admin:
    role: ROLE_ADMIN                                      # who may see the pages
    base_template: base.html.twig                         # needs a "title" and a "body" block
    deploy_log: '%kernel.project_dir%/var/log/deploy.log' # where bin/deploy writes its log
```

Import the routes with the prefix you want:

```yaml
elkuku_symfony_utils_admin:
  resource: '@ElkukuSymfonyUtilsBundle/config/routes/admin.yaml'
  prefix: /system
```

This gives `/system/about` (route `kuku_sf_system_about`) and `/system/logview` (route `kuku_sf_system_logview`).
The pages use Bootstrap 5.3 markup and work in light and dark mode; the deploy log only uses links, no JavaScript.
It takes the query parameters `run` (the run's position in the log, oldest first) and `month` (`Y-m`).

The log is read as runs: a run starts with a line beginning with `>>>===`, followed by a line with the date, and ends
with a line beginning with `<<<===`, as `bin/deploy` writes it. A run without its end line is shown as "did not finish",
and output outside any run is shown on its own.

### Moving from kuku-sf-system-tools-bundle

1. `composer remove elkuku/kuku-sf-system-tools-bundle` and update this package to `^0.10`.
2. Run `composer recipes:install elkuku/symfony-utils --force --reset`, which registers the new bundle and adds its
   config files. Remove `KuKu\SFSystemToolsBundle\KuKuSFSystemToolsBundle` from `config/bundles.php` if it is still there.
3. Move your settings from the old `kuku_sf_system_tools` config into `config/packages/elkuku_symfony_utils.yaml` and your
   route imports into `config/routes/elkuku_symfony_utils.yaml`, then delete the old files. The options and the route
   names stay the same.

## Development

```shell
composer install
composer check   # PHPStan, PHP CS Fixer, PHPUnit
shellcheck -x -P SCRIPTDIR resources/bin/{install,start,stop,deploy,maintenance} resources/scripts/*
```

CI runs these on every push and pull request.
