<?php
declare(strict_types=1);

namespace App\Test\Unit;

use App\Service\DataBackupService;
use PHPUnit\Framework\TestCase;

/** 备份目录写探测回归测试。 */
class DataBackupServicePermissionTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/glue_backup_perm_' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->workDir);
        unset($_ENV['BACKUP_DIR']);
        parent::tearDown();
    }

    private function backupDir(DataBackupService $service): string
    {
        $m = new \ReflectionMethod(DataBackupService::class, 'backupDir');
        $m->setAccessible(true);
        return (string) $m->invoke($service);
    }

    private function service(): DataBackupService
    {
        return new DataBackupService(new \PDO('sqlite::memory:'));
    }

    public function testWritableDirectoryPassesAndRemovesProbe(): void
    {
        $_ENV['BACKUP_DIR'] = $this->workDir;
        $dir = $this->backupDir($this->service());

        $this->assertSame($this->workDir, $dir);
        $this->assertSame([], glob($dir . '/.glue-write-test-*') ?: []);
    }

    public function testNonDirectoryBackupPathFailsExplicitly(): void
    {
        $file = $this->workDir . '/not-a-dir';
        file_put_contents($file, 'x');
        $_ENV['BACKUP_DIR'] = $file;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('备份目录不存在且无法创建');
        $this->backupDir($this->service());
    }
}
