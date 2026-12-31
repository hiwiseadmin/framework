<?php

namespace app\plugin\dispatch;

use think\App;
use think\exception\HttpException;
use think\route\Dispatch;
use wise\plugin\PluginContainerKeys;
use wise\plugin\PluginManager;
use wise\url\core\RootContext;
use wise\url\core\SpaceResolver;
use wise\url\http\SpaceDispatcher;
use wise\url\Url;

/**
 * 空间前台调度器
 *
 * Host + Path → Space → 插件 → 固定入口 / wise-url 解析 → 处理器
 *
 * 两个进入点（执行逻辑相同）：
 *   - `route/miss.php`：普通路径未命中路由时；
 *   - {@see \app\middleware\SpaceEarlyDispatch}：显式绑定域名 + 非根前缀的空间，
 *     在 think-multi-app 之前直接接管（否则 `/plugin/`、`/admin/` 等会被真实应用抢走）。
 *
 * 设计约束：
 *   - 域名准入由全局 HostGuard 负责；本类只处理已准入请求的空间解析
 *   - **无空间即 404**：未命中空间（或 `space.enable=false`）不再回落任何
 *     「默认插件」兜底 —— 前台 URL 的唯一来源是 URL 空间
 *   - 根空间与主域名空间仍走 miss 流程，不提前接管系统应用路径
 */
class SpaceDispatch extends Dispatch
{
    /**
     * 框架在 `Route::dispatch()` 中对所有调度器统一调用 `init(App $app)`。
     * 签名必须与 `think\route\Dispatch::init(App $app)` 一致；这里只注入应用容器：
     * 参数解析必须留到 exec()，否则「关闭空间」时也会提前触发插件解析。
     */
    public function init(App $app)
    {
        $this->app = $app;
    }

    public function exec()
    {
        if (!(bool) config('wise-url.space.enable', false)) {
            return $this->miss('space_disabled');
        }

        $config = (array) config('wise-url.space', []);
        $scheme = (string) ($config['scheme'] ?? 'https');
        $host   = (string) $this->request->host();
        $path   = (string) $this->request->pathinfo();

        if (!$this->hostAllowed($host, $config)) {
            return $this->miss('host_not_allowed');
        }

        $spaces = Url::space();
        $space  = $spaces->resolve($host, $path);

        if ($space === null) {
            return $this->miss('space_not_found');
        }

        $dispatcher = new SpaceDispatcher(Url::dispatcher(), Url::handlers());

        if (in_array(strtoupper($this->request->method()), ['GET', 'HEAD'], true)) {
            $target = $dispatcher->canonicalTarget($space, $host, $path, $spaces->list(), $scheme);
            if ($target !== null) {
                try {
                    \think\facade\Log::info('[url-space] canonical redirect', [
                        'from' => $host,
                        'to'   => $target,
                        'path' => $path,
                    ]);
                } catch (\Throwable) {
                }

                return redirect($target, 301);
            }
        }

        $this->bootPlugin($space->app);

        $this->request->view_scope    = $space->app;
        $this->request->url_space     = $space->toArray();
        $this->request->space_site_id = $space->siteId;

        $rest = SpaceResolver::rest($space, $path) ?? '';

        $rootFile = RootFileResponder::serve($this->request, RootContext::forSpace($space), $rest);
        if ($rootFile !== null) {
            return $rootFile;
        }

        $action = $dispatcher->dispatch($space, $rest, $space->siteId, (string) $this->request->query());

        if ($action->isRedirect()) {
            $target = (string) $action->redirect;

            if (!$this->isSafeRedirect($target)) {
                try {
                    \think\facade\Log::warning('[url-space] blocked unsafe redirect', [
                        'target' => $target,
                        'host'   => (string) $this->request->host(),
                        'path'   => (string) $this->request->pathinfo(),
                    ]);
                } catch (\Throwable) {
                }

                throw new HttpException(404, '页面不存在');
            }

            return redirect($target, $action->status);
        }

        if ($action->isGone()) {
            throw new HttpException(410, '页面已删除');
        }

        if (!$action->isFound()) {
            throw new HttpException(404, '页面不存在');
        }

        $this->request->setRoute($action->params);

        return $this->invokeHandler($action->handler);
    }

