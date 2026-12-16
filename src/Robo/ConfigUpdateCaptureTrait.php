<?php

namespace DrupalEnv\Robo;

use Composer\InstalledVersions;
use DrupalEnv\ConfigSplit\ConfigSplitGroups;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Helpers for denv:config-update-capture.
 *
 * Used by a command class that extends \Robo\Tasks and uses DenvTrait.
 *
 * Without config split groups (no denvConfigSplits.php), the capture runs
 * once with the group null: no split is switched, and there is no conflict
 * check between groups.
 */
trait ConfigUpdateCaptureTrait
{

    /**
     * How to run composer without ./composer.sh, which needs vendor to work.
     */
    protected ?string $composerBin = null;

    /**
     * Get robo starting again after a composer command failed part way.
     *
     * Composer may stop after removing packages but before writing the
     * autoloader, for example on a failed patch. Every ./robo.sh, ./composer.sh
     * and ./drush.sh then fails on a missing file, including the restore.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     *
     * @return void
     */
    protected function captureRepairAutoloader(SymfonyStyle $io): void
    {
        if ($this->composerBin === null || $this->taskExec('./robo.sh --version')->printOutput(false)->run()->wasSuccessful()) {
            return;
        }
        $io->note('The failed update left vendor without a working autoloader, writing it again.');
        // Reported by the restore that follows if this does not fix it.
        $this->_exec("$this->composerBin dump-autoload");
    }

    /**
     * Where denv:config-update-capture keeps its backups and state.
     */
    const CAPTURE_DIR = '.config-update-capture';

    /**
     * What denv:config-update-capture --continue needs from --stop.
     */
    const CAPTURE_STATE_FILE = self::CAPTURE_DIR . '/state.json';

