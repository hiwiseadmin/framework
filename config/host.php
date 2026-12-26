<?php
/**
 * 宿主个性化配置
 *
 * 这里放「只属于本站」的实现与参数：扩展 / 插件 / wise-* 包的契约实现、私有数据源、
 * 站点级开关。升级框架、插件或包都不会覆盖本文件与 extend/host/。
 *
 * 约定：
 *   - 实现类放在 extend/host/（PSR-0 根命名空间 host\），无需改 composer.json；
 *   - 「契约 → 实现」的绑定写在本文件 bindings 里，由 app\AppService 注册进容器；
 *   - 插件 / 包只依赖契约（interface），宿主在这里替换实现。
 */
$myPluginsUrl = trim((string) env('MEMBER_MY_PLUGINS_URL', '')) ?: '/member/plugins';

return [
    // 容器绑定：抽象（接口） => 宿主实现
    'bindings' => [
        // 插件市场档案数据源：wisecms 只认契约，市场字段映射留在宿主
        \plugin\wisecms\contract\PluginCatalogSourceInterface::class
            => \host\catalog\MarketCatalogSource::class,
        // 安装证据：wise-market 评价资格用（单一用途，走容器绑定而非扩展点）
        \wise\market\contract\InstallEvidenceProviderInterface::class
            => \host\plugin\InstallEvidenceProvider::class,
        // 后台「评价」网关：框架只认契约，市场地址与响应结构留在宿主
        \app\common\contract\PluginReviewGatewayInterface::class
            => \host\plugin\MarketReviewGateway::class,
        // 会员中心插件显示名：框架不引用 wisecms，由宿主解析
        \app\common\contract\PluginNameResolverInterface::class
            => \host\member\CatalogNameResolver::class,
    ],

    // 扩展点注册：扩展点常量 => [注册名 => 实现类]
    'ext_points' => [
        // 会员中心功能入口（member 插件声明；未安装 member 时自动跳过）
        'member.feature' => [
            'host:plugin-market' => \host\member\PluginMarketFeature::class,
            'host:my-plugins'    => \host\member\MyPluginsFeature::class,
        ],
    ],

    // 会员中心「我的插件」页面地址（宿主页；置空则回退 /member/plugins）
    'member' => [
        'my_plugins_url' => $myPluginsUrl,
    ],

    // 宿主私有参数（不随插件 / 包分发）
    'catalog' => [
        'market' => [
            // 市场列表接口（需站点已配置市场访问令牌，含 market:read；留空时同步命令会明确提示未配置）
            'endpoint' => env('MARKET_API_URL', ''),
            // 详情接口：留空时按列表端点推导（.../list → .../detail）
            'detail_endpoint' => env('MARKET_DETAIL_API_URL', ''),
            // 批量导出接口：留空时按列表端点推导（.../list → .../catalog），优先于列表+详情
            'catalog_endpoint' => env('MARKET_CATALOG_API_URL', ''),
            // 是否逐条拉详情（能力清单 / 适用场景 / 已知限制只在详情接口里）
            'with_detail' => true,
            // 用于拼 source_url 的站点地址
            'site_url' => env('SITE_URL', ''),
            'timeout'  => 15,
            'limit'    => 100,
        ],
    ],
];
