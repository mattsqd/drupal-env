<?php

namespace DrupalEnv\ConfigSplit;

use Composer\InstalledVersions;

/**
 * Config split groups: the splits that are active together.
 *
 * Groups are defined in denvConfigSplits.php (committed) in the project root.
 * The developer's current group is stored in denvActiveSplit.txt (gitignored).
 * settings.config_split.php calls current() and enable() on every request, so
 * this class must not parse YAML.
 */
final class ConfigSplitGroups
{

    const CONFIG_FILE = 'denvConfigSplits.php';

    const ACTIVE_FILE = 'denvActiveSplit.txt';

    private static ?string $root = null;

    private static ?array $cache = null;

    /**
     * The project root: the Composer root package's install path.
     */
    public static function projectRoot(): string
    {
        if (self::$root !== null) {
            return self::$root;
        }
        $path = InstalledVersions::getRootPackage()['install_path'];
        return realpath($path) ?: $path;
    }

    /**
     * Override the project root (test seam), null to reset.
     */
    public static function setProjectRoot(?string $root): void
    {
        self::$root = $root;
        self::$cache = null;
    }

    public static function isConfigured(): bool
    {
        return is_file(self::projectRoot() . '/' . self::CONFIG_FILE);
    }

    /**
     * The groups, keyed by group, of split IDs.
     *
     * @throws \UnexpectedValueException
     */
    public static function groups(): array
    {
        return self::definition()['groups'];
    }

    /**
     * @throws \UnexpectedValueException
     */
    public static function default(): string
    {
        return self::definition()['default'];
    }

    /**
     * The group in denvActiveSplit.txt, otherwise (or when it no longer
     * exists) the default.
     */
    public static function current(): string
    {
        $active = self::activeName();
        return $active !== null && isset(self::groups()[$active]) ? $active : self::default();
    }

    /**
     * Switch the current group, null to go back to the default.
     *
     * @throws \InvalidArgumentException
     *    When the group is not defined.
     */
    public static function setCurrent(?string $group): void
    {
        $file = self::projectRoot() . '/' . self::ACTIVE_FILE;
        if ($group === null) {
            if (is_file($file)) {
                unlink($file);
            }
            return;
        }
        self::splits($group);
        file_put_contents($file, $group . "\n");
    }

    /**
     * The group named in denvActiveSplit.txt when it no longer exists.
     */
    public static function staleActive(): ?string
    {
        $active = self::activeName();
        return $active !== null && !isset(self::groups()[$active]) ? $active : null;
    }

    /**
     * The split IDs of a group.
     *
     * @throws \InvalidArgumentException
     *    When the group is not defined.
     */
    public static function splits(string $group): array
    {
        $groups = self::groups();
        if (!isset($groups[$group])) {
            throw new \InvalidArgumentException("Unknown config split group '$group'. Options: " . implode(', ', array_keys($groups)));
        }
        return $groups[$group];
    }

    /**
     * Enable the splits of a group, for use in settings.php.
     *
     * @param array $config
     *    The $config array from settings.php.
     * @param string|null $group
     *    The group, or null to enable no splits.
     */
    public static function enable(array &$config, ?string $group): void
    {
        if ($group === null) {
            return;
        }
        foreach (self::splits($group) as $split) {
            $config["config_split.config_split.$split"]['status'] = TRUE;
        }
    }

    private static function activeName(): ?string
    {
        $file = self::projectRoot() . '/' . self::ACTIVE_FILE;
        if (!is_file($file)) {
            return null;
        }
        $name = trim((string) file_get_contents($file));
        return $name === '' ? null : $name;
    }

    private static function definition(): array
    {
        return self::$cache ??= ConfigSplitsFile::read(self::projectRoot() . '/' . self::CONFIG_FILE);
    }

}
