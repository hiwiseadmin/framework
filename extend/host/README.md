# extend/host —— 宿主个性化目录

只属于本站的实现与配置。**升级框架、插件或 wise-* 包都不会覆盖这里。**

## 放什么

- 扩展点 / 契约的宿主实现（例如某个 `*ProviderInterface` 的具体实现）
- 只在本站成立的数据源、字段映射、站点级开关
- 对 wise-* 包 / 插件行为的局部替换（通过容器绑定，不改 `vendor/`）
- 只属于本站的 CLI 命令（`extend/host/command/`，通过 `extend.json` 的 `commands` 注册，不写 `config/console.php`）

## 不放什么

- 框架能力（`extend/wise/`）、插件内核（`extend/plugin/`）
- 插件本体（`plugins/`）、包（`packages/`、`vendor/`）
- 通用能力：多个站点都要用的，应该做成插件或公开包，而不是留在这里

## 命名与加载

- 目录 `extend/host/` ↔ 命名空间 `host\`（composer 的 PSR-0 已覆盖，无需改 `composer.json`）
- 例：`extend/host/member/controller/Plugins.php` → `host\member\controller\Plugins`

## 接入点（自包含服务，不改框架）

### 1. 各子域服务 —— `extend.json` + `think\Service`

`extend/host/extend.json` 声明各子域的服务，框架的扩展加载器自动发现并注册
（与 `extend/wise/` 同款，各目录功能独立）：

```json
{
    "services": [
        "host\\member\\MemberService",
        "host\\catalog\\CatalogService",
        "host\\plugin\\PluginService"
    ]
}
```

每个子域服务自包含：`register()` 里做容器绑定，`boot()` 里注册扩展点 / 视图 scope / 路由。
框架侧（`app\AppService`）不读取宿主的绑定与扩展点。

### 2. 纯数据 —— `config/host.php`

只放「纯数据参数」（私有端点、站点级开关），由各子域实现类自行读取；
不承载绑定 / 扩展点声明。

### 3. CLI 命令 —— `extend.json` 的 `commands`

官网/宿主私有命令放 `extend/host/command/`（命名空间 `host\command`），
在 `extend/host/extend.json` 声明即可，**不要写进 `config/console.php`** ——
`console.php` 随框架发包，而 `extend/host/` 与 `extend.json` 不随包发行，这样两边都保持干净。

```json
{
    "services": ["host\\member\\MemberService"],
    "commands": [
        "host\\command\\ChangelogInit",
        "host\\command\\ChangelogImport"
    ]
}
```

`ExtendLoaderService` 会把它们注册到控制台（与 `extend/wise/extend.json` 同款），
命令名仍取类内 `setName()`（如 `changelog:init`）。

## 示例

### 容器绑定（register）

```php
// extend/host/catalog/CatalogService.php
class CatalogService extends \think\Service
{
    public function register(): void
    {
        $this->app->bind(
            \Some\Contract\FooProviderInterface::class,
            \host\catalog\FooProvider::class
        );
    }
}
```

插件 / 包只 `app(FooProviderInterface::class)`，不认具体实现；宿主换实现只改这里。

### 扩展点 / 视图 / 路由（boot）

```php
// extend/host/member/MemberService.php
class MemberService extends \think\Service
{
    public function boot(): void
    {
        // 会员中心功能入口（member 插件声明；未安装时自动跳过）
        \wise\support\ExtPoint::register('member.feature', 'host:foo', \host\member\FooFeature::class);

        // 注册视图 scope：extend/host/member/view → 'host'
        \app\common\view\ViewScope::register('host', __DIR__ . '/view');

        // 投递会员路由
        Routes::register();
    }
}
```

### 应用路由（Routes → ExtPoint 动态落地）

```php
// extend/host/member/Routes.php
\wise\support\ExtPoint::register(
    \wise\support\ExtPoints::ROUTE_MEMBER,
    'host:foo',
    static function (): void {
        require __DIR__ . '/route/member.php';
    }
);
```

```php
// extend/host/member/route/member.php
use think\facade\Route;

Route::get('foo', \host\member\controller\FooController::class . '@index');
```

路由按应用内相对前缀声明（如 `/member/foo`），由框架既有 `applyRoutes()` 落地，
与 wise-* 包 / 插件的动态路由机制一致。

### 视图（member 目录内 view + host scope）

目录（视图随服务放在对应子目录内，`extend/host/member/` 自包含）：

```
extend/host/member/view/foo/index.html
```

控制器内：

```php
return $this->fetch('host@foo/index', [/* 模板变量 */]);
```

### 纯数据（config/host.php）

```php
// config/host.php —— 只放私有端点 / 站点级开关
return [
    'catalog' => [
        'market' => [
            'endpoint' => env('MARKET_API_URL', ''),
        ],
    ],
];
```

实现类里 `config('host.catalog.market.endpoint')` 读取。
