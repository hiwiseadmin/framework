<?php

declare(strict_types=1);

namespace app\plugin\middleware;

use Closure;
use plugin\contract\CanonicalEntityInterface;
use think\facade\Log;
use think\Request;
use think\Response;

/**
 * 常规插件 URL 归一：`/plugin/{ident}/{controller}/{action}` → URL 空间地址
 *
 * 方法声明 `#[CanonicalEntity(Provider::class)]` 才会生效。provider 只给出
 * site_id 与「前缀之后」的路径；域名 + 前缀由 wise-url 按 app + site_id 合成。
 *
 * 五道闸门，任一不满足都**直出原页面**（绝不 500、绝不 301 到 404）：
 *
 *   1. 请求方法是 GET / HEAD（POST 301 会被浏览器降级为 GET 并丢 body）；
 *   2. request 上挂着 canonical_meta（由 plugin\FrontController 反射写入）；
 *   3. provider 实现 CanonicalEntityInterface 且能解析到实体；
 *   4. app + site_id 能定位到启用的 URL 空间（未绑定空间 → 直出）；
 *   5. 目标地址 ≠ 当前地址（防自跳死循环）。
 *
 * 目标一律输出**绝对地址**：独立域名空间用 `{scheme}://{空间域名}`，
 * 主域名空间（host 为空）用当前请求的 scheme + host 补全。
 *
 * 模式 `wise-url.legacy.mode`：
 *   - redirect（默认）：满足条件即 301；
 *   - log            ：只记日志不跳，用于上线前验证目标是否合理；
 *   - off            ：完全不处理。
 */
final class CanonicalRedirect
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = $this->mode();
        if ($mode === 'off') {
            return $next($request);
        }

        if (!in_array(strtoupper($request->method()), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $meta = $request->middleware('canonical_meta');
        if (!is_array($meta)) {
            return $next($request);
        }

        return $this->entityRedirect($request, $next, $mode, $meta);
    }

    /**
     * 实体级归一：provider 只给 site_id + 前缀后路径，域名/前缀由 wise-url 合成
     *
     * @param array<string, mixed> $meta
     */
    private function entityRedirect(Request $request, Closure $next, string $mode, array $meta): Response
    {
        $provider = $meta['entity_provider'] ?? null;
        if (
            !$provider instanceof CanonicalEntityInterface
            || !function_exists('wise_url_space_ref')
            || !function_exists('wise_url_entry')
        ) {
            return $next($request);
        }

        try {
            $entity = $provider->fromRequest($request);
            if ($entity === null) {
                $this->logOnce($request, 'skip:not_found');

                return $next($request);
            }

            $siteId = $provider->siteId($entity);
            if ($siteId <= 0) {
                $this->logOnce($request, 'skip:no_space');

                return $next($request);
            }

            $ref = wise_url_space_ref((string) ($meta['app'] ?? ''), $siteId);
            if ($ref === null) {
                $this->logOnce($request, 'skip:no_space');

                return $next($request);
            }

            if ($ref['host'] === '' && $ref['base'] === '') {
                $origin = rtrim((string) $request->domain(), '/');

                if (preg_match('#^https?://[^/]+$#i', $origin) === 1) {
                    $ref['base'] = $origin;
                }
            }

            $target = wise_url_entry($provider->path($entity), $provider->query($entity), '', $ref, true);
            if ($target === '') {
                $this->logOnce($request, 'skip:no_space');

                return $next($request);
            }
        } catch (\Throwable $e) {
            Log::warning('[canonical] entity resolve failed: ' . $e->getMessage());

            return $next($request);
        }

        if ($this->isSameTarget($request, $target)) {
            $this->logOnce($request, 'skip:self');

            return $next($request);
        }

        if ($mode === 'log') {
            Log::info('[canonical] would 301', ['from' => $request->url(), 'to' => $target]);

            return $next($request);
        }

        Log::info('[canonical] 301', ['from' => $request->url(), 'to' => $target]);

        return redirect($target, 301);
    }

    /**
     * 目标是否就是当前地址（只比「路径 + 查询串」）
     *
     * 不能比完整 URL：目标是绝对地址（独立域名空间是 `{scheme}://{host}/x`，
     * 主域名空间补的是请求 origin），而 `$request->url()` 返回的是
     * `REQUEST_URI`＼�，两者永远不相等 ——
     * 原来的闸门因此静默失效。这里只比较「跳过去会不会回到同一个页面」。
     *
     * 查询串**整体保留**后仍不能直接比字符串：`slug` / `project` 已进入路径，
     * 会被从 query 里剔除，字符串天然不同；本闸门只负责防「完全同址」。
     */
    private function isSameTarget(Request $request, string $target): bool
    {
        $parts = parse_url($target);
        if (!is_array($parts)) {
            return false;
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path === '') {
            return false;
        }

        $query   = (string) ($parts['query'] ?? '');
        $current = (string) $request->url();

        return $path . ($query === '' ? '' : '?' . $query) === $current;
    }

    /**
     * 模式（未知值一律按 redirect 处理，保证配置写错时行为可预期）
     */
    private function mode(): string
    {
        try {
            $mode = strtolower(trim((string) config('wise-url.legacy.mode', 'redirect')));
        } catch (\Throwable) {
            return 'redirect';
        }

        return in_array($mode, ['off', 'log', 'redirect'], true) ? $mode : 'redirect';
    }

    /**
     * 「跳不过去」的原因按 (路径 + 原因) 每个请求记一次，避免刷屏
     */
    private function logOnce(Request $request, string $reason): void
    {
        try {
            Log::info('[canonical] ' . $reason, [
                'path'       => (string) $request->pathinfo(),
                'controller' => (string) $request->controller(),
                'action'     => (string) $request->action(),
            ]);
        } catch (\Throwable) {
        }
    }
}