    /**
     * Check the site can be captured, then back up each split group.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     *
     * @return array
     *    The groups, their backup IDs and the config directories.
     *
     * @throws \Exception
     */
    protected function captureBackups(SymfonyStyle $io): array
    {
        // Otherwise the update would also pick up composer.json changes that
        // were never locked.
        try {
            $this->execOrFail('./composer.sh validate --no-check-all --no-check-publish');
        } catch (\Exception $e) {
            throw new \Exception('composer.json is not valid or composer.lock is out of date with it, fix that and commit the result before capturing updates.', 0, $e);
        }
        $io->info('composer.lock is up to date.');
        // So the backups are taken on the locked code. Otherwise the update
        // would also install what is missing, and its update hooks would be
        // captured as if the update made them.
        try {
            $this->execOrFail('./composer.sh install');
        } catch (\Exception $e) {
            throw new \Exception('composer install fails on the current code, fix that before capturing updates.', 0, $e);
        }
        $io->info('Installed code matches composer.lock.');
        // Drush may exit non-zero when it cannot bootstrap, so only the output
        // is checked.
        $bootstrap = $this->taskExec('./drush.sh status --field=bootstrap 2>/dev/null')->printOutput(false)->run();
        if (trim($bootstrap->getMessage()) !== 'Successful') {
            throw new \Exception('Drupal is not installed, install the site on the current code before capturing updates.');
        }
        $io->info("Drupal is installed");
        // Otherwise updb on the new code would also run these, and their
        // config changes would be captured as if the new code made them.
        $pending = json_decode($this->execOrFail('./drush.sh updatedb:status --format=json 2>/dev/null', false) ?: '[]', true);
        if ($pending) {
            $names = array_map(fn($update) => "{$update['module']}: {$update['update_id']}", $pending);
            throw new \Exception("Database updates are pending on the current code, run ./drush.sh updb, export and commit any config changes before capturing updates:\n" . implode("\n", $names));
        }
        $io->info("No database updates are pending.");
        // Importing each group would otherwise overwrite unexported changes.
        $this->assertConfigInSync('Config differs from the sync directory, export or import it before capturing updates');
        $io->info("Config is clean / in sync.");
        // Kept, since drush may not bootstrap on the new code before updb.
        $config_dirs = $this->configDirs();
        if ($this->execOrFail('git status --porcelain -- ' . $this->pathspec($config_dirs)) !== '') {
            throw new \Exception('Commit or stash changes in ' . implode(', ', $config_dirs) . ' before capturing updates.');
        }
        $io->info("No un-committed config changes are present.");

        // Null without config split groups: one group, no split switching.
        $start = ConfigSplitGroups::isConfigured() ? ConfigSplitGroups::current() : null;
        $state = [
            // First, so its backup can put the site back how it started.
            'groups' => $start === null ? [null] : array_values(array_unique([$start, ...array_keys(ConfigSplitGroups::groups())])),
            'start_group' => $start,
            'ids' => [],
            'backed_up' => [],
            'config_dirs' => $config_dirs,
            // Set once the database is backed up as it started.
            'before_id' => null,
        ];
        foreach ($state['groups'] as $group) {
            $state['ids'][$group ?? ''] = $group === null ? 'config-update-capture-' . date('YmdHis') : "config-update-capture-$group-" . date('YmdHis');
        }
        if (!is_dir(self::CAPTURE_DIR)) {
            mkdir(self::CAPTURE_DIR);
        }
        try {
            // Persist cache in the database until cleanup, so each backup holds
            // its own cache. Redis, memcache and APCu are not restored with a
            // backup and would keep another database's cache, and drush cr
            // after each restore can fail on new code before updb has run.
            $this->captureDatabaseCache($io, true);
            // Checked again now that config is read from the database. The
            // first check may have read a stale cache, such as Redis.
            $this->assertConfigInSync("Config differs from the sync directory once the site's own cache is not used, export or import it before capturing updates");
            // Before any import, so a failed one can be undone.
            $io->section('Back up the database before importing config');
            $before_id = 'config-update-capture-' . date('YmdHis') . '-before';
            $this->captureDbStep('backup', $before_id);
            $state['before_id'] = $before_id;
            foreach ($state['groups'] as $group) {
                $io->section('Back up ' . $this->captureGroupLabel($group) . ' on the current code');
                if ($group !== null) {
                    ConfigSplitGroups::setCurrent($group);
                }
                // Import twice like a deploy does, since modules enabled by a
                // split can change config imported along with them.
                $this->execOrFail('./drush.sh cim -y');
                $this->execOrFail('./drush.sh cim -y');
                // Otherwise the difference would be exported in the second
                // phase as if an update hook made it.
                $this->assertConfigInSync(ucfirst($this->captureGroupLabel($group)) . "'s config does not import cleanly, fix it before capturing updates");
                $this->captureDbStep('backup', $state['ids'][$group ?? '']);
                $state['backed_up'][] = $group;
            }
        } catch (\Throwable $e) {
            if ($this->captureRestoreAfterFailure($io, $state, 'The database is back to how it was before the capture.')) {
                $this->captureCleanup($io, $state);
            } else {
                $this->captureKeepBackups($io, $state, "Fix the problem, then put the database back and delete the backups with:\n"
                    . './robo.sh denv:config-update-capture --abort');
            }
            throw $e;
        }
        return $state;
    }

    /**
     * Restore each split group's backup, run updb and export its config.
     *
     * Fails if a group changes config that an earlier group already exported
     * differently.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     * @param array $state
     *    From captureBackups().
     *
     * @return void
     *
     * @throws \Exception
     */
    protected function captureUpdateHooks(SymfonyStyle $io, array $state): void
    {
        $pathspec = $this->pathspec($state['config_dirs']);
        foreach ($state['groups'] as $group) {
            $io->section('Run update hooks for ' . $this->captureGroupLabel($group));
            if ($group !== null) {
                ConfigSplitGroups::setCurrent($group);
            }
            $this->captureDbStep('restore', $state['ids'][$group ?? '']);
            $this->execOrFail('./drush.sh updb -y');
            // Otherwise config that update hooks saved without using the
            // schema would be exported in a form that importing it changes.
            $this->execOrFail('./drush.sh php:script ' . escapeshellarg($this->captureScriptPath('resave-config.php')));
            $this->execOrFail('./drush.sh cex -y');
            $this->assertConfigInSync(ucfirst($this->captureGroupLabel($group)) . "'s exported config does not match its database, check how its splits are configured");
            // Earlier groups are staged, so unstaged changes to tracked files
            // are ones this group exported differently.
            $conflicts = $group === $state['groups'][0] ? '' : $this->execOrFail("git diff --name-only -- $pathspec", false);
            if ($conflicts !== '') {
                throw new \Exception("The '$group' split group changed config that an earlier group already exported:\n$conflicts");
            }
            // git add fails on a pathspec that matches nothing, such as a
            // split folder with no config.
            $existing = array_filter($state['config_dirs'], 'is_dir');
            if ($existing) {
                $this->execOrFail('git add -A -- ' . $this->pathspec($existing));
            }
        }
    }

