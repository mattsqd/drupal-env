<?php

namespace DrupalEnv\Tests\ConfigSplit;

use DrupalEnv\ConfigSplit\ConfigSplitGroups;
use DrupalEnv\ConfigSplit\ConfigSplitsFile;
use PHPUnit\Framework\TestCase;

class ConfigSplitGroupsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/csg-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        ConfigSplitGroups::setProjectRoot($this->root);
    }

    protected function tearDown(): void
    {
        ConfigSplitGroups::setProjectRoot(null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function define(): void
    {
        file_put_contents("$this->root/denvConfigSplits.php", ConfigSplitsFile::render([
            'default' => 'local',
            'groups' => ['local' => ['local', 'dev'], 'production' => ['production']],
        ]));
        ConfigSplitGroups::setProjectRoot($this->root);
    }

    public function testCurrentFallsBackToDefault(): void
    {
        $this->define();
        $this->assertTrue(ConfigSplitGroups::isConfigured());
        $this->assertSame('local', ConfigSplitGroups::default());
        $this->assertSame('local', ConfigSplitGroups::current());
        $this->assertNull(ConfigSplitGroups::staleActive());
    }

    public function testSetCurrentWritesAndNullDeletes(): void
    {
        $this->define();
        ConfigSplitGroups::setCurrent('production');
        $this->assertSame('production', trim(file_get_contents("$this->root/denvActiveSplit.txt")));
        $this->assertSame('production', ConfigSplitGroups::current());
        ConfigSplitGroups::setCurrent(null);
        $this->assertFileDoesNotExist("$this->root/denvActiveSplit.txt");
        $this->assertSame('local', ConfigSplitGroups::current());
    }

    public function testStaleActiveFallsBackAndIsReported(): void
    {
        $this->define();
        file_put_contents("$this->root/denvActiveSplit.txt", "qa\n");
        $this->assertSame('local', ConfigSplitGroups::current());
        $this->assertSame('qa', ConfigSplitGroups::staleActive());
    }

    public function testMissingConfigThrows(): void
    {
        $this->assertFalse(ConfigSplitGroups::isConfigured());
        $this->expectException(\UnexpectedValueException::class);
        ConfigSplitGroups::groups();
    }

    public function testEnableUnknownGroupThrows(): void
    {
        $this->define();
        $config = [];
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('local, production');
        ConfigSplitGroups::enable($config, 'qa');
    }

    public function testEnableSetsStatus(): void
    {
        $this->define();
        $config = [];
        ConfigSplitGroups::enable($config, 'local');
        $this->assertSame([
            'config_split.config_split.local' => ['status' => true],
            'config_split.config_split.dev' => ['status' => true],
        ], $config);
    }

    public function testEnableNullDoesNothing(): void
    {
        $this->define();
        $config = [];
        ConfigSplitGroups::enable($config, null);
        $this->assertSame([], $config);
    }

    public function testSetCurrentUnknownGroupThrows(): void
    {
        $this->define();
        $this->expectException(\InvalidArgumentException::class);
        ConfigSplitGroups::setCurrent('qa');
    }

    public function testDefaultRootIsComposerRoot(): void
    {
        ConfigSplitGroups::setProjectRoot(null);
        $this->assertSame(
            realpath(\Composer\InstalledVersions::getRootPackage()['install_path']),
            ConfigSplitGroups::projectRoot()
        );
        $this->assertSame(realpath(__DIR__ . '/../../../../..'), ConfigSplitGroups::projectRoot());
    }
}
