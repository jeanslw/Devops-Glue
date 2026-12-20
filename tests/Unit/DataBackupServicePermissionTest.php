<?php
declare(strict_types=1);

namespace App\Test\Unit;

use App\Service\DataBackupService;
use PHPUnit\Framework\TestCase;

/** 备份目录写探测与备份文件发布回归测试。 */
class DataBackupServicePermissionTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir() . '/glue_backup_perm_' . bin2hex(random_bytes(6));
        mkdir($this->workDir, 0700, true);
        $_ENV['BACKUP_DIR'] = $this->workDir;
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->workDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($this->workDir . '/' . $entry);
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

    private function serviceWithTables(bool $brokenCdTable = false): DataBackupService
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE ci_app_settings (k TEXT, v TEXT)');
        $pdo->exec("INSERT INTO ci_app_settings (k, v) VALUES ('a', 'b')");
        if ($brokenCdTable) {
            $pdo->exec('CREATE TABLE cd_bad ("bad col" TEXT)');
        } else {
            $pdo->exec('CREATE TABLE cd_deployments (id INTEGER)');
            $pdo->exec('INSERT INTO cd_deployments (id) VALUES (1)');
        }
        return new DataBackupService($pdo);
    }

    public function testWritableDirectoryPassesAndRemovesProbe(): void
    {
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
        $this->expectExceptionMessage('Backup directory does not exist and cannot be created');
        $this->backupDir($this->service());
    }

    public function testBackupPublishesPairedZipsAndHidesTempFiles(): void
    {
        $stale = $this->workDir . '/.tmp-devops-glue_sqlite_stale.zip';
        file_put_contents($stale, 'partial');

        $files = $this->serviceWithTables()->backup(10);

        $this->assertCount(2, $files);
        $this->assertStringStartsWith('devops-glue_sqlite_', $files[0]['name']);
        $this->assertStringStartsWith('devops-cd_sqlite_', $files[1]['name']);
        $this->assertSame('app', $files[0]['mode']);
        $this->assertSame('cd', $files[1]['mode']);
        $this->assertArrayNotHasKey('tmp', $files[0]);
        foreach ($files as $item) {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($this->workDir . '/' . $item['name']) === true);
            $this->assertSame(1, $zip->numFiles);
            $zip->close();
        }

        $listed = array_column($this->service()->listBackups(), 'name');
        $this->assertCount(2, $listed);
        $this->assertNotContains(basename($stale), $listed);
        $this->assertSame([$stale], glob($this->workDir . '/.tmp-devops-*') ?: []);
    }

    public function testFailedCdExportLeavesNoPublishedZip(): void
    {
        try {
            $this->serviceWithTables(true)->backup(10);
            $this->fail('异常列名必须中止备份');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('invalid column name', $e->getMessage());
        }

        $this->assertSame([], glob($this->workDir . '/*.zip') ?: []);
        $this->assertSame([], glob($this->workDir . '/.tmp-*') ?: []);
    }
}
