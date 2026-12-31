# Changelog

> 只记录对外可见的能力变化与必要迁移提示，按改动批次归档；尚未发布的改动归入「未发布」段落。

## 未发布

### 新增
- 后台登录支持邮箱 / 短信验证码作为第二因素：登录响应新增 `channels` / `default_channel`，`POST /api/admin/2fa/send` 发送验证码（只接受密码校验后签发的 pending token，频控沿用 `wise-notification` 策略），`POST /api/admin/2fa` 可按 `channel` 校验并记住用户选择；用户未绑定目标或通道未配置时该方式不出现在可选列表中。
- 后台插件中心改用市场访问令牌：取消会员账号密码代登录，新增 `/admin/plugin/marketTokenStatus|Save|Clear`，保存前先向市场验证、加密存储且只回显前缀，权限复用插件管理节点 `admin.plugin.index`；在线列表与评价改为 `Authorization: Bearer` 调用市场；`plugin:publish` 支持并推荐使用含 `market:publish` 的个人访问令牌（会员 JWT 仍兼容）。`config/plugin.php` 新增 `market_token_key`（`PLUGIN_MARKET_TOKEN_KEY`，缺省回退 `APP_KEY`），`service_url` 支持 `PLUGIN_SERVICE_URL` 环境变量覆盖。
- 安装向导与 `php think install` 在开启后台安全入口时给出提示：CLI 打印入口路径，安装完成页只提示去 `.env` 的 `ADMIN_ENTRY` 查看，并对「入口已开启但未配置」单独告警。
- 能力市场对安全相关扩展点（`auth.guard` / `jwt.provider` / `connector` / `entitlement.provider`）显示「安全相关」徽标，切换活跃实现前提示需后台管理员授权。
- 插件配置声明（manifest `config`）支持 tab 数组：`config[] = {title?, groups: [{title?, items}]}`，数组顺序即展示顺序；单 tab / 单分区且标题为空时自动隐藏对应栏，多个 tab 且标题为空时回退 `Tab N`。旧的平铺写法继续兼容。
- 插件前台页面新增实体级规范地址契约 `plugin\attribute\CanonicalEntity` + `plugin\contract\CanonicalEntityInterface`，替代原 `#[Canonical]` + `#[CanonicalSpace]` 双层写法：provider 只回答 `fromRequest()` / `siteId()` / `path()` / `query()`，框架按 `app + site_id` 查 URL 空间合成 301 目标，未声明注解的方法一律不跳。`config/wise-url.php` 新增 `legacy.mode`（`redirect` / `log` / `off`）。
- 后台默认注册系统插槽定义（dashboard / order_detail / user_profile / global）；插件 `manifest.slots` 在请求初始化时按 manifest 重放注册，不再只在安装进程生效。
- `plugin:audit` 规则库升至 `bundled-2026.12.1`，新增 3 条授权边界告警（直读 `market_licenses`、依赖 `wise\market\model\License`、直读 `session('member_id')`），辅助排查付费授权边界问题。
- `plugin:audit` 规则库升至 `bundled-2026.12.2`，新增 `structure.seed_file_invalid`（error）：`database/seeds/` 仅允许符合 Phinx 命名的 `*Seeder.php`、声明同名类并继承 `Seeder`/`AbstractSeed`，测试与辅助文件请放 `tests/`，避免安装期加载失败回滚。
- `plugin:install` / `plugin:reinstall --force` 新增 `--no-seed` 应急开关：跳过本次全部数据填充（优先级高于 `--with-demo`，不改 manifest 声明）；`plugin:create` 生成的骨架 manifest 显式写 `"seed": "none"`，`SeedPolicy::DEFAULT_MODE` 仍为 `required` 保持向后兼容。
- 新增应用级中间件扩展点 `app.middleware.{app}`（`ExtPoints::APP_MIDDLEWARE_PREFIX`，动态前缀纳入 `ExtPoint::DYNAMIC_PREFIXES`）与消费器 `wise\support\middleware\AppMiddleware::get($app)`：插件将应用级中间件投递到对应应用（member 插件已把软认证 `MemberContext` 注册到 `app.middleware.member`），`app/{app}/middleware.php` 只读该扩展点，不再 `class_exists` 内联判断具体插件，插件停用后中间件自然下线。
- 宿主个性化改为自包含子域服务：`extend/host/extend.json` 声明 `host\member\MemberService` / `host\catalog\CatalogService` / `host\plugin\PluginService`，由扩展加载器自动发现；各服务在 `register()` / `boot()` 自行装配本子域的容器绑定、扩展点、视图 scope（`host`）与路由（`/member/plugins` 我的插件页），`config/host.php` 收敛为纯数据参数，`app\AppService` 不再读取宿主绑定与扩展点，`app\listener\WiseConfigChanged` 不再反向依赖 member 插件（刷新 member 运行时配置改由插件自己的监听器 `RefreshMemberConfig` 负责）。
- 主包分发过滤宿主个性化内容：`src/.gitattributes` 与 `release/release.php` 新增 `filterHostPrivate()`，dist 剔除 `config/host.php` 与 `extend/host/**`（仅保留 `README.md`）；`filterTree()` 过滤后为空的子树直接丢弃，与 `git archive` 的 `export-ignore` 口径保持一致。
- 安装流程（Web 与 `php think install`）在迁移与初始化数据后自动执行 `wise:package:install --all`（幂等），补齐接入型 Composer 包的 seeds / 生命周期 / 菜单同步 / 资源发布与登记；`exec` 不可用或子进程失败时回退进程内 `Console::call()`，失败只记录不阻断安装。
- 安装器数据库连接自动适配本机回环账号：`localhost` / `127.0.0.1` / `::1` 按候选主机依次尝试，命中后沿用实际主机名写回 `.env` 与后续建库（安装页自动回填），1045 认证失败给出「MySQL 把 localhost 与 127.0.0.1 视为两个账号」的排查提示。
- 安装器清理旧表：Web 安装与 CLI 同口径，在迁移前删除目标库中与当前表前缀匹配的旧表，修复网页重装或上次安装中断后 `migrate:run` 报 `Table already exists`；空前缀跳过，只清理 `BASE TABLE`，不影响同库其它应用。
- 宿主私有 CLI 命令改由 `extend/host/extend.json` 的 `commands` 声明（`extend/host/command/`，命名空间 `host\command`，如 `changelog:init` / `changelog:import`），`config/console.php` 不再引用不随框架发包的宿主类；`app/command/` 回归项目自有业务命令。
- 空间调度（`SpaceDispatch`）向 URL 规则引擎透传原始查询串，供 wise-url `kind=redirect` 规则按 `keep_query` 携带原查询串。
- 插件虚拟根目录根级文件分发：新增全局中间件 `PluginRootFileDispatch`（`/plugin/{ident}/<file>`）与 `RootFileResponder` / `RootFileStreamResponse`，在空间调度（`SpaceDispatch`）与插件路由两个入口只读流式输出插件虚拟根目录下的单段根文件（如 `sitemap.xml`、`robots.txt`、站点验证文件）；未命中时放行原有链路，并校验插件目录边界、扩展名白名单与大小上限（越界 / 非白名单 404、超限 413、支持 HEAD / 304）。根目录归属与配置由 wise-url `Url::rootDir()` / `root_file` 提供。

