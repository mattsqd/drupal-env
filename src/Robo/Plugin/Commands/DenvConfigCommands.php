<?php

namespace DrupalEnv\Robo\Plugin\Commands;

use Composer\InstalledVersions;
use DrupalEnv\ConfigSplit\ConfigSplitGroups;
use DrupalEnv\ConfigSplit\ConfigSplitsFile;
use DrupalEnv\Robo\ConfigUpdateCaptureTrait;
use DrupalEnv\Robo\DenvTrait;
use Robo\ResultData;
use Robo\Tasks;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Commands to set up and switch config split groups, and capture config
 * changes from updates.
 *
 * @class RoboFile
 */
class DenvConfigCommands extends Tasks
{
    use DenvTrait;
    use ConfigUpdateCaptureTrait;

    /**
     * Switch the local config split group, then update the site.
     *
     * Groups and the default group are defined in denvConfigSplits.php.
     *
     * @command denv:config-split-group
     *
     * @param string|null $group
     *    The group to switch to. Omit to list groups and show the current one.
     *
     * @option reset Go back to the default group.
     * @option no-update Only switch the group, do not run denv:site-update.
     * @option env Must be the active local environment, if given.
     *
     * @return \Robo\ResultData
     */
    public function configSplitGroup(
        SymfonyStyle $io,
        ?string $group = null,
        array $opts = ['reset' => false, 'no-update' => false, 'env' => null]
    ): ResultData {
        if ($refusal = $this->guardEnv($io, $opts)) {
            return $refusal;
        }
        if (!ConfigSplitGroups::isConfigured()) {
            $io->error('No config split groups are set up. Run ./robo.sh denv-admin:config-splits first.');
            return new ResultData(1);
        }
        try {
            $stale = ConfigSplitGroups::staleActive();
            if ($stale !== null) {
                $io->warning("denvActiveSplit.txt names '$stale', which is not a defined group. The default group is used. Run with --reset to clear it.");
            }
            if ($opts['reset']) {
                ConfigSplitGroups::setCurrent(null);
                $io->info("Switched back to the default '" . ConfigSplitGroups::default() . "' split group.");
            } elseif ($group === null) {
                $groups = ConfigSplitGroups::groups();
                $io->listing(array_map(fn($name) => "$name: " . implode(', ', $groups[$name]), array_keys($groups)));
                $io->comment('Default: ' . ConfigSplitGroups::default() . ', current: ' . ConfigSplitGroups::current());
                return new ResultData();
            } else {
                ConfigSplitGroups::setCurrent($group);
                $io->info("Switched to the '$group' split group.");
            }
        } catch (\InvalidArgumentException | \UnexpectedValueException $e) {
            $io->error($e->getMessage());
            return new ResultData(1);
        }

        if (!$opts['no-update']) {
            if (!$this->runStep('denv:site-update')) {
                return new ResultData(1);
            }
            $this->warnConfigInSync($io, "Config still differs after importing the '" . ConfigSplitGroups::current() . "' split group, so it will not import cleanly on its environments either");
        }
        return new ResultData();
    }

