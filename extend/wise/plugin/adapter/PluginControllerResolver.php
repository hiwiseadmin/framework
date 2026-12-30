<?php

declare(strict_types=1);

namespace wise\plugin\adapter;

use think\helper\Str;

/**
 * 插件控制器解析器（唯一真源）
 *
 * 背景：`/plugin/{ident}/{controller}/{action}` 是插件唯一的 HTTP 传输层，
 * **前后台同构** —— 是否鉴权不由 URL 层级或命名空间决定，而由控制器继承的基类决定：
 *   - `plugin\BaseController` 子类 → 受 {@see \app\plugin\middleware\PluginAdminAuth} 守护；
 *   - `plugin\FrontController` / `plugin\ApiController` → 匿名 / JWT，不受其守护。
 *
 * 因此本解析器只回答「这个类在哪」，不回答「它是前台还是后台」。
 * 调度器（{@see \app\plugin\dispatch\PluginDispatch}）与鉴权守卫
 * （{@see \app\plugin\middleware\PluginAdminAuth}）必须共用本实现：
 * 两者解析结果一旦不一致，守卫会因 `$class === null` 而放行，
 * 形成「调度器能进、守卫不认识」的静默越权。
 *
 * 解析顺序（命中即停）：
 *   1. `plugin\{ident}\controller\{Controller}`
 *   2. `plugin\{ident}\controller\{Controller}Controller`
 *   3. `plugin\{ident}\controller\index\{Controller}`
 *   4. `plugin\{ident}\controller\index\{Controller}Controller`
 *
 * 为什么根级优先：`/plugin/{ident}/{controller}/{action}` 历史上指向后台控制器
 * （如 `/plugin/wisecms/category/index`）。若 index 级同名控制器先命中，
 * 后台页面会被前台控制器「顶替」，等于绕过 RBAC。需要 index 级同名控制器时，
 * 用点号显式指定层级：`index.category` → `controller\index\Category`。
 */
final class PluginControllerResolver
{
    /** 隐式回退的层级顺序：根级 → index 级 */
    private const LEVELS = ['', 'index'];

    /** 显式层级（点号 / 反斜杠）允许的最大层级深度，防御异常输入 */
    private const MAX_DEPTH = 3;

    /**
     * 解析控制器类名
     *
     * @param string $ident      插件标识（小写字母开头，允许数字/下划线/中划线）
     * @param string $controller 控制器段：`category`（隐式回退）或 `index.category` / `index\Category`（显式层级）
     *
     * @return string|null 完整类名；不存在返回 null
     */
    public static function resolve(string $ident, string $controller): ?string
    {
        $ident      = trim($ident);
        $controller = trim($controller);

        if (preg_match('/^[a-z][a-z0-9_\-]*$/', $ident) !== 1) {
            return null;
        }

        foreach (self::candidates($controller) as $relative) {
            $class = 'plugin\\' . $ident . '\\controller\\' . $relative;

            if (class_exists($class)) {
                return $class;
            }
        }

        return null;
    }

    /**
     * 候选相对类路径（不含 `plugin\{ident}\controller\` 前缀）
     *
     * 返回顺序即优先级；非法输入返回空数组（调用方按「不存在」处理）。
     *
     * @return string[]
     */
    public static function candidates(string $controller): array
    {
        $controller = trim($controller);

        if ($controller === ''
            || preg_match('/^[A-Za-z][A-Za-z0-9_.\\\\\-]*$/', $controller) !== 1
        ) {
            return [];
        }

        if (str_contains($controller, '.') || str_contains($controller, '\\')) {
            $segments = array_values(array_filter(
                preg_split('#[.\\\\]#', $controller) ?: [],
                static fn (string $segment): bool => trim($segment) !== ''
            ));

            if ($segments === [] || count($segments) > self::MAX_DEPTH) {
                return [];
            }

            $name = Str::studly((string) array_pop($segments));
            if ($name === '') {
                return [];
            }

            $path = implode('\\', array_map(
                static fn (string $segment): string => trim($segment),
                $segments
            ));

            $base = $path === '' ? $name : $path . '\\' . $name;

            return [$base, $base . 'Controller'];
        }

        $name = Str::studly($controller);
        if ($name === '') {
            return [];
        }

        $candidates = [];
        foreach (self::LEVELS as $level) {
            $base = $level === '' ? $name : $level . '\\' . $name;

            $candidates[] = $base;
            $candidates[] = $base . 'Controller';
        }

        return $candidates;
    }
}
