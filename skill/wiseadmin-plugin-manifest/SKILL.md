---
name: wiseadmin-plugin-manifest
description: |
  WiseAdmin 插件 manifest.json 字段全表与语义（第三方开发者视角）。涵盖必填字段、菜单/权限节点、
  config tab 数组（顺序即排序）与字段键、seed 三态、compatible_with 兼容范围、slots、
  vendor、api、publish、capabilities、mcp（MCP 能力提供者），以及兼容键/废弃键与最小合规示例。
  触发词：manifest.json、插件清单、menus、permissions、config、config_schema、seed、compatible_with、
  publish、capabilities、mcp、vendor、slots、manifest 字段、字段不生效。
source: src/extend/wise/plugin/manifest.schema.json + src/extend/wise/plugin/README.md §10
updated: 2026-12-18
verify_note: 2026-12-21 以 manifest.schema.json 与 AuditRunner（KNOWN_FIELDS/校验）逐字段核对（新增 ai_schema：wise-agent / wise-rag 消费）。
---

# manifest.json 字段全表

> 入口与硬约束见 [`../../AGENTS.md`](../../AGENTS.md)（第 5 节给最小合规示例）。
> 本文件只回答“有哪些字段、写什么类型、谁消费、写错会怎样”。

## 1. 必填与常用字段