### 修复
- 修复 wise-url 实体 Provider 跨插件互相覆盖：provider 表按 `(app, type)` 隔离，避免 wisecms 与 wisedocs 各自注册 `type=category` 时后者顶掉前者，导致 wisecms 栏目链接 `catdir` 为空、回落成查询串。
- 管理员短信通知改取 `mobile` 字段，修复短信 2FA / 短信通知因取不到号码而恒失败的问题。
- 登录安全事件日志通道由未注册的 `login_security` 改为 `file`，修复日志被静默丢弃及数据库写入失败分支抛「Channel not found」的问题。
- 后台首页面板轮询改为只在面板可见时运行：标签页或后台 Tab / iframe 不可见时暂停，重新激活后立即补一次数据。
- 修复卸载 `wiseadmin/wise-*` 库包后整站 `Class not found`：卸载前将宿主 `config/{name}.php` 配置副本归档到 `.wise/removed-config/` 后移出 `config/`，避免副本中的包内类引用在包删除后导致启动失败，宿主改过的值不丢失；`wise:package:cleanup` 增加「宿主配置文件」步骤与 `--keep-config-files` 开关。
- 修复以 root 执行的 CLI / composer 钩子在 `runtime/` 留下 root 属主文件导致 Web 进程写不进的问题：菜单同步、包登记快照、扩展加载缓存、包清理日志统一改走运行期文件写入并校验结果，写失败不再无痕；菜单同步状态文件读取失败按「无状态」处理。
- 修复插件 manifest 插槽声明始终不生效：`SlotManager` 向 `ExtPoint` 注册时改为包成闭包，符合载荷契约；`PluginLoader` 在后续每次请求按 manifest 重放注册，注册失败只记告警不影响请求。
- 修复空间调度下规则处理器里 `$this->fetch()` 500：按 `PluginDispatch` 口径同步写入 controller（嵌套控制器保留层级）。
- 修复常规插件 URL 的 301 自跳闸门失效与相对地址：目标强制输出绝对地址，自跳判断改比「路径 + 查询串」。
- 队列 / 常驻 task worker 在每个 job 开始前统一执行请求级状态重置：避免上一个 job 的 `AuthManager` Guard 缓存与 `RequestContext` 身份串到下一个 job；同步队列在 HTTP 请求内执行时按已设置的 request_id 跳过。
- 修复后台顶栏全局搜索框的嵌套 `<ul>` 结构，移除未使用的后台首页视图 `index2.html`。
- 修复插件安装 / 重装 / 升级在跑迁移与 Seeder 前未预注册插件 PSR-4 命名空间：`PluginLifecycle` 先调用 `PluginManager::ensureNamespace()`，避免禁用态插件或 Seeder 引用插件自身 service/model 类时 `Class not found`。
- 修复调度器 `init()` 签名与 ThinkPHP 基类不兼容：`ApiDispatch` / `PluginDispatch` / `SpaceDispatch` 统一为 `init(App $app)`，避免新版框架校验子类方法兼容性时触发 Fatal。
- 修复包内视图在 Composer 安装 / 软链 vendor / 多 vendor 布局下解析失败：`ViewScope` 优先按 Composer 已安装包元数据定位包根，`activate()` 从调用方控制器路径反推并自动注册 scope；同名包命中多个真实目录时不再盲取第一个；vendor 命名空间扫描改用 `scandir`（跟随符号链接），避免 `glob(GLOB_ONLYDIR)` 漏目录。
- 修复 `think-view` 2.0.0 / 2.0.1 下包内视图 scope 兜底失效：视图驱动 `Think` 自行实现 `fetch()` / `exists()` / 原生模板定位，不再依赖父类 `getTemplateFile()`（旧版 think-view 没有该方法且 `fetch()` 不调用子类覆盖）。
- 修复 Web / FPM 环境安装或升级时 `PHP_BINARY` 指向 `php-fpm` 无法执行 `think`：安装器与 `PackageInstall` 优先用 Symfony `PhpExecutableFinder` 定位 PHP CLI，再回退当前 CLI 进程或 `php`。
- 安装器写 `.env` 时强制把 `APP_DEBUG` 与 `ALLOW_REINSTALL` 置为 `false`（缺键时追加），修复网页重装完成后重装入口仍处于开放状态的问题。
- 修复 `csrf_token()` 首次生成 Cookie 时 `httponly=true` 导致前端 JS 读不到轮换后的 Token、第二次写请求 419：Cookie 选项与 `VerifyCsrfToken::setTokenCookie()` 对齐（`httponly=false`、`samesite=Lax`、`path=/`、`secure` 随 `cookie.secure` / `csrf.secure` 配置）。

