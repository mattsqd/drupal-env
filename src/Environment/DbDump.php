<?php

declare(strict_types=1);

namespace DrupalEnv\Environment;

/**
 * Helpers for locating database backup files.
 */
final class DbDump {

  /**
   * Ensure a backup id is safe to use as a file name and snapshot name.
   *
   * @throws \InvalidArgumentException
   */
  public static function validateId(string $id): void {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $id)) {
      throw new \InvalidArgumentException("Invalid backup id '$id'. Use letters, numbers, dots, dashes and underscores, starting with a letter or number.");
    }
  }

  /**
   * The path of the dump file for an id.
   *
   * @param string $id
   *   A validated backup id.
   * @param string $dir
   *   The directory, or '' for a private per-project temporary directory.
   * @param string $projectDir
   *   The project root.
   */
  public static function path(string $id, string $dir, string $projectDir): string {
    if ($dir === '') {
      $dir = sys_get_temp_dir() . '/' . basename($projectDir) . '-db-backups';
      self::ensureDir("$dir/$id.sql");
    }
    return "$dir/$id.sql";
  }

  /**
   * Make sure the directory of a dump path exists, privately if created.
   *
   * @throws \RuntimeException
   */
  public static function ensureDir(string $path): void {
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0700, TRUE) && !is_dir($dir)) {
      throw new \RuntimeException("Unable to create the backup directory $dir.");
    }
  }

}
