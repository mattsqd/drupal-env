<?php

namespace DrupalEnv\Tests\Commands;

use DrupalEnv\Robo\Plugin\Commands\DrupalEnvCommands;
use PHPUnit\Framework\TestCase;

/**
 * Plugins only scaffold (appends and pre/post commands) when the site lists
 * them in extra.drupal-scaffold.allowed-packages.
 */
class ScaffoldGateTest extends TestCase
{
    private string $root;
    private string $cwd;

    protected function setUp(): void
    {
        $this->cwd = getcwd();
        $this->root = sys_get_temp_dir() . '/sg-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        chdir($this->root);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function allowed(string $pluginName, array $composer): bool
    {
        file_put_contents("$this->root/composer.json", json_encode($composer));
        $method = new \ReflectionMethod(DrupalEnvCommands::class, 'isPluginScaffoldAllowed');
        return $method->invoke(new DrupalEnvCommands(), $pluginName);
    }

    public function testListedPackagesAreAllowed(): void
    {
        $composer = ['extra' => ['drupal-scaffold' => ['allowed-packages' => ['mattsqd/drupal-env', 'mattsqd/drupal-env-ddev']]]];
        $this->assertTrue($this->allowed('', $composer));
        $this->assertTrue($this->allowed('ddev', $composer));
        $this->assertFalse($this->allowed('lando', $composer));
    }

    public function testNothingIsAllowedWithoutTheList(): void
    {
        $this->assertFalse($this->allowed('', []));
        $this->assertFalse($this->allowed('ddev', ['extra' => ['drupal-scaffold' => []]]));
    }
}
