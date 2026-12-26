<?php

declare(strict_types=1);

namespace app\middleware;

use app\plugin\dispatch\SpaceDispatch;
use Closure;
use think\Request;
use think\Response;
use think\route\Rule;
use wise\url\core\Normalizer;

/**
 * 空间优先调度（多应用路由之前）
 *
 * 背景：/plugin、/admin、/api 等第一段是真实应用目录，think-multi-app 会先把
 * 请求交给对应应用，route/miss.php 里的 SpaceDispatch 永远轮不到。于是
 * 「已显式绑定该域名 + 非根前缀（如 /plugin/）」的空间虽然能通过 HostGuard，
 * 却仍会被真实应用接管（例如 /plugin 走到 PluginDispatch 后 403）。
 *
 * 本中间件在全局流水线中位于 PluginLoader 之后、EntryVerify 之前，也早于
 * think-multi-app（后者在 HttpRun 事件里才追加），因此拿到的是未剥离的完整
 * pathinfo，与 SpaceDispatch 在 miss 流程里的输入一致：
 *   - HostGuard 已解析并写入 url_space_guard；
 *   - 前缀非根：把该前缀下的请求直接交给 SpaceDispatch；
 *   - 根空间（prefix=/）不提前接管，继续走原有 miss 流程，
 *     保留 HostGuard 对 /admin 等系统路径的拦截与现有调度顺序。
 */
class SpaceEarlyDispatch
{
    public function handle(Request $request, Closure $next): Response
    {
        $space = $request->url_space_guard ?? null;

        if (!is_array($space) || $space === []) {
            return $next($request);
        }

        $prefix = (string) ($space['prefix'] ?? '/');

        if (trim($prefix, '/') === '') {
            return $next($request);
        }

        if (Normalizer::stripPrefix((string) $request->pathinfo(), $prefix) === null) {
            return $next($request);
        }

        $dispatch = new SpaceDispatch($request, $this->emptyRule(), SpaceDispatch::class);
        $dispatch->init(app());

        return $dispatch->exec();
    }

    /**
     * Dispatch 基类要求 Rule，但该路径不做路由匹配，传一个不参与校验的空规则即可。
     */
    private function emptyRule(): Rule
    {
        return new class extends Rule {
            public function check(Request $request, string $url, bool $completeMatch = false)
            {
                return false;
            }
        };
    }
}
