<?php

use Slim\App;
use Slim\Routing\RouteCollectorProxy;
use App\Config\AppConfig;
use App\Controller\GitController;
use App\Controller\HealthzController;
use App\Controller\I18nController;
use App\Controller\MainController;
use App\Controller\HarborController;
use App\Controller\RegistryController;
use App\Controller\Admin\AuthController;
use App\Controller\Admin\UserController;
use App\Controller\Admin\RoleController;
use App\Controller\Admin\PermissionController;
use App\Controller\Admin\ApiTokenController;
use App\Controller\Admin\ConfigController;
use App\Controller\Admin\VersionController;
use App\Controller\Admin\ConnectionController;
use App\Controller\Admin\MappingController;
use App\Controller\Admin\LogController;
use App\Controller\Admin\OidcController;
use App\Controller\Admin\SystemController;
use App\Controller\Admin\WritebackQueueController;
use App\Controller\ServiceContractController;
use App\Controller\IntegratedServiceController;
use App\Controller\RbacController;
use App\Controller\Build\BuildOverviewController;
use App\Controller\Build\PipelineQueryController;
use App\Controller\Build\BuildActionController;
use App\Controller\Build\BuildReportController;
use App\Controller\Build\RegistrySyncController;
use App\Controller\Build\PipelineTagController;
use App\Controller\OAuthController;
use App\Middleware\AuthMiddleware;

if (!isset($app) || !$app instanceof App) {
    throw new \RuntimeException('routes.php must be loaded by the app entry point after $app (Slim\App) is ready');
}

// 管理页面
$app->get('/admin', function ($request, $response) {
    $htmlFile = __DIR__ . '/../templates/admin.html';
    $html = file_exists($htmlFile) ? (string) file_get_contents($htmlFile) : '<h1>Page Not Found / 页面丢失</h1>';
    // 全局注入当前显示时区（管理员配置；空=默认 UTC），使所有后台页面加载即生效，
    // 避免未访问「数据管理」页时 window.DG_TZ 为空、时间回退到浏览器本地时区。
    $tz = 'UTC';
    try {
        $pdo = \App\Service\Database::getPdo();
        $tz  = \App\Service\Database::readAppSetting($pdo, 'display_timezone') ?: 'UTC';
    } catch (\Throwable $e) {
        $tz = 'UTC';
    }
    $html = str_replace('{{APP_VERSION}}', AppConfig::APP_VERSION, $html);
    $html = str_replace('{{DISPLAY_TIMEZONE}}', (string) json_encode($tz, JSON_UNESCAPED_SLASHES), $html);
    $response->getBody()->write($html);
    return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
});

// 存活探针
$app->get('/healthz', [HealthzController::class, '__invoke']);

