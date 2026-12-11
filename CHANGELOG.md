# Changelog

> 只记录对外可见的能力变化与必要迁移提示，按改动批次归档；尚未发布的改动归入「未发布」段落。

## 未发布

### 新增
- 后台登录支持邮箱 / 短信验证码作为第二因素：登录响应新增 `channels` / `default_channel`，`POST /api/admin/2fa/send` 发送验证码（只接受密码校验后签发的 pending token，发送频控沿用 `wise-notification` 策略），`POST /api/admin/2fa` 可按 `channel` 校验并记住用户选择；用户未绑定目标或通道未配置时该方式不出现在可选列表中。
- 后台插件市场改为服务端代登录会员：`/admin/plugin/marketLogin` 由服务端登录官网会员并持有会话，浏览器只保存随机令牌（`plugin.market_session_ttl`，默认 365 天，`/admin/plugin/marketLogout` 退出）；在线插件列表未登录时返回 `auth_required` 并在后台弹登录框，不再跳转官网。`config/plugin.php` 的 `service_url` 支持 `PLUGIN_SERVICE_URL` 环境变量覆盖。
- 安装向导与 `php think install` 在开启后台安全入口时给出提示：CLI 打印入口路径，安装完成页只提示「去 `.env` 的 `ADMIN_ENTRY` 查看」不输出明文，并对「入口已开启但未配置」单独告警。
- 能力市场对安全相关扩展点（`auth.guard` / `jwt.provider` / `connector` / `entitlement.provider`）显示「安全相关」徽标：切换活跃实现等同改变「谁能登录 / 谁能看付费内容」，界面明确提示需后台管理员授权（`ExtPoint::SECURITY_RELEVANT_POINTS`）。
- `plugin:audit` 规则库升至 `bundled-2026.12.1`（45 条规则 / 8 条正则），新增 3 条授权边界 warn：`code.regex.entitlement_market_table`（直读 `market_licenses`）、`entitlement_license_model`（依赖 `wise\market\model\License`）、`entitlement_session_subject`（直读 `session('member_id')`）；口径刻意收窄，不加泛化的 `member_id` 规则。
- 插件教程 B6 新增《接入授权能力（Entitlement）》，并补充 `skill/wiseadmin-plugin-entitlement/SKILL.md` 与 wise-support README 的第三方 provider 接入模板。
- 插件配置声明（manifest `config`）支持 tab 数组：`config[] = {title?, groups: [{title?, items}]}`，数组顺序即展示顺序，tab / group 不再参与取值（内部 id 由序号生成）；单 tab / 单分区且 `title` 为空时自动隐藏对应 tab 栏 / 分区标题，多个 tab 且标题为空时回退 `Tab N`。`PluginConfigSchema` 新增 `isTabList()` / `tabList()` / `groupsOf()` / `itemsOf()` / `extractMeta()`，旧的平铺写法继续兼容；7 个内置插件 manifest 与 `plugin:create` 脚手架同步迁移为新结构。
- 插件前台页面新增实体级规范地址契约 `plugin\attribute\CanonicalEntity` + `plugin\contract\CanonicalEntityInterface`，替代原 `#[Canonical]` + 类级 `#[CanonicalSpace]` 双层写法：provider 只回答 `fromRequest()` / `siteId()` / `path()` / `query()`，框架按 `app + site_id` 查 URL 空间并用 `wise_url_entry()` 合成 301 目标；未声明注解的方法一律不跳。`config/wise-url.php` 新增 `legacy.mode`（`redirect` / `log` / `off`）。
- 后台默认注册系统插槽定义（dashboard / order_detail / user_profile / global）；插件 `manifest.slots` 在请求初始化时由 `PluginLoader` 按 manifest 重放注册，不再只在安装进程生效。
- 开发者文档补齐插件 URL 空间接入约定：`site_id` 是插件与空间唯一的业务绑定键、URL 生成统一收口到 `wise_url_*()`、实体页走 `EntityProviderInterface`、多站点再实现 `SiteScopedEntityProviderInterface`；同步更新 `src/AGENTS.md` 与 `wiseadmin-plugin-dev` 技能，`wise-url` 以 wisedocs 为完整参考实现。