    /**
     * 未命中空间：直接 404（不再回落「默认插件」）
     *
     * 前台 URL 的唯一来源是 URL 空间；没有空间就没有页面。日志里留下原因，
     * 便于区分「没配空间」「域名不在白名单」「开关关闭」三种情况。
     */
    protected function miss(string $reason)
    {
        try {
            \think\facade\Log::info('[url-space] miss: ' . $reason, [
                'host' => (string) $this->request->host(),
                'path' => (string) $this->request->pathinfo(),
            ]);
        } catch (\Throwable) {
        }

        throw new HttpException(404, '页面不存在');
    }

    /**
     * Host 白名单判定
     *
     * `allowed_hosts` 为空 = 不限制（保持现状）；配置后支持 `*.example.com`。
     * `allow_wildcard=false` 时通配项被忽略；此时若白名单只剩通配项，
     * 全部请求都会回落（配置矛盾时安全降级）。
     *
     * @param array<string, mixed> $config
     */
    protected function hostAllowed(string $host, array $config): bool
    {
        $allowed = array_values(array_filter(
            (array) ($config['allowed_hosts'] ?? []),
            static fn ($item): bool => is_string($item) && trim($item) !== ''
        ));

        if ($allowed === []) {
            return true;
        }

        if (empty($config['allow_wildcard'])) {
            $allowed = array_values(array_filter(
                $allowed,
                static fn (string $item): bool => !str_starts_with(\wise\url\core\Normalizer::host($item), '*.')
            ));
        }

        return \wise\url\core\SpaceValidator::hostAllowed($host, $allowed);
    }

    /**
     * 校验并初始化空间所属插件
     */
    protected function bootPlugin(string $plugin): void
    {
        $manager = $this->app->get(PluginContainerKeys::MANAGER);

        try {
            $meta = $manager->getPlugin($plugin);
        } catch (\Throwable) {
            throw new HttpException(404, "Plugin '{$plugin}' not found");
        }

        if (!$meta->isDevelop() && !$meta->isEnabled()) {
            throw new HttpException(404, "Plugin '{$plugin}' is not enabled");
        }

        $manager->initServiceProvider($plugin);

        $this->request->plugin = array_merge($meta->toArray(), [
            'defaultPlugin' => true,
            'config'        => $meta->getConfigSchema(),
        ]);
    }

    /**
     * 301 目标安全校验：仅允许 http(s) 绝对地址或站内相对路径
     */
    protected function isSafeRedirect(string $target): bool
    {
        $target = trim($target);
        if ($target === '') {
            return false;
        }

        if (preg_match('#^https?://#i', $target) === 1) {
            return true;
        }

        return str_starts_with($target, '/') && !str_starts_with($target, '//');
    }

    /**
     * 调用处理器：`Class@method` 或 callable
     */
    protected function invokeHandler(mixed $handler)
    {
        if (is_string($handler) && str_contains($handler, '@')) {
            [$class, $method] = explode('@', $handler, 2);

            $instance = $this->app->make($class);

            $this->request
                ->setController($this->controllerOf($class))
                ->setAction($method);

            $reflect = new \ReflectionMethod($instance, $method);
            $vars    = $this->request->param();

            return $this->autoResponse($this->app->invokeReflectMethod($instance, $reflect, $vars));
        }

        if (is_callable($handler)) {
            return $this->autoResponse($this->app->invoke($handler));
        }

        throw new HttpException(500, 'No URL handler registered');
    }

    /**
     * 从控制器 FQCN 推导 ViewScope 用的控制器名
     *
     * `plugin\wisedocs\controller\Index`            → `Index`
     * `plugin\wisecms\controller\index\Search`       → `index\Search`
     * 没有 `\controller\` 段（callable / 非常规类）时退化为类短名。
     */
    private function controllerOf(string $class): string
    {
        $marker = '\\controller\\';
        $pos    = strpos($class, $marker);

        if ($pos !== false) {
            return substr($class, $pos + strlen($marker));
        }

        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }
}
