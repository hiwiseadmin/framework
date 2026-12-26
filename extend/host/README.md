# extend/host —— 宿主个性化目录

只属于本站的实现与配置。**升级框架、插件或 wise-* 包都不会覆盖这里。**

## 放什么

- 扩展点 / 契约的宿主实现（例如 `plugin\wisecms\contract\PluginCatalogSourceInterface`）
- 只在本站成立的数据源、字段映射、站点级开关
- 对 wise-* 包行为的局部替换（通过容器绑定，不改 `vendor/`）

## 不放什么

- 框架能力（`extend/wise/`）、插件内核（`extend/plugin/`）
- 插件本体（`plugins/`）、包（`packages/`、`vendor/`）
- 通用能力：多个站点都要用的，应该做成插件或公开包，而不是留在这里

## 命名与加载

- 目录 `extend/host/` ↔ 命名空间 `host\`（composer 的 PSR-0 已覆盖，无需改 `composer.json`）
- 例：`extend/host/catalog/MarketCatalogSource.php` → `host\catalog\MarketCatalogSource`

## 绑定方式

在 `config/host.php` 写「契约 → 实现」，`app\AppService::register()` 统一注册进容器：

```php
'bindings' => [
    \plugin\wisecms\contract\PluginCatalogSourceInterface::class
        => \host\catalog\MarketCatalogSource::class,
    // 单一用途契约也走绑定：市场评价资格用，不占用框架扩展点
    \wise\market\contract\InstallEvidenceProviderInterface::class
        => \host\plugin\InstallEvidenceProvider::class,
],
```

插件 / 包只 `app(Interface::class)`，不认具体实现；宿主换实现只改这里。

## 扩展点注册

`config/host.php` 的 `ext_points` 由 `app\AppService::boot()` 统一注册：

```php
'ext_points' => [
    'member.feature' => [
        'host:plugin-market' => \host\member\PluginMarketFeature::class,
    ],
],
```

- 扩展点由对应插件声明（如 member 的 `member.feature`）；插件未安装时该条自动跳过。
- 示例：`host\member\PluginMarketFeature` 在会员中心注册「插件市场」入口（portal、匿名可见）；
  `host\member\MyPluginsFeature`（我的插件）只在配置 `MEMBER_MY_PLUGINS_URL` 后注册，避免假链接。
- 页面数据仍走各自的契约（如授权列表用 `GrantProviderInterface::grants()`），不在入口里读表。

## 已落地示例

| 实现 | 契约 | 用途 |
|:--|:--|:--|
| `host\catalog\MarketCatalogSource` | `plugin\wisecms\contract\PluginCatalogSourceInterface` | 优先调 `index/catalog` 批量导出（无 N+1），旧市场回退 list + detail |
| `host\plugin\MarketReviewGateway` | `app\common\contract\PluginReviewGatewayInterface` | 后台「评价」入口：会员会话 + 市场 Web 端点 |
| `host\plugin\InstallEvidenceProvider` | `wise\market\contract\InstallEvidenceProviderInterface` | 市场评价资格：本地安装时间 |
| `host\member\CatalogNameResolver` | `app\common\contract\PluginNameResolverInterface` | 会员中心「我的插件」显示名（读 wisecms 档案） |
| `host\member\PluginMarketFeature` | `plugin\member\contract\AbstractMemberFeature` | 会员中心「插件市场」入口 |
| `host\member\MyPluginsFeature` | `plugin\member\contract\AbstractMemberFeature` | 会员中心「我的插件」入口（宿主页 `/member/plugins`） |

同步命令：

```bash
# 用宿主绑定的数据源（config/host.php）
php think wisecms:catalog sync

# 或用本地 JSON（联调 / 离线）
php think wisecms:catalog sync --file=catalog.json
```
