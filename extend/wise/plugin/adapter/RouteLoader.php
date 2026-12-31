<?php

declare(strict_types=1);

namespace wise\plugin\adapter;

use think\facade\Route;
use wise\support\context\ContextualLogger;

/**
 * 路由加载器 — 加载插件的路由定义文件。
 *
 * 支持两种路由类型：
 * - plugin.php：插件传输层路由，URL 为 `/plugin/{ident}/...`（前台功能端点 + 后台）
 * - api.php：API 路由（应用名 = api 时自动加载）
 *
 * `route/index.php` 不由本类加载：它注册的是**无前缀**全局路由，由
 * {@see \wise\plugin\WiseBootServiceProvider::registerRoute()} 直接 include。
 * 该文件**允许存在**（如 shortlink 的 `/s/<code>`），但要注意两点：
 *   1. 前台展示页不应写在这里 —— 交给 URL 空间（host + prefix → 插件 + 入口/规则）；
 *   2. 它与空间前缀是「路由先于 miss」的抢占关系，首段重叠会盖住空间。
 */
class RouteLoader
{
    /**
     * 插件目录根路径。
     *
     * @var string
     */
    protected string $pluginPath;

    public function __construct()
    {
        $this->pluginPath = plugin_path();
    }

    /**
     * 加载插件路由。
     *
     * @param string $pluginIdent 插件标识
     * @param bool   $isApi       是否为 API 请求
     * @return void
     */
    public function load(string $pluginIdent, bool $isApi = false): void
    {
        $pluginDir = $this->pluginPath . $pluginIdent . DIRECTORY_SEPARATOR;

        $routeFile = $isApi
            ? $pluginDir . 'route' . DIRECTORY_SEPARATOR . 'api.php'
            : $pluginDir . 'route' . DIRECTORY_SEPARATOR . 'plugin.php';

        if (!file_exists($routeFile)) {
            return;
        }

        try {
            if ($isApi) {
                Route::group(function () use ($routeFile) {
                    include $routeFile;
                });
            } else {
                Route::group('plugin/' . $pluginIdent, function () use ($routeFile) {
                    include $routeFile;
                });
            }
        } catch (\Throwable $e) {
            ContextualLogger::error(sprintf(
                '插件 "%s" 路由注册失败: %s',
                $pluginIdent,
                $e->getMessage()
            ));
            if (config('app.debug')) {
                throw $e;
            }
        }
    }
}
