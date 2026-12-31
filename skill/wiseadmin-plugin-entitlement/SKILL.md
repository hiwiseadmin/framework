---
name: wiseadmin-plugin-entitlement
description: |
  插件接入 WiseAdmin 授权能力协议（Entitlement）的接入模板与边界（第三方开发者视角）。
  覆盖消费方判权（EntitlementGate）、身份提供者（IdentityProvider）、授权提供者（GrantProvider）
  的最小实现与注册时序、fail-closed 语义、资源/动作约定、缓存与 revision、自检命令。
  触发词：付费内容、授权判定、EntitlementGate、entitlement.provider、identity.provider、
  Decision、Subject、GrantProvider、插件卖插件、购买后可见、许可、licensed。
source: vendor/wiseadmin/wise-support/src/contracts/entitlement/ + 仓库 docs/wise-entitlement-protocol-design.md
updated: 2026-12-10
verify_note: 2026-12-10 对照 wise-support 契约、ExtPoints 常量与 EntitlementGate 实现逐项核对。
---

# 接入授权能力（Entitlement）

> 入口与硬约束见 [`../../AGENTS.md`](../../AGENTS.md)。
> 本文件只回答：**插件要判「谁能看/用」时怎么写**，以及**自己卖东西时怎么把授权事实接进来**。

## 1. 先分清你是哪一方

| 你的处境 | 要实现的 | 入口 |
|:--|:--|:--|
| 内容/功能需要「购买后可见」 | 只调 Gate，不实现任何 provider | `EntitlementGate::decision()` |
| 自己卖插件/服务，授权记录在自己的表 | `GrantProviderInterface`（GP） | `ExtPoints::ENTITLEMENT_PROVIDER` |
| 有自己的登录体系（非 member） | `IdentityProviderInterface`（IdP） | `ExtPoints::IDENTITY_PROVIDER` |
| 官方会员 + 官方市场 | 不用写代码 | `member` 与 `wise-market` 已注册 |

**不要读 `market_licenses`、不要 import `wise\market\model\License`、不要读 `session('member_id')`**。
`plugin:audit` 已内置 3 条 `code.regex.entitlement_*` 规则，命中即为 warn。

## 2. 消费方：3 行判权

```php
use wise\support\contracts\entitlement\Actions;
use wise\support\entitlement\EntitlementGate;

$decision = app(EntitlementGate::class)->decision('plugin:acme_ticket', Actions::READ);

if (!$decision->allowed) {
    // $decision->reason: anonymous / no_license / expired / revoked / no_provider / error
}
```

- 资源串固定 `{namespace}:{key}`，官方市场只认 `plugin:{manifest.name}`；
- 列表页不要循环调 `decision()`：先 `grants()` 一次取回 `GrantSet`，再用 `resources()` 做一次 `whereIn`；
- 未登录 / 已冻结 / 未装 member → `subject()` 为 `null`，判定返回 `anonymous`，不要自己读会话。

## 3. 身份提供者（自己的登录体系才需要）

```php
namespace plugin\acme_shop\auth;

use wise\support\contracts\entitlement\IdentityProviderInterface;
use wise\support\contracts\entitlement\Subject;

final class ShopIdentityProvider implements IdentityProviderInterface
{
    public function realm(): string
    {
        return 'acme';                       // 账号体系标识；与 member 不共用就用自己的
    }

    public function resolve(mixed $context = null): ?Subject
    {
        $id = acme_current_user_id();        // 未登录 / 已冻结 / 已注销 → null
        return $id === null ? null : new Subject('acme', (int) $id);
    }
}
```

- `realm` 是**账号体系**，不是登录方式：微信/手机号/密码登录必须收敛到同一个 `id`；
- 用不同 realm 时，消费方要显式 `$gate->subject('acme')`，或由宿主配置
  `entitlement.default_realm = acme`（该配置文件可选，不随包分发）。

## 4. 授权提供者（自己卖东西）

