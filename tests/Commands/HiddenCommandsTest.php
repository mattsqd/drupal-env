<?php

namespace DrupalEnv\Tests\Commands;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The drupal-env:* commands are run by Composer scripts and by denv-admin:*,
 * not by people, so they must stay out of `robo list`.
 */
class HiddenCommandsTest extends TestCase
{
    public static function commandClasses(): array
    {
        return [
            'drupal-env' => ['DrupalEnv\Robo\Plugin\Commands\DrupalEnvCommands', 'drupal-env:'],
            'drupal-env-ddev' => ['DrupalEnvDdev\Robo\Plugin\Commands\DrupalEnvDdevCommands', 'drupal-env-ddev:'],
            'drupal-env-lando' => ['DrupalEnvLando\Robo\Plugin\Commands\DrupalEnvLandoCommands', 'drupal-env-lando:'],
        ];
    }

    #[DataProvider('commandClasses')]
    public function testInternalCommandsAreHidden(string $class, string $prefix): void
    {
        if (!class_exists($class)) {
            $this->markTestSkipped("$class is not installed.");
        }
        $found = 0;
        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $doc = (string) $method->getDocComment();
            if (!preg_match('/@command\s+(' . preg_quote($prefix, '/') . '\S+)/', $doc, $m)) {
                continue;
            }
            $found++;
            $this->assertMatchesRegularExpression('/^\s*\*\s*@hidden\s*$/m', $doc, "{$m[1]} must be @hidden.");
        }
        $this->assertGreaterThan(0, $found, "No $prefix commands found on $class.");
    }
}
