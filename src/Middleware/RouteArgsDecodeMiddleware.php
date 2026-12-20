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
 * 在路由解析之后、业务逻辑之前，对所有路由参数统一补一次百分号解码。
 */
class RouteArgsDecodeMiddleware implements MiddlewareInterface
{
    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $route = $request->getAttribute(RouteContext::ROUTE);
        if ($route instanceof Route) {
            $decoded = [];
            foreach ($route->getArguments() as $key => $value) {
                $decoded[$key] = rawurldecode($value);
            }
            $route->setArguments($decoded, false);
        }

        return $handler->handle($request);
    }
}