    /**
     * Update the site on the split group it started on, after captureCleanup().
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     *
     * @return void
     *
     * @throws \Exception
     */
    protected function captureFinish(SymfonyStyle $io): void
    {
        $io->section(ConfigSplitGroups::isConfigured() ? "Update the site on the '" . ConfigSplitGroups::current() . "' split group it started on" : 'Update the site');
        $this->execOrFail('./robo.sh denv:site-update');
        $io->success('Config changes from update hooks are staged in git, review them with: git diff --cached');
    }

    /**
     * Restore the database as it was before the capture imported config.
     *
     * Without that backup, the capture failed before importing anything.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     * @param array $state
     *    From captureBackups().
     *
     * @return void
     *
     * @throws \Exception
     */
    protected function captureRestoreStart(SymfonyStyle $io, array $state): void
    {
        $start = $state['start_group'];
        $io->section($start === null ? 'Return the site to how it started' : "Return the site to the '$start' split group it started on");
        $this->captureSetStartGroup($io, $state);
        if (isset($state['before_id'])) {
            $this->captureDbStep('restore', $state['before_id']);
        } elseif (in_array($start, $state['backed_up'], true)) {
            // State saved by a version without before_id.
            $this->captureDbStep('restore', $state['ids'][$start ?? '']);
        }
    }

    /**
     * Restore the starting split group after a failure, without hiding it.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     * @param array $state
     *    From captureBackups().
     * @param string $note
     *    Shown once the database is restored.
     *
     * @return bool
     *    False if the database could not be restored.
     */
    protected function captureRestoreAfterFailure(SymfonyStyle $io, array $state, string $note): bool
    {
        try {
            $this->captureRestoreStart($io, $state);
            $io->note($note);
            return true;
        } catch (\Throwable $restore_error) {
            // The original failure is thrown by the caller.
            $io->error("Could not put the database back how it started: {$restore_error->getMessage()}");
            return false;
        }
    }

    /**
     * Keep the backups when the database could not be put back.
     *
     * Saves the state as if stopped, so --abort and --continue can use the
     * backups, and says so. A dump based restore drops the database before
     * loading, so its backup may be the only copy left.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     * @param array $state
     *    From captureBackups().
     * @param string $next
     *    How to go on from here.
     *
     * @return void
     */
    protected function captureKeepBackups(SymfonyStyle $io, array $state, string $next): void
    {
        if (!is_file(self::CAPTURE_STATE_FILE)) {
            if (!is_dir(self::CAPTURE_DIR)) {
                mkdir(self::CAPTURE_DIR);
            }
            file_put_contents(self::CAPTURE_STATE_FILE, json_encode($state, JSON_PRETTY_PRINT));
        }
        $io->warning('The backups are kept in ' . self::CAPTURE_DIR . ", since the database could not be put back. $next");
    }

    /**
     * Switch back to the split group the site started on.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     * @param array $state
     *    From captureBackups().
     *
     * @return void
     */
    protected function captureSetStartGroup(SymfonyStyle $io, array $state): void
    {
        $start = $state['start_group'];
        // Without config split groups, no split was switched.
        if ($start === null) {
            return;
        }
        // Only said once, when it changes.
        if (ConfigSplitGroups::current() !== $start) {
            $io->info("Switched back to the '$start' split group it started on.");
        }
        // Without a denvActiveSplit.txt file when it started on the default.
        ConfigSplitGroups::setCurrent($start === ConfigSplitGroups::default() ? null : $start);
    }