### 修复
- 管理员短信通知路由改取 `mobile` 字段（`Admin::routeNotificationFor()`）：`NotifiableTrait` 默认把 sms 映射到 `phone`，导致短信 2FA / 短信通知因取不到号码而恒失败。
- 登录安全事件日志通道由不存在的 `login_security` 改为 `file`：原值未在 `config/log.php` 注册，文件日志被静默丢弃，数据库写入失败分支还会抛「Channel not found」。
- 后台首页面板轮询改为只在面板可见时运行：浏览器标签页隐藏或后台 Tab / iframe 不可见时暂停轮询，重新激活后立即补一次数据；面板移除或 body 脱离文档时清理定时器，避免隐藏页持续请求与僵尸 interval（`dashboard.js`）。
- `composer remove` 卸载 wise-* 库包后，`vendor:publish` 复制到宿主 `config/{name}.php` 的配置副本仍在，而副本里带包内类引用（如 `config/wise-mcp.php` 的 `\wise\mcp\protocol\ProtocolVersion::CURRENT`）：包目录一删，`App::loadConfig()` 直接抛 `Class not found`，**连 `php think wise:package:cleanup` 自身都启动不了**。现在 `pre-package-uninstall` 会把副本归档到 `.wise/removed-config/`（`php think clear` 不清该目录）后再移出 `config/`，宿主改过的值不丢失；快照新增 `configs` 字段（名字 + 包内原件 sha1）作为依据，`wise:package:cleanup` 增加「宿主配置文件」步骤与 `--keep-config-files` 开关。
- 以 root 执行的 CLI / composer 钩子会在 `runtime/` 留下 `root:root 0644` 的文件与 `0755` 的目录，Web 进程之后静默写不进：菜单同步状态（`MenuItemSync`）、包登记快照（`PackageRegistry`）、扩展加载缓存（`ExtendLoaderService`）、包清理审计日志（`PackageCleanup` / `PackageHook`）统一改走运行期文件写入并校验结果，写失败不再无痕——菜单同步记日志并中止本轮懒同步，包登记快照直接抛异常，`wise:package:cleanup` 输出「`runtime/package_cleanup.log` 写入失败」。
- 菜单同步状态文件读取失败（属主/模式问题）按「无状态」处理，不再让 `file_get_contents` 告警打断同步流程；`writeState()` 改为返回布尔值，由调用方决定「中止本轮」还是「把原因写进命令输出」。
- 修复后台顶栏全局搜索框的嵌套 `<ul>` 结构。
- 移除未使用的后台首页视图 `index2.html`（与 `index.html` 重复）。
- 修复插件 manifest 插槽声明始终不生效：`SlotManager` 向 `ExtPoint` 注册时直接传数组，违反 `string|callable` 载荷契约触发 `TypeError`（安装阶段异常被吞，表现为「插槽永远不出现」），改为包成闭包；`PluginLoader` 在后续每次请求按 manifest 重放注册，注册失败只记告警不影响请求。
- 修复空间调度下规则处理器里 `$this->fetch()` 500：`SpaceDispatch` 原先只写 action、不写 controller，空参数渲染落到 `app/view/{action}.html`；现按 `PluginDispatch` 口径同步写入 controller（嵌套控制器保留 `a\B` 层级）。
- 修复常规插件 URL 的 301 自跳闸门失效与相对地址：目标强制输出绝对地址（主域名空间用请求 origin 补全，无 Host 头时保留相对路径），自跳判断改比「路径 + 查询串」而非完整 URL，避免 301 到自身仍被浏览器缓存。
- 队列 / 常驻 task worker 在每个 job 开始前统一执行请求级状态重置（监听 `JobProcessing`）：避免上一个 job 的 `AuthManager` Guard 缓存与 `RequestContext` 身份串到下一个 job。同步队列（Sync connector）可能在 HTTP 请求内执行，此时按已设置的 request_id 跳过，不清当前请求上下文。
- 会员守卫 `MemberGuard` 不再把「会话尚未初始化 / 未登录」锁存到整个请求：只有解析出有效会员才缓存，避免登录会员在首次 `auth_id('member')` 早于 SessionInit 时被判匿名（与 `SessionGuard` 的「空 ID 不写已解析」同一策略）。

