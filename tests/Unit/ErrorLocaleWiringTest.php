<?php

declare(strict_types=1);

namespace App\Test\Unit;

use App\Service\I18nService;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

class ErrorLocaleWiringTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testErrorLocaleResolverUsesI18nService(): void
    {
        $index = $this->read(self::ROOT . '/public/index.php');

        $this->assertStringContainsString('$i18n = $container->get(\App\Service\I18nService::class);', $index);
        $this->assertStringContainsString('$resolveErrorLocale = function ($request) use ($i18n): string {', $index);
        $this->assertStringContainsString('return $i18n->detectLocale($request);', $index);
        $this->assertStringNotContainsString("str_starts_with(\$accept, 'zh')", $index);
    }

    public function testErrorMessagesUseI18nLocaleCodes(): void
    {
        $index = $this->read(self::ROOT . '/public/index.php');

        $this->assertStringContainsString("'zh_CN' => [", $index);
        $this->assertStringNotContainsString("'zh' => [", $index);
    }

    public function testUiHeaderBeatsBrowserLocaleForApiErrorMessage(): void
    {
        $i18n = new I18nService(self::ROOT . '/lang');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/build/java/registry/pipelines')
            ->withHeader('Accept-Language', 'zh-CN,zh;q=0.9')
            ->withHeader('X-DG-Lang', 'en');

        $locale = $i18n->detectLocale($request);
        $message = $i18n->translateApiMessage('Jenkins 服务不可达（连接失败或 5xx）: cURL error 28', $locale);

        $this->assertSame('en', $locale);
        $this->assertStringContainsString('Jenkins service unreachable (connection failed or 5xx)', $message);
        $this->assertStringNotContainsString('服务不可达', $message);
    }

    public function testLegacyChineseCodesResolveToI18nLocale(): void
    {
        $i18n = new I18nService(self::ROOT . '/lang');
        $factory = new ServerRequestFactory();

        $headerRequest = $factory->createServerRequest('GET', '/api/x')->withHeader('X-DG-Lang', 'zh-CN');
        $queryRequest = $factory->createServerRequest('GET', '/api/x?lang=zh');

        $this->assertSame('zh_CN', $i18n->detectLocale($headerRequest));
        $this->assertSame('zh_CN', $i18n->detectLocale($queryRequest));
    }

    /** 错误页必须认识服务端注入的 zh_CN / zh-CN / zh 三种写法，否则注入值会被忽略。 */
    public function testErrorPageAcceptsServerInjectedLocaleCodes(): void
    {
        $template = $this->read(self::ROOT . '/templates/error.html');

        $this->assertStringContainsString("v === 'zh' || v === 'zh-cn' || v === 'zh_cn'", $template);
    }

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        $this->assertIsString($content, '无法读取 ' . $path);

        return $content;
    }
}
