<?php

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\Route;
use Slim\Routing\RouteContext;

/**
 * 路由参数解码中间件
 * 在路由解析之后、业务逻辑之前，对需要字面 `/` 的白名单参数补一次百分号解码。
 * 仅解码 repository（仓库短名）与 path（构建路径），避免对 project/tag/username 等
 * 参数二次解码后引入 `..` 路径段。解码结果含 `..` 段时保留原值，交由下游校验。
 */
class RouteArgsDecodeMiddleware implements MiddlewareInterface
{
    /** @var string[] 需要补解码的路由参数白名单 */
    private const DECODE_KEYS = ['repository', 'path'];

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $route = $request->getAttribute(RouteContext::ROUTE);
        if ($route instanceof Route) {
            $decoded = [];
            foreach ($route->getArguments() as $key => $value) {
                if (!in_array($key, self::DECODE_KEYS, true) || !is_string($value)) {
                    $decoded[$key] = $value;
                    continue;
                }
                $candidate = rawurldecode($value);
                foreach (explode('/', $candidate) as $segment) {
                    if ($segment === '..') {
                        $decoded[$key] = $value;
                        continue 2;
                    }
                }
                $decoded[$key] = $candidate;
            }
            $route->setArguments($decoded, false);
        }

        return $handler->handle($request);
    }
}