### 变更 / 注意
- `wise-auth` 的邮箱 / 短信 2FA 通道默认关闭，验证码长度 / 有效期 / 重发冷却 / 每日上限统一由 `wise-notification.code` 管理；邮件通道依赖 `phpmailer/phpmailer` 升到 `^7.0` 并由可选改为必需，升级后需执行 `composer update`。详见两包 CHANGELOG。
- 认证常驻运行时约定补充到 `wiseadmin-auth` skill：`AuthManager` 已接入请求状态重置器（105）、禁止把 `Auth`/`AuthManager` 预加载进 `swoole.concretes`；`session.type=file` 在同一 session_id 并发请求下存在后写覆盖，需要强一致时改用 redis / 数据库会话驱动。
- 后台顶栏新增「首页」图标链接（`app.app_host`，新窗口打开）。
- `env:seed` 结尾检查 `runtime/keys` 属主：以 root 生成密钥对后提示 Web 进程读不到私钥，并给出 `chown -R` 修复命令。
- `release/upgrade-installer.php` 的备份目录与状态文件改为 0775 / 0664；以 root 执行且应用目录属于其他用户时在 STDERR 提示并给出 `chown -R` 命令（`WISE_CLI_ALLOW_ROOT=1` 可关闭），预检阶段把「root 视角下 `runtime/` 可写」列为告警。
- 文档（升级路径、部署、运维 FAQ、release 说明）补充运行期目录的属主约定，以及以 root 执行 CLI/composer/`upgrade.php` 的症状与修复步骤。
- 以上改动依赖 `wise-support` 新增的 `RuntimeFile` / `RuntimePermissionGuard`，见该包 CHANGELOG。
- 插件服务端默认地址 `config/plugin.php` 的 `service_url` 改为 `https://www.wiseadmin.top/`。
- 主包 dist 不再包含维护者文档 `extend/wise/plugin/README.md`（仓库内保留，`git archive` 与 `release zip` 同步剔除）。
- `DashboardWidgetInterface::category()` 的口径收敛为 `stat | list | entries | html`：`chart` 尚未在 `dashboard.js` 实现，传入会回落 html 渲染。
- `plugin:audit` 增加配置结构校验：tab 数组要求 `groups` 必填且非空、`items` 不得为空，并对重复键 / 保留前缀 / 未知类型 / 缺 `options` 报错；`sort`（tab / 分区 / 字段级）与旧平铺写法、顶层 `config_tabs` / `config_groups` 给出迁移告警（warn，不阻断安装）。
- manifest 顶层 `menu` 字段废弃：插件根容器标题取顶层 `title`（`getDisplayName()`）、图标取顶层 `icon` 的 bi 类名（`getMenuRootIcon()`，图片 / emoji 形态回退 `menu.icon` 或 `bi bi-plugin`），多顶级根容器排序跟随首个顶级菜单的 `sort`；`plugin:audit` 对 `menu` 给出废弃告警，`plugin:create` 脚手架改为生成 `icon` 声明。
- `config_tabs` / `config_groups` 与字段级 `tab` / `group` 标记为 deprecated（仍读取，新写法以 `config` 数组的层级与顺序为准，声明优先）。
- 内置 wisecms 迁移到实体级规范地址契约（`service/url/CanonicalEntityProvider`），URL 处理器改为按 `app` 注册（`Url::handler($type, $handler, 'wisecms')`），同名规则类型不再与其它插件互相覆盖。
- `wisecms:sitemap:regenerate` 不再硬编码 `prefix=/`：按站点任意带前缀空间（根空间 → canonical → 首个启用空间）生成，内容分片按 `sitemap_limit` 全量落盘，首页地址带空间前缀。

## 2026-11-30

### 新增
- 模板标签支持「单文件标签」：在 `taglib/tags/{名称}.php` 内声明属性 schema、`where` 条件、分页与别名，配少量 `TagDispatcher` 子类即可；新增 `Attr\Schema`（属性声明与类型转换）、`Attr\Where`（条件查询构造）、`Runtime::listing()` 与 `TagResult`，循环内自动注入 `_index` / `_key` 变量。
- `taglib:check` 补充编译期陷阱校验：`alias` 写成裸字符串、`attr` 非空但不含空串（`{x:page /}` 这类规范写法会编译报错）均判定为问题；`--strict` 让告警也阻断 CI。
- 内置 wisecms 标签全部迁移为单文件标签（ad / archives / block / channel / field / links / pager / position / recommend / sql / tags），条件查询统一由 `TagQueryService` 提供。

### 修复
- 新增 `SpaceEarlyDispatch` 中间件（早于 think-multi-app）：显式绑定域名且前缀非根的空间（如 `/plugin/`）直接交给 `SpaceDispatch`，不再被 `/plugin`、`/admin` 等真实应用路由抢走；根空间仍走原有 miss 流程。同时 `HostGuard` 改为先解析空间再判断保留路径，修复已绑定域名使用保留前缀时恒返回 403 的问题。

## 2026-11-29

### 新增
- 模板标签库内核：插件用 `config/taglib.php` 声明 `lib` / `runtime` / `title` / `enable`，框架做前缀格式、保留字、前缀独占与类名末段校验后并入 `view.taglib_pre_load`；标签在编译期产出纯 PHP 并进运行期缓存，属性白名单在标签库内收口。新增诊断命令 `taglib:list` / `taglib:check` / `taglib:probe`。
- 插件控制器解析统一为 `PluginControllerResolver`：`/plugin/{ident}/{controller}/{action}` 前后台同构，是否鉴权只由控制器基类决定；需要 `controller\index` 同级控制器时用 `index.x` 点号显式指定层级，调度器与鉴权守卫共用同一解析结果。
- `plugin:audit` 规则库增至 42 条（新增 3 条 `structure.taglib_*`：声明非法 / 类文件缺失 / 运行期冒烟失败），并支持 `--probe` 对已安装插件的标签实调一次。
- 内置 wisecms 新增富文本上传出口 `/plugin/wisecms/upload/editor`（登录 + CSRF，存储交给 `AttachmentService`，仅收位图），并补充站点 / 空间上下文。

