<?php
declare(strict_types=1);

namespace app\common\contract;

/**
 * 插件显示名解析（宿主实现）
 *
 * 会员中心的「我的插件」只拿到插件标识；显示名可能来自站点内容、市场或其它来源。
 * 框架侧不应认识具体插件（如 wisecms 的档案模型），因此只定义契约，
 * 由宿主在 `extend/host/` 实现并绑定。
 */
interface PluginNameResolverInterface
{
    /**
     * @param array<int, string> $idents
     * @return array<string, string> ident => 显示名（解析不到的 ident 不返回）
     */
    public function names(array $idents): array;
}