    /**
     * Delete the backups and state, go back to the starting split group and
     * the site's own cache backend.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     * @param array $state
     *    From captureBackups().
     *
     * @return void
     */
    protected function captureCleanup(SymfonyStyle $io, array $state): void
    {
        $this->captureSetStartGroup($io, $state);
        foreach ($state['backed_up'] as $group) {
            // A failed delete does not stop the cleanup.
            $this->runStep('denv:db-delete', [$state['ids'][$group ?? ''], '--dir=' . self::CAPTURE_DIR]);
        }
        if (isset($state['before_id'])) {
            $this->runStep('denv:db-delete', [$state['before_id'], '--dir=' . self::CAPTURE_DIR]);
        }
        if (is_dir(self::CAPTURE_DIR)) {
            $this->_deleteDir(self::CAPTURE_DIR);
        }
        $this->captureDatabaseCache($io, false);
    }

    /**
     * Start and end of what captureDatabaseCache() appends.
     *
     * The same as DrupalEnvCommandsBase::append() would use.
     */
    const CAPTURE_SETTINGS_MARKERS = [
        "\n// Appended to by config:update-capture.\n\n",
        "\n// End of appended content by config:update-capture.\n",
    ];

    /**
     * Cache in the database during a capture, or go back to the site's own.
     *
     * Database backups otherwise do not restore the cache when it is kept in
     * Redis or memcache, leaving the site with the cache of another database.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     * @param bool $enable
     *    True to cache in the database, false to remove that again.
     *
     * @return void
     *
     * @throws \Exception
     *    When enabling, if settings.local.php is not loaded or the cache is
     *    still not in the database.
     */
    protected function captureDatabaseCache(SymfonyStyle $io, bool $enable): void
    {
        // The web root as DrupalEnvCommandsBase::append() finds it.
        $composer_json = json_decode(file_get_contents('composer.json'), true);
        $web_root = trim($composer_json['extra']['drupal-scaffold']['locations']['web-root'] ?? 'web', '/');
        $file = "$web_root/sites/default/settings.local.php";
        // settings.drupal_env.php creates and loads it only on local
        // environments, so it exists once drush has bootstrapped.
        if (!is_file($file)) {
            if ($enable) {
                throw new \Exception("$file is needed to cache in the database during the capture, it is only loaded on local environments.");
            }
            return;
        }
        [$start, $end] = self::CAPTURE_SETTINGS_MARKERS;
        $original = file_get_contents($file);
        // Removed first, so it is never appended twice.
        $contents = preg_replace('/' . preg_quote($start, '/') . '.*?' . preg_quote($end, '/') . '/s', '', $original);
        if ($enable) {
            // Read on the host, so the absolute path works.
            $snippet = preg_replace('/^<\?php\s*/', '', file_get_contents(InstalledVersions::getInstallPath('mattsqd/drupal-env') . '/scripts/settings.cache-database.php'));
            $contents .= $start . $snippet . $end;
        } elseif ($contents === $original) {
            return;
        }
        $io->section($enable ? 'Cache in the database during the capture' : "Go back to the site's own cache backend");
        file_put_contents($file, $contents);

        // Clear what the backend now in use has from before. drush cr builds
        // the container from code, so a stale cached one does not matter.
        if (!$this->taskExec('./drush.sh cr')->run()->wasSuccessful()) {
            if ($enable) {
                throw new \Exception('Could not clear the cache after switching to the database cache.');
            }
            // Likely new code on a database that has not been updated yet.
            $io->warning('Could not clear the cache. Revert the code or run ./drush.sh updb, then ./drush.sh cr.');
            return;
        }
        if ($enable) {
            // Check that nothing loaded after the appended settings changed
            // the cache again.
            $backend = $this->execOrFail('./drush.sh php:script ' . escapeshellarg($this->captureScriptPath('cache-backend.php')) . ' 2>/dev/null', false);
            if ($backend !== 'cache.backend.database') {
                throw new \Exception("The cache is still in '$backend', check that nothing after the appended settings in $file changes the cache.");
            }
        }
    }

