<?php
declare(strict_types=1);

namespace App\Test\Unit;

use App\Config\AppConfig;
use App\Controller\Admin\RoleController;
use App\Service\AdminRbacService;
use App\Service\AdminUserRepository;
use App\Service\AppSettingRepository;
use App\Service\I18nService;
use App\Service\OperationLogRepository;
use App\Service\RoleRepository;
use App\Service\Settings;
use App\Service\TransactionManager;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 非超级管理员更新角色的越权守卫与既有权限保留链路（真实控制器 + 真实服务 + SQLite 内存库）。
 */
class RoleUpdatePermissionTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_ROLES . ' (id INTEGER PRIMARY KEY, name TEXT, description TEXT, is_system INTEGER DEFAULT 0, created_at TEXT)');
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' (role_id INTEGER, perm_key TEXT, PRIMARY KEY(role_id, perm_key))');
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_IMPLIED_RULES . ' (source_key TEXT, target_key TEXT, PRIMARY KEY(source_key, target_key))');
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_PERMISSIONS . ' (perm_key TEXT PRIMARY KEY)');
        $this->pdo->exec('CREATE TABLE ' . AppConfig::TABLE_OPERATION_LOGS . ' (username TEXT, action TEXT, target TEXT, detail TEXT, ip TEXT, operator_type TEXT, result TEXT, created_at TEXT)');
        $permStmt = $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_PERMISSIONS . ' (perm_key) VALUES (?)');
        foreach (array_keys(AppConfig::DEFAULT_PERMISSIONS) as $key) {
            $permStmt->execute([$key]);
        }
        $ruleStmt = $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_IMPLIED_RULES . ' (source_key, target_key) VALUES (?, ?)');
        foreach (AppConfig::IMPLIED_PERMISSIONS as $source => $targets) {
            foreach ($targets as $target) {
                $ruleStmt->execute([$source, $target]);
            }
        }
    }

    private function controller(): RoleController
    {
        return new RoleController(
            new I18nService(__DIR__ . '/../../lang'),
            new Settings([]),
            new AppSettingRepository($this->pdo),
            new OperationLogRepository($this->pdo),
            new AdminRbacService($this->pdo),
            new AdminUserRepository($this->pdo),
            new RoleRepository($this->pdo),
            new TransactionManager($this->pdo)
        );
    }

    private function seedRole(int $id, string $name, array $perms): void
    {
        $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_ROLES . ' (id, name, description, is_system) VALUES (?, ?, ?, 0)')
            ->execute([$id, $name, '']);
        $stmt = $this->pdo->prepare('INSERT INTO ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' (role_id, perm_key) VALUES (?, ?)');
        foreach ($perms as $perm) {
            $stmt->execute([$id, $perm]);
        }
    }

    /** @return list<string> */
    private function permsOf(int $roleId): array
    {
        $stmt = $this->pdo->prepare('SELECT perm_key FROM ' . AppConfig::TABLE_ROLE_PERMISSIONS . ' WHERE role_id = ? ORDER BY perm_key');
        $stmt->execute([$roleId]);
        return array_values(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    private function updateRole(int $roleId, string $name, array $operatorPerms, array $submitted, string $role = 'role_admin'): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/admin/roles/' . $roleId)
            ->withAttribute('currentUser', 'operator')
            ->withAttribute('currentRole', $role)
            ->withAttribute('userPermissions', $operatorPerms)
            ->withParsedBody(['name' => $name, 'permissions' => $submitted]);
        return $this->controller()->roleUpdate($request, (new ResponseFactory())->createResponse(), ['id' => (string)$roleId]);
    }

    public function testSaveKeepsHiddenPermissionWhenFormSubmitsVisibleUnmanagedParent(): void
    {
        $this->seedRole(2, 'role-b', [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS]);
        $response = $this->updateRole(
            2,
            'role-b',
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_MANAGE],
            [AppConfig::PERM_CI_SETTINGS]
        );
        $this->assertSame(200, $response->getStatusCode(), '表单提交角色既有且可见的上级权限不应被越权守卫拦截');
        $this->assertEqualsCanonicalizing(
            [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS],
            $this->permsOf(2)
        );
    }

    public function testSaveRejectsPermissionOperatorDoesNotHoldAndRoleLacks(): void
    {
        $this->seedRole(2, 'role-b', [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS]);
        $response = $this->updateRole(
            2,
            'role-b',
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_MANAGE],
            [AppConfig::PERM_CI_SETTINGS, AppConfig::PERM_CI_SYSTEM]
        );
        $this->assertSame(403, $response->getStatusCode(), '提交既非既有也非调用者持有的权限应返回 403');
        $this->assertEqualsCanonicalizing(
            [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS],
            $this->permsOf(2),
            '越权提交不应改动角色权限'
        );
    }

    public function testHiddenPermissionIsNeverManagedByNonSuperAdmin(): void
    {
        $this->seedRole(2, 'role-b', [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS]);
        $response = $this->updateRole(
            2,
            'role-b',
            [AppConfig::PERM_CI_USERS_MANAGE_ADMIN, AppConfig::PERM_CI_USERS_MANAGE, AppConfig::PERM_CI_SYSTEM_SETUP],
            [AppConfig::PERM_CI_SETTINGS]
        );
        $this->assertSame(200, $response->getStatusCode());
        $this->assertContains(
            AppConfig::PERM_CI_SYSTEM_SETUP,
            $this->permsOf(2),
            '操作者即使持有系统设置页权限，表单未显示该键时也不应被移除'
        );
    }

    public function testNonSuperAdminCannotGrantHiddenPermissionOnNewRole(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/admin/roles')
            ->withAttribute('currentUser', 'operator')
            ->withAttribute('currentRole', 'role_admin')
            ->withAttribute('userPermissions', [
                AppConfig::PERM_CI_USERS_MANAGE_ADMIN,
                AppConfig::PERM_CI_USERS_MANAGE,
                AppConfig::PERM_CI_SYSTEM_SETUP,
            ])
            ->withParsedBody(['name' => 'role-c', 'permissions' => [AppConfig::PERM_CI_SYSTEM_SETUP]]);
        $response = $this->controller()->roleCreate($request, (new ResponseFactory())->createResponse());
        $this->assertSame(403, $response->getStatusCode(), '非超级管理员即使持有系统设置页权限也不能授予该权限');
        $count = (int)$this->pdo->query('SELECT COUNT(*) FROM ' . AppConfig::TABLE_ROLES . ' WHERE name = ' . "'role-c'")->fetchColumn();
        $this->assertSame(0, $count, '越权新建角色不应落库');
    }

    public function testSuperAdminUpdateReplacesPermissions(): void
    {
        $this->seedRole(2, 'role-b', [AppConfig::PERM_CI_SYSTEM_SETUP, AppConfig::PERM_CI_SETTINGS]);
        $response = $this->updateRole(
            2,
            'role-b',
            ['*'],
            [AppConfig::PERM_CI_USERS_LIST],
            AppConfig::ROLE_SUPER_ADMIN
        );
        $this->assertSame(200, $response->getStatusCode());
        $this->assertEqualsCanonicalizing(
            [AppConfig::PERM_CI_USERS_LIST, AppConfig::PERM_CI_USERS_MANAGE],
            $this->permsOf(2),
            '超级管理员按提交全量覆盖并展开隐含权限'
        );
    }
}
