<?php

declare(strict_types=1);

namespace app\middleware;

use app\plugin\dispatch\RootFileResponder;
use Closure;
use think\Request;
use think\Response;
use wise\plugin\PluginContainerKeys;
use wise\plugin\PluginManager;
use wise\url\core\RootContext;

/**
 * 插件路由的虚拟根目录根文件分派（`/plugin/{ident}/<file>`）
 *
 * 为什么是全局中间件而不是在 PluginDispatch 里做：
 *   `app/plugin/route/plugin.php` 的 `[:plugin]/[:action]` 把 action 限制为
 *   `[\w_]+`，带点的文件名（`verify.html`、`sitemap.xml`）根本匹配不到
 *   PluginDispatch。必须在多应用路由解析之前拦截，且排在 PluginLoader /
 *   SpaceEarlyDispatch 之后、EntryVerify 之前（避免被管理员入口校验拦截）。
 *
 * 只处理「单段、带扩展名」的文件名；未命中根目录时放行到原有插件路由。
 */
class PluginRootFileDispatch
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = trim((string) $request->pathinfo(), '/');
        if (preg_match('#^plugin/([A-Za-z0-9][A-Za-z0-9_-]*)/([^/]+)$#', $path, $matches) !== 1) {
            return $next($request);
        }

        $ident = $matches[1];
        $file  = $matches[2];
        if (!str_contains($file, '.')) {
            return $next($request);
        }

        $app = app();
        if (!$app->has(PluginContainerKeys::MANAGER)) {
            return $next($request);
        }

        $manager = $app->get(PluginContainerKeys::MANAGER);
        if (!$manager instanceof PluginManager) {
            return $next($request);
        }

        try {
            $meta = $manager->getPlugin($ident);
        } catch (\Throwable) {
            return $next($request);
        }

        if (!$meta->isDevelop() && !$meta->isEnabled()) {
            return $next($request);
        }

        $providerClass = $meta->getServiceProvider();
        if ($providerClass === '' || $app->getService($providerClass) === null) {
            $manager->initServiceProvider($ident);
        }

        $ctx = RootContext::forPlugin($ident, (string) $request->host(), '/plugin/' . $ident . '/');
        $response = RootFileResponder::serve($request, $ctx, $file);

        return $response ?? $next($request);
    }
}
