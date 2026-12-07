<?php

declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;
use wise\url\core\Normalizer;
use wise\url\Url;

/**
 * 域名访问控制
 *
 * - 本地 / IP 访问：放行，便于开发与探针
 * - app.app_host 主域名：放行全部路径
 * - 其它域名：只放行 wise-url 中显式绑定该 host 的空间所覆盖路径
 *
 * www / 非 www 的 301 归一由服务器层负责，这里不做跳转。
 */
class HostGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $config = (array) config('app.domain_guard', []);
        if (empty($config['enable'])) {
            return $next($request);
        }

        $host = Normalizer::host((string) $request->host());
        $path = (string) $request->pathinfo();

        if ($this->isPrimaryHost($host) || $this->isDevAddress($host, $config)) {
            return $next($request);
        }

        $space = Url::space()->resolve($host, $path);
        $allowWildcard = (bool) ($config['allow_wildcard_binding'] ?? false);

        if (
            $space !== null
            && $space->host !== ''
            && ($allowWildcard || !str_starts_with($space->host, '*.'))
        ) {
            $request->url_space_guard = $space->toArray();

            if (!$this->isReservedPath($path) || trim($space->prefix, '/') !== '') {
                return $next($request);
            }
        }

        return $this->deny($config);
    }

    private function isPrimaryHost(string $host): bool
    {
        $configured = config('wise-url.space.primary_host');
        $primary = Normalizer::host((string) ($configured ?: config('app.app_host', '')));

        return $primary !== '' && hash_equals($primary, $host);
    }

    private function isDevAddress(string $host, array $config): bool
    {
        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return (bool) ($config['allow_ip'] ?? true);
        }

        $lower = strtolower($host);
        if ($lower === 'localhost' || str_ends_with($lower, '.localhost')) {
            return (bool) ($config['allow_local'] ?? true);
        }

        return false;
    }

    private function isReservedPath(string $path): bool
    {
        $reserved = array_map(
            static fn ($item): string => strtolower(trim((string) $item, '/')),
            (array) config('wise-url.space.reserved_prefixes', [])
        );

        $first = strtolower(explode('/', trim($path, '/'))[0] ?? '');

        return $first !== '' && in_array($first, $reserved, true);
    }

    private function deny(array $config): Response
    {
        return Response::create(
            (string) ($config['message'] ?? 'Forbidden host'),
            'html',
            (int) ($config['status'] ?? 403),
            ['X-Host-Guard' => 'denied']
        );
    }
}