    /**
     * Capture config changes from update hooks for every split group.
     *
     * On the current code, each split group is imported and its database is
     * backed up. Then composer is run, and for each group its database is
     * restored, updatedb is run and config is exported. Fails if a group
     * changes config that an earlier group already exported differently.
     *
     * Without config split groups (no denvConfigSplits.php), the site is
     * captured once, as a single group, without switching splits.
     *
     * Start from an installed site on the old code with no config changes.
     * Exported config is left staged in git for review.
     *
     * With --stop, it stops after the backups so code can be updated by hand,
     * and --continue runs the rest. The backups and what --continue needs are
     * kept in .config-update-capture until it finishes or --abort is run.
     *
     * @command denv:config-update-capture
     *
     * @option composer The composer update or require command to run between the
     *   two phases.
     * @option ask Choose the commands to run between the two phases, one at a
     *   time, instead of running --composer.
     * @option stop Stop after the backups, to update code yourself.
     * @option continue Run update hooks and export config after --stop.
     * @option abort Delete the backups from --stop without continuing.
     * @option env Must be the active local environment, if given.
     *
     * @usage denv:config-update-capture
     *   Update every package within its version constraint.
     * @usage denv:config-update-capture --ask
     *   Choose what to run, such as checking outdated packages or security
     *   advisories first.
     * @usage denv:config-update-capture --composer='composer update "drupal/core-*" --with-all-dependencies'
     *   Update Drupal core only.
     * @usage denv:config-update-capture --composer='composer update drupal/webform --with-all-dependencies'
     *   Update one module and its dependencies.
     * @usage denv:config-update-capture --composer='composer require drupal/webform:^7 --with-all-dependencies'
     *   Change a module's version constraint, such as a new major version.
     * @usage denv:config-update-capture --stop
     *   Back up, then stop so you can update code yourself.
     * @usage denv:config-update-capture --continue
     *   After --stop and updating code, capture the config changes.
     * @usage denv:config-update-capture --abort
     *   Give up on a capture started with --stop.
     *
     * @return \Robo\ResultData
     *
     * @throws \Exception
     */
    public function configUpdateCapture(
        SymfonyStyle $io,
        array $opts = ['composer' => 'composer update', 'ask' => false, 'stop' => false, 'continue' => false, 'abort' => false, 'env' => null]
    ): ResultData
    {
        // Before reading any state, so nothing changes on another environment.
        if ($refusal = $this->guardEnv($io, $opts)) {
            return $refusal;
        }
        if (count(array_filter([$opts['ask'], $opts['stop'], $opts['continue'], $opts['abort']])) > 1) {
            throw new \InvalidArgumentException('Use only one of --ask, --stop, --continue and --abort.');
        }
        $state = $this->captureState();

        if ($opts['abort'] || $opts['continue']) {
            if ($state === null) {
                throw new \Exception('No capture is stopped, start one with --stop.');
            }
            if ($opts['abort']) {
                try {
                    $this->captureRestoreStart($io, $state);
                } catch (\Throwable $e) {
                    // Cleaning up would delete what may be the only copy.
                    $this->captureKeepBackups($io, $state, "Fix the problem, then run again:\n"
                        . './robo.sh denv:config-update-capture --abort');
                    throw $e;
                }
                $this->captureCleanup($io, $state);
                $io->success("The database is back to how it was before --stop, and the backups were deleted.\n"
                    . 'If code was updated since, revert it or run ./robo.sh denv:site-update.');
                return new ResultData();
            }
            $pathspec = $this->pathspec($state['config_dirs']);
            if ($this->execOrFail("git status --porcelain -- $pathspec", false) !== '') {
                throw new \Exception('Config changed since --stop. Undo the changes in ' . implode(', ', $state['config_dirs']) . ' and run --continue again, or run --abort.');
            }
            try {
                $this->captureUpdateHooks($io, $state);
            } catch (\Throwable $e) {
                if (!$this->captureRestoreAfterFailure($io, $state, "The database is back to how it was before --stop and the backups are kept. To try again, fix the problem, discard the partial export with:\n"
                    . "git restore --staged --worktree -- $pathspec && git clean -fd -- $pathspec\n"
                    . 'then run --continue again. Otherwise run --abort.')) {
                    // The state from --stop is still there, so this only says so.
                    $this->captureKeepBackups($io, $state, "Fix the problem, then run:\n"
                        . "./robo.sh denv:config-update-capture --abort\n"
                        . "Or discard the partial export with:\n"
                        . "git restore --staged --worktree -- $pathspec && git clean -fd -- $pathspec\n"
                        . 'and run --continue again.');
                }
                throw $e;
            }
            $this->captureCleanup($io, $state);
            $this->captureFinish($io);
            return new ResultData();
        }

        if ($state !== null) {
            throw new \Exception('A capture is stopped, finish it with --continue or delete it with --abort.');
        }
        // Checked first, so a bad value fails before the slow backups.
        $composer = $opts['ask'] || $opts['stop'] ? null : $this->composerCommand($opts['composer']);
        $state = $this->captureBackups($io);

        if ($opts['stop']) {
            // So the site works as before while code is updated by hand.
            try {
                $this->captureRestoreStart($io, $state);
            } catch (\Throwable $e) {
                // Cleaning up would delete what may be the only copy.
                $this->captureKeepBackups($io, $state, "Fix the problem, then put the database back and delete the backups with:\n"
                    . './robo.sh denv:config-update-capture --abort');
                throw $e;
            }
            try {
                // Set now, since the update is run by hand.
                $this->exitOnPatchFailure($io);
            } catch (\Throwable $e) {
                $this->captureCleanup($io, $state);
                throw $e;
            }
            file_put_contents(self::CAPTURE_STATE_FILE, json_encode($state, JSON_PRETTY_PRINT));
            $io->success("Backups are taken. Update code yourself, for example with composer require or composer update, then run:\n"
                . "./robo.sh denv:config-update-capture --continue\n"
                . 'To give up instead: ./robo.sh denv:config-update-capture --abort');
            return new ResultData();
        }

        // Found now, since it cannot be once a failed update breaks vendor.
        // The same fallback as denv:composer.
        $this->composerBin = $this->getBinaryLocation($io, 'composer', 'docker run --rm -i --tty -v $PWD:/app composer:2');
        try {
            $io->section('Update code');
            $this->exitOnPatchFailure($io);
            if ($opts['ask']) {
                $this->askUpdateCommands($io);
            } else {
                $this->execOrFail($composer);
            }
            $this->captureUpdateHooks($io, $state);
        } catch (\Throwable $e) {
            $this->captureRepairAutoloader($io);
            if ($this->captureRestoreAfterFailure($io, $state, 'The database is back to how it was before the capture. Code changes are kept, revert them or run ./robo.sh denv:site-update.')) {
                $this->captureCleanup($io, $state);
            } else {
                $this->captureKeepBackups($io, $state, "Get the code working, for example with composer install, then run:\n"
                    . "./robo.sh denv:config-update-capture --abort\n"
                    . 'Or, with the code updated the way you want it: ./robo.sh denv:config-update-capture --continue');
            }
            throw $e;
        }
        $this->captureCleanup($io, $state);
        $this->captureFinish($io);
        return new ResultData();
    }