    /**
     * The state saved by denv:config-update-capture --stop.
     *
     * @return array|null
     *    Null when no capture is stopped.
     */
    protected function captureState(): ?array
    {
        return is_file(self::CAPTURE_STATE_FILE) ? json_decode(file_get_contents(self::CAPTURE_STATE_FILE), true) : null;
    }

    /**
     * How messages name a split group.
     *
     * @param string|null $group
     *    Null without config split groups.
     *
     * @return string
     */
    protected function captureGroupLabel(?string $group): string
    {
        return $group === null ? 'the site' : "the '$group' split group";
    }

    /**
     * Back up or restore a database with denv:db-*, throwing if it fails.
     *
     * @param string $action
     *    backup or restore.
     * @param string $id
     *
     * @return void
     *
     * @throws \Exception
     */
    protected function captureDbStep(string $action, string $id): void
    {
        if (!$this->runStep("denv:db-$action", [$id, '--dir=' . self::CAPTURE_DIR])) {
            throw new \Exception("Command failed: denv:db-$action $id --dir=" . self::CAPTURE_DIR);
        }
    }

    /**
     * The path of a drupal-env script, for ./drush.sh php:script.
     *
     * Relative to the project root, so it also works where drush runs in a
     * container.
     *
     * @param string $name
     *    The file name in drupal-env's scripts folder.
     *
     * @return string
     */
    protected function captureScriptPath(string $name): string
    {
        $path = InstalledVersions::getInstallPath('mattsqd/drupal-env') . '/scripts/' . $name;
        $script = realpath($path) ?: $path;
        $root = realpath(ConfigSplitGroups::projectRoot()) ?: ConfigSplitGroups::projectRoot();
        // Outside the project root, for example a symlinked path repository,
        // only the absolute path can work.
        return str_starts_with($script, $root . '/') ? substr($script, strlen($root) + 1) : $script;
    }

    /**
     * Quote paths for a git pathspec.
     *
     * @param string[] $paths
     *
     * @return string
     */
    protected function pathspec(array $paths): string
    {
        return implode(' ', array_map('escapeshellarg', $paths));
    }

    /**
     * Ask for commands that update code and run them, one at a time.
     *
     * A failed command is reported and the choice is offered again, so a typo
     * does not throw away the backups taken so far.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     *
     * @return void
     */
    protected function askUpdateCommands(SymfonyStyle $io): void
    {
        $presets = [
            'a' => './composer.sh update',
            'b' => './composer.sh update "drupal/core-*" --with-all-dependencies',
        ];
        // Only show information, so the choice is offered again afterwards.
        $reports = [
            'c' => './composer.sh outdated',
            'd' => './composer.sh audit',
        ];
        while (true) {
            $choice = $io->choice('How should code be updated?', [
                'a' => "Everything: {$presets['a']}",
                'b' => "Core: {$presets['b']}",
                'c' => "See packages with updates: {$reports['c']}",
                'd' => "See packages with security advisories: {$reports['d']}",
                'e' => 'Your own command, run from the project root',
            ], 'a');
            if (isset($reports[$choice])) {
                // Both exit non-zero when they find something, so the exit
                // code is not a failure.
                $this->taskExec($reports[$choice])->run();
                continue;
            }
            $failed = false;
            try {
                $command = $this->composerCommand($presets[$choice] ?? (string) $io->ask('Command, starting with composer update or composer require (or ./composer.sh)'));
                if (!$this->taskExec($command)->run()->wasSuccessful()) {
                    $io->error("Command failed: $command");
                    $failed = true;
                    // So the next command can run.
                    $this->captureRepairAutoloader($io);
                }
            } catch (\InvalidArgumentException $e) {
                $io->error($e->getMessage());
                $failed = true;
            }
            // Default to another go when this one did not do anything.
            if (!$io->confirm('Run another command?', $failed)) {
                break;
            }
        }
    }

