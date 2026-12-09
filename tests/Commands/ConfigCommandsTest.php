<?php

namespace DrupalEnv\Tests\Commands;

use DrupalEnv\Robo\Plugin\Commands\DenvConfigCommands;
use PHPUnit\Framework\TestCase;

/**
 * The --env guard shared by commands that act only on the active environment.
 */
class ConfigCommandsTest extends TestCase
{
    private function mismatch(?string $requested, ?string $active): ?string
    {
        $method = new \ReflectionMethod(DenvConfigCommands::class, 'envMismatch');
        return $method->invoke(null, $requested, $active);
    }

    public function testEnvMismatch(): void
    {
        $this->assertNull($this->mismatch(null, 'ddev'));
        $this->assertNull($this->mismatch('ddev', 'ddev'));
        $this->assertStringContainsString('denv:local-switch', $this->mismatch('lando', 'ddev'));
    }
}
