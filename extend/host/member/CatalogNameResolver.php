<?php
declare(strict_types=1);

namespace host\member;

use app\common\contract\PluginNameResolverInterface;

/**
 * 插件显示名解析（宿主实现）
 *
 * 归属：`extend/host/`。名称来自 wisecms 已同步的档案模型；
 * 框架侧（`app/member`）只认 `PluginNameResolverInterface`，不引用 wisecms。
 * wisecms 未安装 / 未初始化时返回空数组，调用方回退为插件标识。
 */
final class CatalogNameResolver implements PluginNameResolverInterface
{
    public function names(array $idents): array
    {
        $idents = array_values(array_unique(array_filter(
            array_map(static fn ($ident): string => trim((string) $ident), $idents),
            static fn (string $ident): bool => $ident !== ''
        )));

        if ($idents === []) {
            return [];
        }

        $service = \plugin\wisecms\service\catalog\CatalogService::class;

        if (!class_exists($service)) {
            return [];
        }

        try {
            $wanted = array_flip($idents);
            $names  = [];

            foreach ((new $service())->list(500)['items'] as $item) {
                $ident = (string) ($item['ident'] ?? '');

                if (isset($wanted[$ident])) {
                    $names[$ident] = (string) ($item['name'] ?? $ident);
                }
            }

            return $names;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