$app->group('/api', function (RouteCollectorProxy $api) {


    $api->map(['GET'], '/health', [MainController::class, 'healthDetail'])->add(AuthMiddleware::class);
    $api->map(['GET'], '/health/static', [MainController::class, 'healthStatic'])->add(AuthMiddleware::class);
    $api->get('/i18n/{locale}', [I18nController::class, 'i18n']);


    $api->get('/docs', [MainController::class, 'docs']);


    $api->get('/openapi.json', [MainController::class, 'openapiJson']);

    $api->group('/main', function (RouteCollectorProxy $main) {
        $main->map(['GET', 'POST'], '/jobs/list', [MainController::class, 'jobsList']);
        $main->map(['GET', 'POST'], '/map/list', [MainController::class, 'mapList']);
        $main->map(['GET', 'POST'], '/git/platforms', [MainController::class, 'gitPlatforms']);
        $main->map(['GET', 'POST'], '/git/discovery', [MainController::class, 'gitDiscovery']);
    })->add(AuthMiddleware::class);

    $api->group('/admin', function (RouteCollectorProxy $admin) {
        $admin->map(['POST'], '/login', [AuthController::class, 'login']);
        $admin->map(['POST'], '/logout', [AuthController::class, 'logout']);

        $admin->group('', function (RouteCollectorProxy $auth) {
            $auth->map(['PUT'], '/password', [AuthController::class, 'changePassword']);
            $auth->map(['GET'], '/job_git_map', [MappingController::class, 'jobGitMapList']);
            $auth->map(['POST'], '/job_git_map', [MappingController::class, 'jobGitMapSave']);
            $auth->map(['PUT'], '/job_git_map', [MappingController::class, 'jobGitMapUpdate']);
            $auth->map(['DELETE'], '/job_git_map', [MappingController::class, 'jobGitMapDelete']);
            $auth->map(['GET'], '/platform_versions', [VersionController::class, 'platformVersionsList']);
            $auth->map(['GET'], '/platform_versions/probe', [VersionController::class, 'platformVersionsProbe']);
            $auth->map(['PUT'], '/platform_versions', [VersionController::class, 'platformVersionsUpdate']);
            $auth->map(['POST'], '/discover', [MappingController::class, 'discover']);
            $auth->map(['GET'], '/security_checks', [LogController::class, 'securityChecksList']);
            $auth->map(['GET'], '/build_mode', [ConfigController::class, 'getBuildMode']);
            $auth->map(['PUT'], '/build_mode', [ConfigController::class, 'updateBuildMode']);
            $auth->map(['GET'], '/custom_builds', [LogController::class, 'customBuildList']);
            $auth->map(['GET'], '/users', [UserController::class, 'userList']);
            $auth->map(['POST'], '/users', [UserController::class, 'userCreate']);
            $auth->map(['PUT'], '/users/{username}', [UserController::class, 'userUpdate']);
            $auth->map(['PUT'], '/users/{username}/password', [UserController::class, 'userModifyPassword']);
            $auth->map(['PUT'], '/users/{username}/status', [UserController::class, 'userSetStatus']);
            $auth->map(['DELETE'], '/users/{username}', [UserController::class, 'userDelete']);
            $auth->map(['POST'], '/login_locks/clear', [AuthController::class, 'clearLoginLocks']);
            $auth->map(['GET'], '/roles', [RoleController::class, 'roleList']);
            $auth->map(['POST'], '/roles', [RoleController::class, 'roleCreate']);
            $auth->map(['PUT'], '/roles/{id}', [RoleController::class, 'roleUpdate']);
            $auth->map(['DELETE'], '/roles/{id}', [RoleController::class, 'roleDelete']);
            $auth->map(['GET'], '/permissions', [PermissionController::class, 'permissionList']);
            $auth->map(['POST'], '/permissions', [PermissionController::class, 'permissionRegister']);
            $auth->map(['DELETE'], '/permissions/{perm_key}', [PermissionController::class, 'permissionDelete']);
            $auth->map(['POST'], '/implied_rules', [PermissionController::class, 'impliedRuleCreate']);
            $auth->map(['DELETE'], '/implied_rules', [PermissionController::class, 'impliedRuleDelete']);
            $auth->map(['GET'], '/me/permissions', [AuthController::class, 'mePermissions']);
            $auth->map(['GET'], '/operation_logs', [LogController::class, 'operationLogList']);
            $auth->map(['GET'], '/deploy_logs', [LogController::class, 'deployLogList']);
            $auth->map(['GET'], '/api_access_logs', [LogController::class, 'apiAccessLogList']);
            $auth->map(['GET'], '/platform_config', [ConfigController::class, 'platformConfig']);
            $auth->map(['PUT'], '/platform_config', [ConfigController::class, 'updatePlatformConfig']);
            $auth->map(['GET'], '/oidc_config', [OidcController::class, 'oidcConfig']);
            $auth->map(['PUT'], '/oidc_config', [OidcController::class, 'updateOidcConfig']);
            $auth->map(['GET'], '/platform_connections', [ConnectionController::class, 'platformConnections']);
            $auth->map(['PUT'], '/platform_connections', [ConnectionController::class, 'updatePlatformConnections']);
            $auth->map(['POST'], '/tag_cleanup', [SystemController::class, 'runTagCleanup']);
            $auth->map(['POST'], '/tag_backfill', [SystemController::class, 'runTagBackfill']);
            $auth->map(['GET'], '/system_info', [SystemController::class, 'systemInfo']);
            $auth->map(['GET'], '/display_timezone', [SystemController::class, 'getDisplayTimezone']);
            $auth->map(['POST'], '/display_timezone', [SystemController::class, 'saveDisplayTimezone']);
            $auth->map(['POST'], '/migrate', [SystemController::class, 'migrateSchema']);
            $auth->map(['POST'], '/backup', [SystemController::class, 'backupDatabase']);
            $auth->map(['GET'], '/backups', [SystemController::class, 'listBackups']);
            $auth->map(['GET'], '/api_tokens/scopes', [ApiTokenController::class, 'apiTokenScopes']);
            $auth->map(['GET'], '/api_tokens', [ApiTokenController::class, 'apiTokenList']);
            $auth->map(['POST'], '/api_tokens', [ApiTokenController::class, 'apiTokenCreate']);
            $auth->map(['PUT'], '/api_tokens/{id}/scopes', [ApiTokenController::class, 'apiTokenUpdateScopes']);
            $auth->map(['POST'], '/api_tokens/{id}/revoke', [ApiTokenController::class, 'apiTokenRevoke']);
            $auth->map(['DELETE'], '/api_tokens/{id}', [ApiTokenController::class, 'apiTokenDelete']);
            $auth->map(['GET'], '/integrated_services/{service}', [IntegratedServiceController::class, 'status']);
            $auth->map(['POST'], '/integrated_services/{service}/enable', [IntegratedServiceController::class, 'enable']);
            $auth->map(['POST'], '/integrated_services/{service}/disable', [IntegratedServiceController::class, 'disable']);
            $auth->map(['GET'], '/writeback_queue', [WritebackQueueController::class, 'list']);
            $auth->map(['POST'], '/writeback_queue/{id}/retry', [WritebackQueueController::class, 'retry']);
        })->add(AuthMiddleware::class);
    });

    // 集成服务契约
    $api->group('/integration', function (RouteCollectorProxy $integration) {
        $integration->map(['GET'], '/services/{service}', [ServiceContractController::class, 'show']);
    })->add(AuthMiddleware::class);

    // RBAC 接口
    $api->group('/rbac', function (RouteCollectorProxy $rbac) {

        $rbac->map(['POST'], '/users', [RbacController::class, 'userCreate']);
        $rbac->map(['PUT'], '/users/{username}', [RbacController::class, 'userUpdate']);
        $rbac->map(['DELETE'], '/users/{username}', [RbacController::class, 'userDelete']);
        $rbac->map(['GET'], '/users', [RbacController::class, 'userList']);
        $rbac->map(['GET'], '/users/{username}', [RbacController::class, 'userGet']);
        $rbac->map(['GET'], '/roles', [RbacController::class, 'roleList']);

        $rbac->map(['GET'], '/roles/{name}/permissions', [RbacController::class, 'rolePermissions']);
    })->add(AuthMiddleware::class);

    $api->group('/build', function (RouteCollectorProxy $build) {
        $build->map(['GET', 'POST'], '/jobs/list', [BuildOverviewController::class, 'jobsList']);
        $build->map(['GET'], '/config-mode', [BuildOverviewController::class, 'configMode']);
        $build->map(['GET', 'POST'], '/projects', [BuildOverviewController::class, 'projectsList']);
        $build->map(['GET', 'POST'], '/{path:.+}/pipelines', [PipelineQueryController::class, 'pipelines']);
        $build->map(['GET', 'POST'], '/{path:.+}/pipelines/{id:\d+}', [PipelineQueryController::class, 'pipelineDetail']);
        $build->map(['POST'], '/{path:.+}/pipelines/{id:\d+}/resolve-tag', [PipelineTagController::class, 'resolveTag']);
        $build->map(['GET', 'POST'], '/{path:.+}/pipelines/{id:\d+}/logs', [PipelineQueryController::class, 'pipelineLogs']);
        $build->map(['POST'], '/{path:.+}/pipelines/{id:\d+}/retry', [BuildActionController::class, 'retry']);
        $build->map(['POST'], '/{path:.+}/pipelines/{id:\d+}/cancel', [BuildActionController::class, 'cancel']);
        $build->map(['GET', 'POST'], '/{path:.+}/logs/{id:\d+}', [PipelineQueryController::class, 'logs']);
        $build->map(['GET', 'POST'], '/{path:.+}/trigger', [BuildActionController::class, 'trigger']);
        $build->map(['GET', 'POST'], '/{path:.+}/variables', [PipelineQueryController::class, 'variables']);
        $build->map(['GET', 'POST'], '/{path:.+}/branches', [PipelineQueryController::class, 'branches']);
        $build->map(['POST'], '/{path:.+}/scan-sync', [RegistrySyncController::class, 'scanSync']);
        $build->map(['POST'], '/{path:.+}/registry-sync', [RegistrySyncController::class, 'registrySync']);
        $build->map(['POST'], '/{path:.+}/commit-status', [BuildReportController::class, 'commitStatus']);
        $build->map(['POST'], '/{path:.+}/report', [BuildReportController::class, 'report']);
        $build->map(['GET', 'POST'], '/{path:.+}/tag', [PipelineTagController::class, 'tagQuery']);
        $build->map(['GET', 'POST'], '/{path:.+}/tags', [BuildOverviewController::class, 'tagsList']);
    })->add(AuthMiddleware::class);

    $api->group('/git', function (RouteCollectorProxy $git) {
        $git->map(['GET', 'POST'], '/{path:.+}/branches', [GitController::class, 'branches']);
        $git->map(['GET', 'POST'], '/{path:.+}/tags', [GitController::class, 'tags']);
        $git->map(['GET', 'POST'], '/{path:.+}/refs', [GitController::class, 'refs']);
    })->add(AuthMiddleware::class);

    $api->group('/harbor', function (RouteCollectorProxy $harbor) {
        $harbor->map(['GET', 'POST'], '/projects', [HarborController::class, 'getProjectsList']);
        $harbor->map(['GET', 'POST'], '/{project}/repositories', [HarborController::class, 'getRepositoriesList']);
        $harbor->map(['GET', 'POST'], '/{project}/repositories/{repository}/tags', [HarborController::class, 'getTagsList']);
        $harbor->map(['POST'], '/{project}/repositories/{repository}/tags/{tag}/scan', [HarborController::class, 'scanTrigger']);
        $harbor->map(['GET'], '/{project}/repositories/{repository}/tags/{tag}/scan', [HarborController::class, 'getScanReport']);
    })->add(AuthMiddleware::class);

    // 镜像仓库通用列表
    $api->group('/registry', function (RouteCollectorProxy $registry) {
        $registry->map(['GET', 'POST'], '/projects', [RegistryController::class, 'getProjectsList']);
        $registry->map(['GET', 'POST'], '/{project}/repositories', [RegistryController::class, 'getRepositoriesList']);
        $registry->map(['GET', 'POST'], '/{project}/repositories/{repository}/tags', [RegistryController::class, 'getTagsList']);
    })->add(AuthMiddleware::class);
});

$app->group('/oauth', function (RouteCollectorProxy $oauth) {
    $oauth->get('/authorize', [OAuthController::class, 'authorizeForm']);
    $oauth->post('/authorize', [OAuthController::class, 'authorizeSubmit']);
    $oauth->post('/token', [OAuthController::class, 'token']);
    $oauth->map(['GET', 'POST'], '/userinfo', [OAuthController::class, 'userinfo']);
    $oauth->get('/userinfo/emails', [OAuthController::class, 'userinfoEmails']);
});

// OIDC Discovery / JWKS
$app->get('/.well-known/openid-configuration', [OAuthController::class, 'discovery']);
$app->get('/.well-known/jwks.json', [OAuthController::class, 'jwks']);
