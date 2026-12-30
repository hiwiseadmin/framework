<?php
declare(strict_types=1);

namespace plugin\contract;

/**
 * 插件显示名解析（宿主实现）
 *
 * 框架侧只拿到插件标识（ident），显示名可能来自站点内容、市场或其它来源。
 * 框架（插件 SDK）不应认识任何具体内容源，因此只定义契约，
 * 由宿主在 `extend/host/` 实现并在子域服务（MemberService::register）绑定。
 */
interface PluginNameResolverInterface
{
    /**
     * @param array<int, string> $idents
     * @return array<string, string> ident => 显示名（解析不到的 ident 不返回）
     */
    public function names(array $idents): array;
}
