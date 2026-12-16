<?php

/**
 * @file
 * Save config that update hooks changed the way a config import would.
 *
 * Run by ./robo.sh denv:config-update-capture. By hand, from the project root:
 * ./drush.sh php:script vendor/mattsqd/drupal-env/scripts/resave-config.php
 *
 * Update hooks can save config as trusted data, which skips casting values and
 * sorting keys by the config schema. Exported like that, it no longer matches
 * the database once it is imported, such as on a fresh install.
 *
 * Only config that differs from the sync directory is saved, in the default
 * collection. Prints the name of each one that this changed.
 */

use Drupal\Core\Config\StorageComparer;

$active = \Drupal::service('config.storage');
$sync = \Drupal::service('config.import_transformer')->transform(\Drupal::service('config.storage.sync'));
// With the database as the source, create is config that is only there.
$comparer = (new StorageComparer($active, $sync))->createChangelist();
foreach (array_merge($comparer->getChangelist('create'), $comparer->getChangelist('update')) as $name) {
  $before = $active->read($name);
  \Drupal::configFactory()->getEditable($name)->save();
  if ($active->read($name) !== $before) {
    echo $name, PHP_EOL;
  }
}
