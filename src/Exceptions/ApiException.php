<?php

namespace App\Exceptions;

/**
 * 统一 API 异常类
 * 可在 Controller/Service 中抛出，由全局错误处理器捕获并输出结构化 JSON
 */
class ApiException extends \RuntimeException
{
    private int $statusCode;
    /** @var array<string,mixed>|null 附加调试上下文 */
    private ?array $context;
    /** @var string 结构化错误键；空表示使用 message 兼容文案 */
    private string $i18nKey;
    /** @var array<string,mixed> 结构化错误替换参数 */
    private array $params;

    /**
     * @param string                $message    错误描述（兼容文案）
     * @param int                   $statusCode HTTP 状态码，默认 400
     * @param array<string,mixed>|null $context 附加调试上下文（仅 debug 模式输出）
     * @param string                $i18nKey    结构化错误键
     * @param array<string,mixed>   $params     结构化错误替换参数
     */
    public function __construct(string $message = '', int $statusCode = 400, ?array $context = null, string $i18nKey = '', array $params = [])
    {
        parent::__construct($message, $statusCode);
        $this->statusCode = $statusCode;
        $this->context = $context;
        $this->i18nKey = $i18nKey;
        $this->params = $params;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getI18nKey(): string
    {
        return $this->i18nKey;
    }

    /**
     * @return array<string,mixed>
     */
    public function getParams(): array
    {
        return $this->params;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getContext(): ?array
    {
        return $this->context;
    }
}
