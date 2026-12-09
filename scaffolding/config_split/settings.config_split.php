<?php

/**
 * @file
 * Chooses the config split group for this environment.
 *
 * Included by settings.drupal_env.php when this file exists. Groups and the
 * default group are defined in denvConfigSplits.php. Locally, the group can be
 * switched with ./robo.sh denv:config-split-group.
 */

$split_group = NULL;

// Example for Upsun/Platform.sh, edit to match your branches and groups.
// if (FALSE !== getenv('PLATFORM_BRANCH')) {
//   $split_group = getenv('PLATFORM_BRANCH') === 'main' ? 'production' : NULL;
// }
if (FALSE !== getenv('DRUPAL_ENV_LOCAL')) {
  $split_group = \DrupalEnv\ConfigSplit\ConfigSplitGroups::current();
}

\DrupalEnv\ConfigSplit\ConfigSplitGroups::enable($config, $split_group);
