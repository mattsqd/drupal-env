# Drupal Env

A platform agnostic tool to develop Drupal websites locally. Integrates into an existing project or start from scratch. A wrapper around other tools, like Lando, to speed up the creation of a local environment and provide tooling.

Features:

* CLI commands to configure your environment with the version of tools you want (PHP version choice, Apache or Nginx, etc)
* CLI commands to provide optional personal developer tools (Phpmyadmin, Mailhog, etc)
* Shortcuts to tools, like `drush`, to interact with the current environment instead of needing to calling a third party application (`lando drush`, `ddev drush`)
* Create additional environments quickly to test or code review without destroying your development environment
* Ability to update to new versions of this tool by taking advantage of Drupal core scaffolding tools, all tools are committed to your environment and alterable, not stuck in the `vendor/` directory.

Learn more and get started by visiting the [Wiki](https://github.com/mattsqd/drupal-env/wiki).

## Customizing with hooks

Sites customize drupal-env only through hooks in `RoboFile.php`, which is scaffolded once and never overwritten. Hooks can check the active environment with `$this->localEnvName()`. Commands live in the `denv:` group (every developer) and the `denv-admin:` group (changes committed files, so affects everyone).

Run code before or after a command, for every environment:

```php
/**
 * @hook pre-command denv:local-init
 */
public function preLocalInit(\Consolidation\AnnotatedCommand\CommandData $commandData): void
{
}

/**
 * @hook post-command denv:local-init
 */
public function postLocalInit($result, \Consolidation\AnnotatedCommand\CommandData $commandData): void
{
}
```

Run code for one environment only:

```php
/**
 * @hook post-command denv:local-init
 */
public function postLocalInitDdev($result, \Consolidation\AnnotatedCommand\CommandData $commandData): void
{
    if ($this->localEnvName() === 'ddev') {
        $this->_exec('ddev describe');
    }
}
```

Replace a command for one environment, handling the others with the environment's own method (only the first registered replacement runs):

```php
/**
 * @hook replace-command denv:local-reqs
 */
public function replaceLocalReqs(\Symfony\Component\Console\Style\SymfonyStyle $io): \Robo\ResultData
{
    if ($this->localEnvName() === 'ddev') {
        return new \Robo\ResultData(0);
    }
    return new \Robo\ResultData($this->localEnv()->reqs($io) ? 0 : 1);
}
```

Environment-backed commands call these methods of the active environment (`DrupalEnv\Environment\Environment`) or of an optional feature interface it implements (`DrupalEnv\Environment\Feature`). If the environment lacks an optional feature, the command says so and exits non-zero, and flows such as `denv:local-init` skip that step.

| Command | Method | Feature |
|---|---|---|
| `denv:local-reqs` | `reqs()` | required |
| `denv:local-init` | `rebuild()`, then `afterInit()` | required |
| `denv:db-backup` | `dbBackup()` | required (default: drush dump) |
| `denv:db-restore` | `dbRestore()` | required (default: drush dump) |
| `denv:db-delete` | `dbDelete()` | required (default: drush dump) |
| `denv-admin:local-setup` | `isSetUp()` | required |
| `denv-admin:local-config` | `config()` | required |
| `denv-admin:local-services-required` | `servicesRequired()` | required |
| `denv-admin:local-services-optional` | `servicesOptional()` | required |
| `denv:local-duplicate` | `duplicate()` | `SupportsDuplicate` |
| `denv:local-urls` | `urls()` | `SupportsUrls` |
| `denv:local-personal-services` | `personalServices()` | `SupportsPersonalServices` |
| `denv:xdebug-toggle-on-by-default` | `xdebugToggleOnByDefault()` | `SupportsXdebugOnByDefault` |
| `denv:xdebug-toggle-drush` | `xdebugToggleDrush()` | `SupportsXdebugDrush` |
| `denv:xdebug-toggle-always-connect` | `xdebugToggleAlwaysConnect()` | `SupportsXdebugAlwaysConnect` |
| `denv-admin:solr-config` | `solrConfig()` | `SupportsSolrConfig` |

Replacing a shared flow (such as `denv:local-init` or `denv-admin:local-setup`) or a command that doesn't depend on the environment (such as `denv:site-install`) replaces it for every environment at once.

## Config split groups and capturing config changes from updates

A config split group is the set of [config splits](https://www.drupal.org/project/config_split) that are active together on one environment, such as `local` or `production`.

- `./robo.sh denv-admin:config-splits` asks which environments the site has, which splits each one uses and which is the default, then writes `denvConfigSplits.php` to the project root. If it's missing, it also adds a sample `[web-root]/sites/default/settings.config_split.php`, where you choose the group for each remote environment. Commit both. It never overwrites an existing `settings.config_split.php`.
- `./robo.sh denv:config-split-group [<group>]` switches your local group, then runs `denv:site-update`. Without a group, it lists the groups. `--reset` goes back to the default, `--no-update` only switches. Your choice is kept in `denvActiveSplit.txt`, which isn't committed.

`./robo.sh denv:config-update-capture` captures the config changes that update hooks make, for every group:

1. It checks that `composer.lock` is up to date and installed, that the site is installed with no pending database updates, and that config is in sync and committed.
2. On the current code, it imports each group's config and backs up its database with `denv:db-backup`.
3. It updates code with `--composer` (default `composer update`), or with commands you choose with `--ask`.
4. For each group, it restores the backup with `denv:db-restore`, runs `updatedb`, saves the changed config again so its values and key order match the config schema, and exports config. It fails if a group changes config that an earlier group exported differently.
5. It deletes the backups, puts the site back on the group it started on and runs `denv:site-update`. The exported config is staged in git for review.

- `--stop` stops after the backups, so you can update code yourself. Then run `--continue` to capture, or `--abort` to put the database back and delete the backups. The backups and state are kept in `.config-update-capture/` until then.
- If anything fails, the database is put back how it started. If it can't be, the backups are kept as if stopped, so `--continue` or `--abort` still works.
- While it runs, the cache is kept in the database (appended to `settings.local.php`), so each backup restores its own cache.
- Without `denvConfigSplits.php`, it captures the site once, as a single group, without switching splits.
- It only acts on the active local environment. `--env` naming any other environment is refused.

## Upgrading from 2.x

3.0 changes how drupal-env is organized. In short:

- The commands moved into `vendor/`. The 2.x copies in `RoboEnv/Robo/Plugin/Commands/` (`CommonTrait.php`, `DdevCommands.php`, and so on) are no longer used.
- There is one command set, `denv:` and `denv-admin:`, for every environment. `common:site-update` is now `denv:site-update`, `ddev:init` and `lando:init` are now `denv:local-init`, and so on.
- Customize with hooks in `RoboFile.php` instead of editing copies of the commands.
- On the first `composer install` after upgrading, drupal-env checks your site. If it finds committed 2.x copies, code using the 2.x class names, or 2.x command names, it stops Composer, deletes nothing, and lists what to change. Fix the list and run `composer install` again to finish the cleanup.

The full upgrade guide, with the rename table, is in the release notes: https://github.com/mattsqd/drupal-env/releases/tag/3.0.0
