<?php

declare(strict_types=1);

namespace DrupalEnv\Tests\Environment;

use DrupalEnv\Environment\DbDump;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DbDumpTest extends TestCase {

  public function testValidIdsPass(): void {
    foreach (['pre-update', 'local_2.v1'] as $id) {
      DbDump::validateId($id);
    }
    $this->addToAssertionCount(1);
  }

  #[DataProvider('invalidIds')]
  public function testInvalidIdsThrow(string $id): void {
    $this->expectException(\InvalidArgumentException::class);
    DbDump::validateId($id);
  }

  public static function invalidIds(): array {
    return [[''], ['pre update'], ['../x'], ['a/b'], ['-x']];
  }

  public function testPathUsesDir(): void {
    self::assertSame('/tmp/x/pre.sql', DbDump::path('pre', '/tmp/x', '/some/project'));
  }

  public function testDefaultDirIsPerProjectAndPrivate(): void {
    $project = '/some/uniq' . bin2hex(random_bytes(4));
    $path = DbDump::path('pre', '', $project);
    $dir = dirname($path);
    try {
      self::assertSame(sys_get_temp_dir() . '/' . basename($project) . '-db-backups', $dir);
      self::assertSame($dir . '/pre.sql', $path);
      self::assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4));
    }
    finally {
      @rmdir($dir);
    }
  }

}