    /**
     * Set up the config split groups of this project, for all developers.
     *
     * Writes denvConfigSplits.php, and adds settings.config_split.php to the
     * site if missing. Both are committed.
     *
     * @command denv-admin:config-splits
     *
     * @option env Must be the active local environment, if given.
     *
     * @return \Robo\ResultData
     */
    public function configSplits(SymfonyStyle $io, array $opts = ['env' => null]): ResultData
    {
        if ($refusal = $this->guardEnv($io, $opts)) {
            return $refusal;
        }
        $root = ConfigSplitGroups::projectRoot();
        $file = $root . '/' . ConfigSplitGroups::CONFIG_FILE;
        $exists = is_file($file);
        $current = ['default' => 'local', 'groups' => []];
        if ($exists) {
            try {
                $current = ConfigSplitsFile::read($file);
            } catch (\UnexpectedValueException $e) {
                $io->error($e->getMessage());
                if (!$io->confirm('Start fresh, ignoring the current file?', false)) {
                    return new ResultData(1);
                }
            }
        }

        $available = $this->availableSplitIds();
        $env_default = $current['groups'] ? implode(', ', array_keys($current['groups'])) : 'local';
        $names = $this->splitList((string) $io->ask('Environments (comma separated)', $env_default));
        if (!$names) {
            $io->error('At least one environment is needed.');
            return new ResultData(1);
        }
        $groups = [];
        foreach ($names as $name) {
            $existing = $current['groups'][$name] ?? [];
            $options = array_values(array_unique(array_merge($available, $existing)));
            sort($options);
            $io->comment("Splits available: " . ($options ? implode(', ', $options) : '(none found)'));
            $groups[$name] = $this->splitList((string) $io->ask("Active splits for '$name' (comma separated; other names accepted)", implode(', ', $existing)));
        }
        $default_choice = in_array('local', $names, true) ? 'local' : $names[0];
        $default_current = in_array($current['default'], $names, true) ? $current['default'] : $default_choice;
        $default = (string) $io->ask('Default environment', $default_current);
        $definition = ['default' => $default, 'groups' => $groups];
        try {
            $contents = ConfigSplitsFile::render($definition);
        } catch (\UnexpectedValueException $e) {
            $io->error($e->getMessage());
            return new ResultData(1);
        }

        $io->section('New groups (default: ' . $default . ')');
        $io->listing($this->describeGroups($groups));
        if ($exists) {
            $io->section('Current groups (default: ' . $current['default'] . ')');
            $io->listing($this->describeGroups($current['groups']));
            if (!$io->confirm(ConfigSplitGroups::CONFIG_FILE . ' exists. Replace it?', false)) {
                $io->info('Nothing was changed.');
                return new ResultData();
            }
        }
        file_put_contents($file, $contents);
        // The groups are cached per process, so drop them after writing.
        ConfigSplitGroups::setProjectRoot(null);
        $io->success('Wrote ' . ConfigSplitGroups::CONFIG_FILE);

        $settings = $root . '/' . $this->webRoot() . 'sites/default/settings.config_split.php';
        if (!file_exists($settings)) {
            $sample = InstalledVersions::getInstallPath('mattsqd/drupal-env') . '/scaffolding/config_split/settings.config_split.php';
            if (!is_dir(dirname($settings))) {
                $io->warning('Could not add settings.config_split.php, ' . dirname($settings) . ' does not exist.');
            } elseif (copy($sample, $settings)) {
                $io->info("Added $settings. Review it and commit it.");
            } else {
                $io->warning("Could not copy $sample to $settings.");
            }
        }
        return new ResultData();
    }

