<?php

namespace App\Service\Git;

use App\Exceptions\ApiException;
use App\Helper\GitRemote;
use App\Service\Logger;

class ProviderRegistry
{
    /** @var array<string, array{matcher: callable, factory: callable}> */
    private array $providers = [];

    private ?Logger $logger = null;

    public function __construct(?Logger $logger = null)
    {
        $this->logger = $logger;
    }

    /**
     * 注册一个 Git 平台 Provider
     *
     * @param string   $name    平台唯一标识（如 'gitlab', 'gitea'）
     * @param callable $matcher URL 匹配函数，签名 fn(string $url): bool
     * @param callable $factory Provider 工厂函数，签名 fn(): GitProviderInterface
     */
    public function register(string $name, callable $matcher, callable $factory): void
    {
        $this->providers[$name] = [
            'matcher' => $matcher,
            'factory' => $factory,
        ];
    }

    /**
     * 根据 Git remote URL 检测所属平台
     *
     * @param string $url Git remote URL
     * @return string 平台名称
     * @throws ApiException 无法识别时抛出
     */
    public function detect(string $url): string
    {
        foreach ($this->providers as $name => $def) {
            try {
                if (($def['matcher'])($url)) {
                    $this->logger?->debug("Git platform detected: " . GitRemote::maskCredentials($url) . " → {$name}");
                    return $name;
                }
            } catch (\Throwable $e) {
                $this->logger?->warning("matcher for platform {$name} threw an exception", [
                    'url'   => GitRemote::maskCredentials($url),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $supported = $this->getRegisteredNames();
        $names = implode(', ', $supported);
        $maskedUrl = GitRemote::maskCredentials($url);
        throw new ApiException(
            "Unrecognized Git platform: {$maskedUrl}; supported: {$names}. " .
            "To add a custom platform, configure it in git.custom_providers in config/settings.php.",
            400,
            null,
            'api.git_platform_unrecognized',
            ['url' => $maskedUrl, 'names' => $names]
        );
    }

    /**
     * 根据平台名称创建 Provider 实例
     *
     * @param string $name 平台名称
     * @return GitProviderInterface
     * @throws ApiException 平台未注册时抛出
     */
    public function create(string $name): GitProviderInterface
    {
        if (!isset($this->providers[$name])) {
            $supported = $this->getRegisteredNames();
            $names = implode(', ', $supported);
            throw new ApiException("Unsupported Git platform: {$name}; supported: {$names}", 400, null, 'api.git_platform_unsupported', ['name' => $name, 'names' => $names]);
        }

        try {
            return ($this->providers[$name]['factory'])();
        } catch (\Throwable $e) {
            $this->logger?->error("Failed to create Git provider: {$name}", ['error' => $e->getMessage()]);
            throw new ApiException("Git platform {$name} initialization failed: " . $e->getMessage(), 500, null, 'api.git_platform_init_failed', ['name' => $name, 'detail' => $e->getMessage()]);
        }
    }

    /**
     * 判断平台是否已注册
     */
    public function isRegistered(string $name): bool
    {
        return isset($this->providers[$name]);
    }

    /**
     * 返回所有已注册的平台名称列表
     * @return string[]
     */
    public function getRegisteredNames(): array
    {
        return array_keys($this->providers);
    }
}