    /**
     * Validate a composer update or require command.
     *
     * @param string $command
     *    Starting with composer or ./composer.sh, then update or require.
     *
     * @return string
     *    The command, starting with ./composer.sh.
     *
     * @throws \InvalidArgumentException
     *    When it is not a single composer update or require command.
     */
    protected function composerCommand(string $command): string
    {
        // Composer must run in the environment, so `composer` becomes
        // ./composer.sh. require is allowed to change version constraints.
        $command = preg_replace('/^(?:\.\/composer\.sh|composer)\s+(update|require)(?=\s|$)/', './composer.sh $1', trim($command), 1, $count);
        if ($count === 0) {
            throw new \InvalidArgumentException('The command must start with composer update or composer require (or ./composer.sh).');
        }
        // Only the one composer command may run.
        if (strpbrk($command, '&|;') !== false) {
            throw new \InvalidArgumentException('The command must not contain &, | or ;.');
        }
        return $command;
    }

    /**
     * Make composer fail when a patch does not apply, on composer-patches 1.x.
     *
     * 1.x only warns about a failed patch unless this is set, so the update
     * would be captured without the patch. 2.x always fails.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     *
     * @throws \Exception
     */
    protected function exitOnPatchFailure(SymfonyStyle $io): void
    {
        $composer_json = json_decode(file_get_contents('composer.json'), true);
        if (($composer_json['extra']['composer-exit-on-patch-failure'] ?? false) === true) {
            return;
        }
        $lock = is_file('composer.lock') ? json_decode(file_get_contents('composer.lock'), true) : [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
            if ($package['name'] === 'cweagans/composer-patches' && str_starts_with(ltrim($package['version'], 'v'), '1.')) {
                $io->note('cweagans/composer-patches is on 1.x, setting extra.composer-exit-on-patch-failure so a failed patch stops the update.');
                $this->execOrFail('./composer.sh config --json extra.composer-exit-on-patch-failure true');
                // extra is part of the lock's hash, so the lock is now out of
                // date, which the next capture would refuse.
                $this->execOrFail('./composer.sh update --lock');
                return;
            }
        }
    }

    /**
     * The config sync directory and every config split's folder.
     *
     * Read from the site, since the sync directory is set in settings.php and
     * split folders in each split's config.
     *
     * @return string[]
     *    Paths relative to the project root.
     *
     * @throws \Exception
     *
     * @see scripts/config-dirs.php
     */
    protected function configDirs(): array
    {
        // Only the paths are printed to stdout, notices go to stderr.
        $dirs = $this->execOrFail('./drush.sh php:script ' . escapeshellarg($this->captureScriptPath('config-dirs.php')) . ' 2>/dev/null', false);
        if ($dirs === '') {
            throw new \Exception('Could not determine the config directories from the site.');
        }
        return array_values(array_unique(explode("\n", $dirs)));
    }

    /**
     * Config that differs between the database and the sync directory.
     *
     * @return string
     *    One config name per line, empty when in sync.
     *
     * @throws \Exception
     */
    protected function configDiff(): string
    {
        // Only the names are printed to stdout, notices go to stderr.
        return $this->execOrFail('./drush.sh config:status --format=list 2>/dev/null', false);
    }

    /**
     * Throw an exception if config differs from the sync directory.
     *
     * @param string $message
     *    Shown before the config that differs.
     *
     * @return void
     *
     * @throws \Exception
     */
    protected function assertConfigInSync(string $message): void
    {
        $diff = $this->configDiff();
        if ($diff !== '') {
            throw new \Exception("$message:\n$diff");
        }
    }

    /**
     * Show a warning if config differs from the sync directory.
     *
     * @param \Symfony\Component\Console\Style\SymfonyStyle $io
     * @param string $message
     *    Shown before the config that differs.
     *
     * @return void
     *
     * @throws \Exception
     */
    protected function warnConfigInSync(SymfonyStyle $io, string $message): void
    {
        $diff = $this->configDiff();
        if ($diff !== '') {
            $io->warning("$message:\n$diff");
        }
    }

    /**
     * Run a command, throwing an exception if it fails.
     *
     * @param string $command
     * @param bool $print_output
     *
     * @return string
     *    The command's output, trimmed.
     *
     * @throws \Exception
     */
    protected function execOrFail(string $command, bool $print_output = true): string
    {
        $result = $this->taskExec($command)->printOutput($print_output)->run();
        if (!$result->wasSuccessful()) {
            throw new \Exception("Command failed: $command");
        }
        return trim($result->getMessage());
    }

}
