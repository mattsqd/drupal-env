<?php

namespace DrupalEnv\Tests\ConfigSplit;

use DrupalEnv\ConfigSplit\ConfigSplitsFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigSplitsFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/csf-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testRenderThenReadRoundTrips(): void
    {
        $def = ['default' => 'local', 'groups' => ['local' => ['local'], 'production' => ['production']]];
        $path = "$this->dir/denvConfigSplits.php";
        file_put_contents($path, ConfigSplitsFile::render($def));
        $this->assertSame($def, ConfigSplitsFile::read($path));
    }

    public static function badFiles(): array
    {
        return [
            'missing file' => [null],
            'returns string' => ["<?php return 'x';"],
            'no default' => ["<?php return ['groups' => ['local' => ['local']]];"],
            'default not a group' => ["<?php return ['default' => 'qa', 'groups' => ['local' => ['local']]];"],
            'group is a string' => ["<?php return ['default' => 'local', 'groups' => ['local' => 'local']];"],
            'group empty list' => ["<?php return ['default' => 'local', 'groups' => ['local' => []]];"],
        ];
    }

    #[DataProvider('badFiles')]
    public function testReadRejects(?string $content): void
    {
        $path = "$this->dir/denvConfigSplits.php";
        if ($content !== null) {
            file_put_contents($path, $content);
        }
        $this->expectException(\UnexpectedValueException::class);
        ConfigSplitsFile::read($path);
    }

    public function testRenderRejectsInvalidDefinition(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        ConfigSplitsFile::render(['default' => 'qa', 'groups' => ['local' => ['local']]]);
    }

    public function testRenderedFileHasHeader(): void
    {
        $out = ConfigSplitsFile::render(['default' => 'local', 'groups' => ['local' => ['local']]]);
        $this->assertStringStartsWith('<?php', $out);
        $this->assertStringContainsString('./robo.sh denv-admin:config-splits', $out);
        $this->assertStringContainsString('edited by hand', $out);
        $this->assertStringContainsString('replaced', $out);
    }
}