### 修复
- wisecms feed 缓存改为只缓存条目行、渲染期再补 URL，并按请求隔离 L1 缓存：常驻运行时不再串站点 / 串空间，切换前缀后不再输出旧链接。

### 变更 / 注意
- `plugin:scan` 更名为 `plugin:list`（只读列出清单，`--refresh` 清扫描缓存）。
- 移除 `app.default_plugin` 与插件全局前缀路由（`/cms/*` 下线）：前台 URL 唯一来源为 URL 空间，未命中空间即 404，不再回落到「默认插件」；功能端点一律走 `/plugin/{ident}/...`。
- 标签库写法统一到 `config/taglib.php` + `extend/wise/taglib/` 基类，不再直接写 `view.taglib_pre_load` 或自写 `extends TagLib`。

## 2026-11-27

### 新增
- 内置 wisecms 新增 `download` 字段类型：素材分片落盘并记录元数据，前台只暴露「内容 ID + 字段名」，真实存储路径不下发。

## 2026-11-26

### 新增
- 新增 `HostGuard` 中间件（`app.domain_guard`）：主域名与本地 / IP 访问放行；其它域名只放行 wise-url 中显式绑定该 host 的空间所覆盖的路径，`/admin` 等系统路径一律 403。
- wise-url 空间解析引入 `primary_host`（宿主通常取 `app.app_host`）：`host` 为空的根空间只服务主域名，不再作为任意域名兜底。

### 修复
- 修复 PHP 8.4 下 `QueueService::push()` 等参数隐式可空触发 `E_DEPRECATED`、在错误转异常时中断请求的问题（8.3 及以下不提示）；相关签名统一改为显式 `?string`。

### 变更 / 注意
- 新增 `php scripts/check-implicit-nullable.php` 作为本地与 CI 同款门禁（token 解析，非正则）；PHP 参数默认值为 `null` 时必须显式可空：`?T $x = null` 或 `T|null $x = null`（8.0~8.4 通用），`mixed $x = null` 合法但 `?mixed` 非法。规则已写入 `AGENTS.md`、`src/AGENTS.md` 与相关 skill，无需迁移。

## 2026-11-25

### 新增
- 登录验证码策略增强：包内自带 OFL TrueType 字体，避免系统无字体时退化为极小的位图字；新增 `CaptchaPolicy` 让登录页在失败达阈值后保持验证码显示直到登录成功；失败阈值默认由 2 次改为 1 次。
- URL 空间管理：绑定域名的空间允许使用 `/admin` 等保留前缀（仅告警），新增 `createWithWarnings()` 返回运维告警。

### 变更 / 注意
- `zoujingli/ip2region` 由必装依赖改为 `suggest`（xdb 库约 11MB），未安装时登录日志 IP 归属地记为「未知」；需要时执行 `composer require "zoujingli/ip2region:^3.0"`。
- 移除宿主页 / 文章 / 站点三个示例 seeder，安装不再填充演示内容。
- `phpstan/phpstan` 与 `topthink/think-trace` 调整为开发期可选工具；缺失时 `composer analyse` / `composer analyse:plugins` 给出安装提示，不影响常规安装。

## 2026-11-10

### 新增
- 框架版本号统一由 `version.json` 提供，新增 `wise:version` 命令；站点与更新配置不再多处手写版本。
- 插件可声明静态资源发布映射，安装/启用时复制，卸载时清理。

### 修复
- 会员主题目录结构拍平，修复主题与前端模块路径解析错误导致的白屏。

## 2026-11-09

### 新增
- 控制器内回收站：在 CRUD 控制器中声明少量动作即可启用软删列表、还原与彻底删除。

### 修复
- 修复回收站还原与彻底删除入口无效、误删风险；全局回收站保留作跨模块兜底。

## 2026-11-07

### 变更 / 注意
- 字段级变更记录仅采集后台管理员写入；CLI、队列、会员与匿名操作不再落库。
- 修复会员 API 身份串号，审计归属不再误判为后台。
- `ChangeLoggable::changeLogExcept()` 改为在默认排除字段之上追加，升级后请检查自定义排除配置。

## 2026-11-05

### 新增
- 列表页新增服务端导出（CSV），支持当前筛选全部与跨页勾选，超阈值转异步。
- 新增全局回收站、字段级变更记录与回滚、定时任务后台界面；通用文本 diff 下沉到 `wise-support` 共用。

### 变更 / 注意
- 升级后需执行 `php think migrate:run` 与 `php think menu:sync`；异步能力依赖 `queue:work` 常驻。
