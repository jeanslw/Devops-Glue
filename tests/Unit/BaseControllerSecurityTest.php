<?php

declare(strict_types=1);

namespace App\Test\Unit;

use App\Controller\BaseController;
use App\Service\I18nService;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 基础控制器默认鉴权状态、JSON 中文输出与 XML 节点名校验。
 */
class BaseControllerSecurityTest extends TestCase
{
    private function controller(): BaseController
    {
        $i18n = new I18nService(__DIR__ . '/../../lang');

        return new class ($i18n) extends BaseController {
            public function init(Request $request): void
            {
                $this->initAuthFromRequest($request);
            }

            public function can(string $permKey): bool
            {
                return $this->hasPermission($permKey);
            }

            public function role(): string
            {
                return $this->currentRole;
            }

            public function json(Response $response, mixed $data): Response
            {
                return $this->jsonResponse($response, $data);
            }

            public function xml(Response $response, mixed $data): Response
            {
                return $this->xmlResponse($response, $data);
            }
        };
    }

    public function testUnauthenticatedRequestHasNoRoleOrPermission(): void
    {
        $controller = $this->controller();
        $controller->init((new ServerRequestFactory())->createServerRequest('GET', '/api/admin/x'));

        $this->assertSame('', $controller->role());
        $this->assertFalse($controller->can('ci.system-setup'));
    }

    public function testJsonResponseKeepsChineseUnescaped(): void
    {
        $controller = $this->controller();
        $response = $controller->json((new ResponseFactory())->createResponse(), ['name' => '中文']);

        $body = (string) $response->getBody();
        $this->assertStringContainsString('中文', $body);
        $this->assertStringNotContainsString('\u4e2d', $body);
    }

    public function testXmlResponseReplacesInvalidNodeNames(): void
    {
        $controller = $this->controller();
        $response = $controller->xml(
            (new ResponseFactory())->createResponse(),
            ['<bad key>' => 'v', 'good_key' => 'ok', 0 => 'n']
        );

        $this->assertSame(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<root><item>v</item><good_key>ok</good_key><item>n</item></root>",
            (string) $response->getBody()
        );
    }
}