| 字段 | 类型 | 必填 | 默认 | 消费点 / 说明 |
|:--|:--|:--:|:--|:--|
| `name` | string | ✅ | — | 插件唯一标识。必须与目录名一致；`a-z0-9_`，2–50 位；不能用保留词（admin/common/system/index/plugin/app/api） |
| `version` | string | ✅ | — | 语义化版本（`1.0.0`）；用于依赖比对与升级判断 |
| `title` | string | — | `name` | 显示名（后台/市场），同时是插件菜单根容器的标题；缺省回退 `name` |
| `description` | string | — | — | 市场详情与审核判断的第一手信息 |
| `author` | string | — | — | 作者署名 |
| `develop` | bool | — | `false` | 仅后台展示区分；**`true` 的包不允许发布** |
| `service_provider` | string | — | `plugin\{name}\BootServiceProvider` | 插件启动类；必须在 `plugin\{name}\` 下并继承 `WiseBootServiceProvider` |
| `seed` | enum | — | `required` | `required` 基线数据（装完即执行，失败回滚）/ `demo` 演示数据（默认跳过）/ `none` 不执行 |
| `compatible_with` | string \| string[] | — | 未声明=未知 | 框架兼容范围（Composer 语法，数组=任一满足）；不满足时安装/升级被拒，`--ignore-compat` 可绕 |
| `dependencies` | object | — | `{}` | 插件间依赖 `{ident: "^1.0"}`；缺失则不加载且不能启用 |
| `packages` | object | — | `{}` | Composer 库包依赖；字符串=硬依赖，对象可写 `{constraint, required:false}` 软依赖 |
| `icon` | string \| object | — | — | 插件图标（启动台与菜单根容器共用）：`bi` / `image` / `emoji`，对象需 `value`，可带 `color`；菜单根节点取 bi 形态的 `value` |
| ~~`menu`~~ | object | — | — | **已废弃**：根容器标题取顶层 `title`、图标取顶层 `icon`；`sort` 及其余字段不再读取。仅为兼容存量清单保留 |
| `menus` | array | — | `[]` | 后台菜单树（见 §2）；安装时写入，卸载/停用按生命周期处理 |
| `permissions` | array | — | `[]` | **无法由菜单派生**的独立权限（见 §3） |
| `config` | array | — | `{}` | 配置项声明，**唯一入口**：tab 数组 `[{title?, groups}]`，顺序即排序（见 §4） |
| ~~`config_tabs`~~ / ~~`config_groups`~~ | object | — | — | **已废弃**：标题写进 `config[].title` 与 `config[].groups[].title`；框架仍兼容旧声明 |
| `slots` | array \| object | — | — | 前端插槽注入（`slot` / `component` / `title` / `icon` / `props`） |
| `vendor` | object | — | — | 第三方 PSR-4 命名空间：`{命名空间: 相对插件根路径}` |
| `api` | object | — | — | API 版本策略：`versions` / `default_version` / `require_version` / `deprecated` |
| `publish` | object | — | — | 额外静态资源映射 `{源相对插件根: 目标相对应用根（public/ 开头）}` |
| `capabilities` | object | — | — | 能力协商：`requires`（必需缺失阻断）+ `provides.services`（仅诊断建议） |
| `mcp` | object | — | — | MCP 能力提供者声明（wise-mcp 的 `McpProviderDiscovery` 扫描并注册）：`tools` / `tool_providers`、`resources` / `resource_providers`、`prompts` / `prompt_providers`，值为 Provider 类名或类名数组 |
| `ai_schema` | object | — | — | AI 能力声明：wise-agent 消费 `auto_introspect` / `business_capabilities` / `table_descriptions`；wise-rag 消费 `knowledge_kb_key` / `knowledge_sources`（`provider`: `table`/`attachment`/`manual`，`config`、`sync_mode`、`chunk`）实现知识库零接入 |

## 2. `menus` 节点

| 键 | 类型 | 必填 | 说明 |
|:--|:--|:--:|:--|
| `name` | string | ✅ | 菜单标题 |
| `type` | enum | ✅ | `dir`（分组）/ `menu`（页面）/ `button`（动作，仅用于派生权限） |
| `path` | string | — | `/plugin/{ident}/{controller}/{action}`；`dir` 可为空；`button` 用动作级 path |
| `icon` | string | — | Bootstrap Icons 类名，如 `bi bi-ticket` |
| `sort` | int | — | 排序（升序） |
| `status` | 0\|1 | — | 1 显示（缺省） |
| `component` | string | — | 前端组件标识（特殊页面用） |
| `children` | array | — | 子节点；兼容别名 `child` / `childlist`，**推荐 `children`** |

规则：

- 菜单 `path` 会自动派生权限点（ident/method），**不要在 `permissions` 里重复声明**；
- 方法敏感规则见 `config/menu_permission.php`（**方法集合**语义）：
  - 首选命名：`edit` = GET 表单页，`update` = POST 保存，`save|status` = POST；
  - 歧义后缀已容错：`edit|create` → `GET,POST`，`delete|remove` → `POST,DELETE`，其余默认 GET；
  - 个别路由不符约定时，在 `method.overrides` 里按完整 path 精确指定；
  - 同路径混用 GET/POST 仍禁止（RBAC 白名单下必 403），请拆成 `edit_form` + `update`；
- `button` 节点只为派生权限存在，不要指望它出现在导航里；
- 菜单写错最常见的两个原因：键名写成 `menu`（少 s）、`path` 与实际路由不一致（用 `plugin:menu-derive --check` 查）。
- 插件菜单根容器的标题/图标**只取顶层 `title` / `icon`**，不要再写 `menu` 块。

## 3. `permissions` 节点

| 键 | 类型 | 必填 | 说明 |
|:--|:--|:--:|:--|
| `name` | string | ✅ | 权限名称（授权界面展示） |
| `ident` | string | ✅ | 形如 `{ident}.{controller}.{action}`（如 `acme_ticket.ticket.export`） |
| `method` | string | — | HTTP 方法；缺省按路径推导 |
| `type` | string | — | `custom` = 独立权限；值为 `menu` 的项会被跳过 |
| `description` | string | — | 授权界面辅助说明 |

## 4. `config` tab 数组（顺序即排序）

```jsonc
"config": [
  {
    "title": "站点设置",
    "groups": [
      {
        "title": "基础设置",
        "items": {
          "site_name": { "type": "string", "title": "站点名称", "value": "我的网站" }
        }
      },
      { "title": "内容与评论", "items": { /* … */ } }
    ]
  },
  {
    "title": "接口输出",
    "groups": [
      { "items": { "feed_enable": { "type": "boolean", "title": "开启订阅", "value": true } } }
    ]
  }
]
```

- 顶层数组的每一项是一个 tab，数组顺序就是展示顺序（**没有 `sort`**）。
- `groups` **必填且必须是数组**（只有一个分区也写 `[{title?, items}]`）；`items` 里每个键即落库键。
- 显隐规则：仅 1 个 tab 且 `title` 为空 → 不渲染 tab 栏，有 `title` → 单标签页；多个 tab 且 `title` 为空 → 自动显示 `Tab N`。分区同理（单分区空标题不显示，多分区空标题显示 `Group N`）。
- tab / group 不参与取值；内部 id 由序号生成（`tab-1`、`group-1-2`）。
- 字段级 `tab` / `group` / `sort` 在数组结构下不生效；旧的平铺写法（字段自带 `tab` / `group`，含数组 list + `name`）仍被兼容，`plugin:audit` 会提示迁移。

单字段键：`type`、`title`、`value`/`default`（`value` 优先）、`options`（`select/radio/checkbox` 必填）、`tips`/`description`、`required`。

`type` 取值：`string/text/textarea/number/select/radio/checkbox/switch/boolean/color/date/editor/image/array`
（`switch` 与 `boolean` 等价，均渲染为开关并强转布尔）。

读取：`PluginConfigFacade::get('{ident}.{key}', $default)` —— key 必须是两段点号格式。

## 5. `seed` 语义（决定“装完库里有什么”）

| 值 | 安装 | 升级 | 失败处理 | 适用 |
|:--|:--|:--|:--|:--|
| `required`（缺省） | 执行 | 执行 | **回滚 + 阻断安装** | 默认站点、内容模型、栏目等“缺了就是半个系统”的基线数据 |
| `demo` | **跳过** | 跳过 | 只告警 | 示例内容/演示数据；`plugin:install --with-demo` 才写入 |
| `none` | 不执行 | 不执行 | — | 明确没有 seeds |

> - Seeder 写在 `database/seeds/`，文件名须符合 Phinx 命名（`^[a-z][a-z\d]*\.php$`），声明同名类并继承 `think\migration\Seeder` / `Phinx\Seed\AbstractSeed`；重复执行应幂等。
> - **目录准入**：该目录只放 Seeder；测试文件、fixture、辅助脚本请移到 `tests/`。`plugin:audit` 以 `structure.seed_file_invalid`（error）阻断，否则安装期加载会整体回滚。
> - `plugin:install --no-seed` / `plugin:reinstall --force --no-seed` 可一次性跳过全部填充（应急；不改 manifest 声明）。

## 6. `compatible_with` 语义

- 语法同 Composer：`^1.0` / `~1.2` / `1.2.*` / `>=1.0 <2.0` / `^1.0 | ^2.0`；数组 = 任一满足；
- **未声明 = 未知**：不拦截、不标红（存量插件都走这条路）；
- 声明且不满足 → 安装/升级被拒，报错含声明范围与当前版本；`--ignore-compat` 仅应急；
- 它是**作者声明**，不是实测结论；市场/后台徽章也按“声明”展示；
- 建议写主版本 `["^1.0"]`，不要写死补丁号（否则补丁升级后“看起来不兼容”）。

## 7. 兼容键与废弃键（不要在新清单里写）

| 键 | 状态 | 说明 |
|:--|:--|:--|
| `ident` | 兼容 | 与 `name` 不一致会报 `manifest.ident_mismatch`；新清单只写 `name` |
| `display_name` / `config_schema` | 缓存序列化键 | 扫描缓存往返用；新清单写 `title` / `config` |
| `require` | 历史键 | 用 `dependencies`（插件间）或 `packages`（composer） |
| `third_namespaces` | 兼容 | 用 `vendor` |
| `config_tabs` / `config_groups` | **废弃**（仍兼容） | 改写到 `config[].title` / `config[].groups[].title` |
| `hooks` / `editor_provider` / `editor_types` / `storage_drivers` / `payment_drivers` / `captcha_drivers` / `plugin_class` / `providers` | **废弃** | 框架不读取；DI 绑定用插件目录下 `provider.php` |

## 8. 最小合规示例

```json
{
    "name": "acme_ticket",
    "title": "工单管理",
    "version": "1.0.0",
    "author": "ACME",
    "description": "报修与工单流转",
    "service_provider": "plugin\\acme_ticket\\BootServiceProvider",
    "compatible_with": ["^1.0"],
    "seed": "none",
    "menus": [
        {
            "name": "工单管理",
            "type": "dir",
            "path": "",
            "children": [
                { "name": "工单列表", "type": "menu", "path": "/plugin/acme_ticket/ticket/index" },
                { "name": "新建工单", "type": "button", "path": "/plugin/acme_ticket/ticket/save" }
            ]
        }
    ],
    "config": [
        {
            "groups": [
                {
                    "items": {
                        "enable": { "type": "switch", "title": "启用", "value": "1" }
                    }
                }
            ]
        }
    ]
}
```

## 9. 校验与排错

| 目的 | 命令 |
|:--|:--|
| 结构与清单预检（未知字段、必填、枚举、publish 越界） | `php think plugin:audit -p <ident>` |
| 契约检查（菜单/权限/迁移/路由与清单一致性） | `php think plugin:test --unit -p <ident>` |
| 菜单与控制器一致性 | `php think plugin:menu-derive -p <ident> --check`（有漂移退出 2） |
| 配置归一化与默认值 | `php think plugin:config:check -p <ident>` |
| 字段契约本身 | `extend/wise/plugin/manifest.schema.json` |

常见“写了不生效”：

| 症状 | 原因 |
|:--|:--|
| 菜单不出现 | 写成 `menu`（已废弃的根容器键）而非 `menus`；或 `type` 缺失 |
| 配置读不到 | 写在 `config_schema`；或读取 key 不是 `{ident}.{key}` |
| 权限重复 | 菜单 path 已派生，`permissions` 又声明了一遍 |
| 装完一堆假数据 | seeder 是演示数据但没声明 `seed: demo` |
| 升级后菜单残留 | manifest 删了节点但没跑 `plugin:menu-migrate --prune` |

## 10. 与 AGENTS.md 的对应

| 本文件章节 | AGENTS.md |
|:--|:--|
| 1（字段总表） | 第 5 节「manifest.json 契约（最小合规）」+ 第 13 节常见错误 |
| 2（menus） | 第 4 节「命名与目录」菜单 path 规则 |
| 5（seed） / 6（compatible_with） | 第 8 节迁移与种子、第 11 节 DoD |
| 9（校验命令） | 第 11 节 + `../wiseadmin-plugin-commands/SKILL.md` 第 5 节 |
