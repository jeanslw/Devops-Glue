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
 * 异常文案的结构化下发：错误响应以 i18n_key + params 为主，message 为可选兼容字段。
 */
class EncryptorErrorMessageTest extends TestCase
{
    private const RAW = 'Query failed: 字段解密失败（密钥不匹配或密文被篡改）';

    /**
     * 复现真实链路：header → detectLocale() → initAuthFromRequest() → jsonError()。
     *
     * @return array<string,mixed>
     */
    private function errorBody(?string $uiLang): array
    {
        $i18n = new I18nService(__DIR__ . '/../../lang');
        $controller = new class ($i18n) extends BaseController {
            public function init(Request $request): void
            {
                $this->initAuthFromRequest($request);
            }

            public function error(Response $response, string $message): Response
            {
                return $this->jsonError($response, $message, 500);
            }
        };

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/admin/x');
        if ($uiLang !== null) {
            $request = $request->withHeader('X-DG-Lang', $uiLang);
        }
        $controller->init($request);

        $response = $controller->error((new ResponseFactory())->createResponse(), self::RAW);
        return (array) json_decode((string) $response->getBody(), true);
    }

    public function testStructuredErrorOmitsMessageByDefault(): void
    {
        $body = $this->errorBody('en');

        $this->assertSame('api.upstream_error', $body['i18n_key']);
        $this->assertArrayHasKey('params', $body);
        $this->assertArrayHasKey('detail', $body['params']);
        $this->assertArrayNotHasKey('message', $body, '默认不返回兼容文案');
    }

    public function testDetailKeepsTranslatedText(): void
    {
        $en = $this->errorBody('en');
        $zh = $this->errorBody('zh_CN');

        $this->assertStringContainsString('Field decryption failed', $en['params']['detail']);
        $this->assertStringNotContainsString('字段解密失败', $en['params']['detail']);
        $this->assertStringContainsString('字段解密失败', $zh['params']['detail']);
    }

    /** 特殊字符在 detail 中保持原文，由前端负责展示转义。 */
    public function testDetailKeepsOriginalCharacters(): void
    {
        $i18n = new I18nService(__DIR__ . '/../../lang');
        $controller = new class ($i18n) extends BaseController {
            public function error(Response $response, string $message): Response
            {
                return $this->jsonError($response, $message, 500);
            }
        };

        $response = $controller->error((new ResponseFactory())->createResponse(), 'Bad & <ugly> "input"');
        $body = (array) json_decode((string) $response->getBody(), true);

        $this->assertSame('Bad & <ugly> "input"', $body['params']['detail']);
    }

    /** 无语言头时回退默认语言（老客户端 / 未带头的请求），不得报错。 */
    public function testMissingHeaderFallsBackToDefault(): void
    {
        $body = $this->errorBody(null);

        $this->assertSame('api.upstream_error', $body['i18n_key']);
        $this->assertStringContainsString('Field decryption failed', $body['params']['detail']);
        $this->assertStringNotContainsString('密钥不匹配或密文被篡改', $body['params']['detail']);
    }

    /** Accept-Language 与界面语言冲突时，界面语言优先。 */
    public function testUiHeaderBeatsAcceptLanguage(): void
    {
        $i18n = new I18nService(__DIR__ . '/../../lang');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/admin/x')
            ->withHeader('Accept-Language', 'zh-CN,zh;q=0.9')
            ->withHeader('X-DG-Lang', 'en');

        $this->assertSame('en', $i18n->detectLocale($request));
    }

    /** 直接传翻译键时 i18n_key 保持精确键，不退化成 api.upstream_error。 */
    public function testExactKeyIsPreserved(): void
    {
        $i18n = new I18nService(__DIR__ . '/../../lang');
        $controller = new class ($i18n) extends BaseController {
            public function error(Response $response, string $key, array $params = []): Response
            {
                return $this->jsonError($response, $key, 400, [], $params);
            }
        };

        $response = $controller->error(
            (new ResponseFactory())->createResponse(),
            'build.commit_status_missing_fields'
        );
        $body = (array) json_decode((string) $response->getBody(), true);

        $this->assertSame('build.commit_status_missing_fields', $body['i18n_key']);
    }

    /** 结构化参数键以无花括号形式下发，供前端 t() 替换占位符。 */
    public function testParamsUseBareKeys(): void
    {
        $i18n = new I18nService(__DIR__ . '/../../lang');
        $controller = new class ($i18n) extends BaseController {
            public function error(Response $response, string $key, array $params = []): Response
            {
                return $this->jsonError($response, $key, 400, [], $params);
            }
        };

        $response = $controller->error(
            (new ResponseFactory())->createResponse(),
            'build.provider_not_configured',
            ['provider' => 'jenkins']
        );
        $body = (array) json_decode((string) $response->getBody(), true);

        $this->assertSame('build.provider_not_configured', $body['i18n_key']);
        $this->assertSame(['provider' => 'jenkins'], $body['params']);
    }
}