    /**
     * The refusal message when --env is not the active environment.
     *
     * @param string|null $requested
     *    The --env value.
     * @param string|null $active
     *    The developer's active environment.
     *
     * @return string|null
     *    Null when there is nothing to refuse.
     */
    protected static function envMismatch(?string $requested, ?string $active): ?string
    {
        if ($requested === null || $requested === $active) {
            return null;
        }
        $active_label = $active ?? 'none';
        return "This command only acts on the active local environment ('$active_label'), not '$requested'. Run ./robo.sh denv:local-switch $requested first.";
    }

    /**
     * Exit result when --env refers to a non-active environment.
     */
    protected function guardEnv(SymfonyStyle $io, array $opts): ?ResultData
    {
        $requested = $opts['env'] ?? null;
        $requested = is_string($requested) && $requested !== '' ? $requested : null;
        $message = self::envMismatch($requested, $this->getActiveEnvironmentName());
        if ($message === null) {
            return null;
        }
        $io->error($message);
        return new ResultData(1);
    }

    /**
     * The split IDs found in the config sync directory, sorted.
     *
     * The sync directory is read from the site with scripts/config-dirs.php,
     * falling back to config/sync when the site can't tell.
     *
     * @return string[]
     */
    protected function availableSplitIds(): array
    {
        try {
            // The sync directory is printed first.
            $sync = $this->configDirs()[0];
        } catch (\Exception $e) {
            $sync = 'config/sync';
        }
        $ids = [];
        foreach (glob(ConfigSplitGroups::projectRoot() . '/' . $sync . '/config_split.config_split.*.yml') ?: [] as $path) {
            $ids[] = substr(basename($path, '.yml'), strlen('config_split.config_split.'));
        }
        sort($ids);
        return $ids;
    }

    /**
     * The web root with a trailing slash, from the composer.json scaffold.
     */
    protected function webRoot(): string
    {
        $composer = json_decode((string) @file_get_contents(ConfigSplitGroups::projectRoot() . '/composer.json'), true);
        $root = $composer['extra']['drupal-scaffold']['locations']['web-root'] ?? 'web/';
        return rtrim($root, '/') . '/';
    }

    /**
     * @return string[]
     */
    protected function splitList(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), 'strlen')));
    }

    /**
     * @return string[]
     */
    protected function describeGroups(array $groups): array
    {
        return array_map(fn($name) => "$name: " . implode(', ', $groups[$name]), array_keys($groups));
    }
}