### 变更 / 注意
- `wise-auth` 的邮箱 / 短信 2FA 通道默认关闭，验证码长度 / 有效期 / 重发冷却 / 每日上限统一由 `wise-notification.code` 管理；邮件通道依赖 `phpmailer/phpmailer` 升到 `^7.0` 并由可选改为必需，升级后需执行 `composer update`。详见两包 CHANGELOG。
- 常驻运行时认证约定：`AuthManager` 已接入请求状态重置，禁止把 `Auth` / `AuthManager` 预加载进 `swoole.concretes`；`session.type=file` 在同一 session_id 并发请求下存在后写覆盖，需要强一致时改用 redis / 数据库会话驱动。
- 后台顶栏新增「首页」图标链接（`app.app_host`，新窗口打开）。
- `env:seed` 结尾检查 `runtime/keys` 属主：以 root 生成密钥对后提示 Web 进程读不到私钥，并给出 `chown -R` 修复命令。
- `release/upgrade-installer.php` 的备份目录与状态文件改为 0775 / 0664；以 root 执行且应用目录属于其他用户时在 STDERR 提示并给出 `chown -R` 命令（`WISE_CLI_ALLOW_ROOT=1` 可关闭），预检阶段把「root 视角下 `runtime/` 可写」列为告警。
- 以 root 执行 CLI / composer / `upgrade.php` 会在 `runtime/` 留下 root 属主文件导致 Web 进程写不进；升级路径、部署、运维 FAQ 与 release 说明已补充属主约定与 `chown -R` 修复步骤。
- 插件服务端默认地址 `config/plugin.php` 的 `service_url` 改为 `https://www.wiseadmin.top/`；主包 dist 不再包含维护者文档 `extend/wise/plugin/README.md`。
- `DashboardWidgetInterface::category()` 的口径收敛为 `stat | list | entries | html`：`chart` 尚未在 `dashboard.js` 实现，传入会回落 html 渲染。
- `plugin:audit` 增加配置结构校验：tab 数组要求 `groups` 与 `items` 非空，并对重复键 / 保留前缀 / 未知类型 / 缺 `options` 报错；`sort` 与旧平铺写法、顶层 `config_tabs` / `config_groups` 给出迁移告警（不阻断安装）。
- manifest 顶层 `menu` 字段废弃：根容器标题取顶层 `title`、图标取顶层 `icon` 的 bi 类名，多顶级根容器排序跟随首个顶级菜单的 `sort`；`config_tabs` / `config_groups` 与字段级 `tab` / `group` 标记为 deprecated（仍读取，新写法以 `config` 数组层级与顺序为准），`plugin:audit` 对旧写法给出迁移告警。
- `config/host.php` 不再承载 `bindings` / `ext_points`：宿主容器绑定改在各子域服务 `register()`，扩展点 / 视图 / 路由改在 `boot()`（接入方式见 `extend/host/README.md`）；`PluginNameResolverInterface` 由 `app\common\contract\` 迁至 `plugin\contract\`，`PluginCatalogSourceInterface` 由 `CatalogSourceInterface` 取代，宿主实现需同步调整。
- `config/console.php` 保持为固定内容，只保留项目自有命令的注册位置说明；宿主私有命令（如 `changelog:init` / `changelog:import`）迁至 `extend/host/command/` 并由 `extend/host/extend.json` 的 `commands` 注册（该目录不随框架发包）。
- `release/upgrade-installer.php` 生成的 `UPGRADE.md` 章节编号由 `0.` 起改为 `1.` 起（正文交叉引用同步），仅文档编号整理。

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
