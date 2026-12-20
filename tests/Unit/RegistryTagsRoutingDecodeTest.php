<?php

declare(strict_types=1);

namespace App\Test\Unit;

use App\Middleware\RouteArgsDecodeMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Factory\AppFactory;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * `/api/{harbor,registry}/{project}/repositories/{repository}/tags` 路由参数解码回归测试。
 *
 * 按生产链路分派真实 Slim 请求：Bootstrap 还原 %2F → Slim 路由解码一层 → 集中解码中间件再解一层。
 * 控制器直接读路由参数，不再自行解码。
 */
class RegistryTagsRoutingDecodeTest extends TestCase
{
    /**
     * 按生产链路分派一次请求。
     *
     * @return array{status:int,body:string}
     */
    private function dispatch(string $rawUri, bool $withDecode = true): array
    {
        $app = AppFactory::create();
        if ($withDecode) {
            $app->add(new RouteArgsDecodeMiddleware());
        }
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        foreach (['/api/harbor', '/api/registry'] as $prefix) {
            $app->group($prefix, function (RouteCollectorProxyInterface $group): void {
                $group->map(
                    ['GET', 'POST'],
                    '/{project}/repositories/{repository}/tags',
                    function (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface {
                        $response->getBody()->write((string) json_encode([
                            'project'    => $args['project'] ?? null,
                            'repository' => $args['repository'] ?? null,
                        ], JSON_UNESCAPED_SLASHES));

                        return $response->withHeader('Content-Type', 'application/json');
                    }
                );
            });
        }

        $_SERVER['REQUEST_URI'] = str_replace('%2F', '/', $rawUri);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '8080';
        $_SERVER['HTTP_ACCEPT'] = 'application/json';

        $response = $app->handle(ServerRequestFactory::createFromGlobals());

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
    }

    /**
     * 分派并取出经集中解码后控制器实际收到的路由参数。
     *
     * @return array{project:string,repository:string}
     */
    private function args(string $rawUri): array
    {
        $result = $this->dispatch($rawUri);
        $this->assertSame(200, $result['status'], "{$rawUri} 应能匹配路由");

        $decoded = json_decode($result['body'], true);
        $this->assertIsArray($decoded, "{$rawUri} 响应应为 JSON");
        $this->assertIsString($decoded['project'] ?? null);
        $this->assertIsString($decoded['repository'] ?? null);

        return ['project' => (string) $decoded['project'], 'repository' => (string) $decoded['repository']];
    }

    /**
     * 不经集中解码中间件，读取 Slim 路由捕获的原始值。
     */
    private function rawRepository(string $rawUri): string
    {
        $result = $this->dispatch($rawUri, false);
        $this->assertSame(200, $result['status'], "{$rawUri} 应能匹配路由");

        $decoded = json_decode($result['body'], true);
        $this->assertIsArray($decoded, "{$rawUri} 响应应为 JSON");
        $this->assertIsString($decoded['repository'] ?? null);

        return (string) $decoded['repository'];
    }

    public function testDoubleEncodedMultiSegmentShortNameReachesControllerDecoded(): void
    {
        foreach (['/api/registry', '/api/harbor'] as $prefix) {
            $args = $this->args("{$prefix}/mycode/repositories/a%252Fb/tags");

            $this->assertSame('mycode', $args['project'], "{$prefix} 项目名应原样");
            $this->assertSame(
                'a/b',
                $args['repository'],
                "{$prefix} 控制器应拿到还原后的短名 a/b"
            );
        }
    }

    public function testThreeSegmentShortNameAlsoDecoded(): void
    {
        $args = $this->args('/api/registry/mycode/repositories/a%252Fb%252Fc/tags');

        $this->assertSame('a/b/c', $args['repository'], '两段以上仓库路径同样经双重编码抵达');
    }

    public function testShortNameWithoutSlashUnaffected(): void
    {
        $args = $this->args('/api/registry/mycode/repositories/diagnosis-runtime/tags');

        $this->assertSame('diagnosis-runtime', $args['repository'], '单段短名不走编码，行为不变');
    }

    public function testDoubleEncodedValueEqualsSingleEncodedValue(): void
    {
        $single = $this->args('/api/registry/mycode/repositories/a%2Db/tags');
        $double = $this->args('/api/registry/mycode/repositories/a%252Db/tags');

        $this->assertSame('a-b', $single['repository'], '单编码输入经路由解码后控制器收到 a-b');
        $this->assertSame(
            $single['repository'],
            $double['repository'],
            '双编码输入经路由后，控制器收到的值与单编码输入一致'
        );
    }

    public function testFrameworkDoesNotSecondDecode(): void
    {
        $this->assertSame(
            'a%2Fb',
            $this->rawRepository('/api/registry/mycode/repositories/a%252Fb/tags'),
            'Slim 路由只解码一层，捕获值保留一层百分号编码，需由中间件补解码'
        );
    }

    public function testSingleEncodedSlashIsRestoredByBootstrapAndNotMatched(): void
    {
        $result = $this->dispatch('/api/registry/mycode/repositories/a%2Fb/tags');

        $this->assertSame(404, $result['status'], '单重编码不匹配单段占位符（Bootstrap 已还原为 /）');
    }

    public function testUnencodedMultiSegmentShortNameNotMatched(): void
    {
        $result = $this->dispatch('/api/registry/mycode/repositories/a/b/tags');

        $this->assertSame(404, $result['status'], '未编码的 `/` 视为额外路径段，必须双重编码');
    }
}