```php
namespace plugin\acme_shop\service;

use wise\support\contracts\entitlement\{Actions, Decision, Grant, GrantProviderInterface, GrantSet, Reasons, Subject};

final class ShopGrantProvider implements GrantProviderInterface
{
    public function name(): string { return 'acme-shop'; }

    public function revision(): int { return (int) cache('acme:ent_rev'); }   // 变更时 +1，可先返回 0

    public function decide(Subject $subject, string $resource, string $action = Actions::READ): Decision
    {
        if ($subject->realm !== 'acme' || !str_starts_with($resource, 'plugin:')) {
            return Decision::deny(Reasons::NO_PROVIDER, $this->revision(), 'acme-shop');
        }

        $order = Order::where('buyer_id', $subject->id)
            ->where('ident', substr($resource, 7))
            ->find();

        if (!$order) {
            return Decision::deny(Reasons::NO_LICENSE, $this->revision(), 'acme-shop');
        }

        if ($order->expires_at && strtotime($order->expires_at) < time()) {
            return Decision::deny(Reasons::EXPIRED, $this->revision(), 'acme-shop', $order->expires_at);
        }

        return Decision::allow($this->revision(), $order->expires_at, 'acme-shop');
    }

    public function grants(Subject $subject): GrantSet
    {
        $items = [];

        foreach (Order::where('buyer_id', $subject->id)->where('status', 1)->select() as $order) {
            $items[] = new Grant('plugin:' . $order->ident, [Actions::READ], $order->expires_at);
        }

        return new GrantSet($items, $this->revision());
    }
}
```

要点：

- `decide()` **不按 status 过滤**，才能区分「没买 / 过期 / 吊销」；
- `Decision::deny()` 的 `source` 默认是 `gate`（表示 Gate 自己合成），provider 拒绝时要显式传自己的名字；
- `grants()` 只返回 `read` 级别；`run` / `download` 依赖域名，必须走 `decide()`；
- 授权变化（签发/吊销/过期懒更新）时推进 `revision()` 并 `Event::trigger('entitlement.changed', [...])`，
  Gate 会据此放弃缓存。

## 5. 注册：只在 `boot()`，不要放 `register()`

```php
// plugin/acme_shop/BootServiceProvider.php::boot()
use wise\support\ExtPoint;
use wise\support\ExtPoints;

ExtPoint::register(ExtPoints::IDENTITY_PROVIDER, 'acme', \plugin\acme_shop\auth\ShopIdentityProvider::class);
ExtPoint::register(ExtPoints::ENTITLEMENT_PROVIDER, 'acme-shop', \plugin\acme_shop\service\ShopGrantProvider::class);
```

- 扩展点由 `wise-support` 在 `register()` 阶段 `definePoint()`；插件在 `register()` 注册会撞上
  「契约未定义」，要等 `boot()`；
- 同一个 `realm` 只能有一个 IdP（同名后注册者覆盖）；`entitlement.provider` 是单活跃点，
  切换实现属于安全操作，必须经宿主授权（能力市场里点「设为活跃」需要管理员登录）。

## 6. fail-closed：只返回结果，不抛异常

| 情况 | 正确做法 |
|:--|:--|
| 未登录 / 冻结 | `resolve()` 返回 `null`（不要抛） |
| 没买 | `Decision::deny(Reasons::NO_LICENSE, ...)` |
| 过期 / 吊销 | `Reasons::EXPIRED` / `Reasons::REVOKED` |
| 资源不归你管 | `Reasons::NO_PROVIDER` |
| 数据库挂了 | 让异常抛出即可：Gate 会转成 `error` 并降级为不可见，不会 500 |
| 无 provider / 资源为空 | Gate 直接返回 `no_provider`，不要自己伪装成 `no_license` |

## 7. 自检

```bash
php think plugin:audit --plugin=acme_shop     # 不应命中 code.regex.entitlement_*
```

验收矩阵（与协议文档 §12 同口径）：

- 未装 provider → 试读页 `no_provider`，无 5xx；
- 游客 → `anonymous`；已登录未买 → `no_license`；
- 已买 → 全文；过期 → `expired`；吊销后下一次判定 → `revoked`；
- 卸载 member → 非 `public` 全部试读，`public` 不受影响。

## 8. 常见坑

| 现象 | 原因 |
|:--|:--|
| 注册了 provider 但 `no_provider` | 注册在 `register()`；或扩展点名写错（`entitlement.provider` ≠ `entitlement`） |
| 换绑微信后授权丢了 | IdP 返回了 openid 而不是会员主键；`Subject::$id` 必须是账号体系主键 |
| 列表页出现「买了却看不到」 | 列表用 `decide()` 逐条判定或自己拼 SQL；应 `grants()->resources()` + `whereIn` |
| 吊销后还能看 | 缓存未失效：`revision()` 没推进，或没触发 `entitlement.changed` |
| 常驻运行时串身份 | 把 `Subject` 存静态属性/全局变量；Gate 已按请求 memo，消费方不要二次缓存 |
