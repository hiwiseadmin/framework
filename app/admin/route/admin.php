<?php

use think\facade\Route;

// ==================== 登录路由（绑定 wise-login-security 中间件） ====================

// 登录端点的安全由 wise-login-security 自行负责，不走全局 CSRF
// （config/csrf.php 的 except 显式排除了 admin/login/*，这是分层边界）。
//
// CsrfTokenMiddleware: 包内 Session 令牌校验（字段 _csrf_token，见 config/wise-login-security.php）
//   放在最前：令牌不合法直接拒绝，不产生失败计数、不消耗验证码
// LoginGuardMiddleware: V2 Pipeline 内置 SameOriginCheckAction → IpGuardAction → LockCheckAction → CaptchaCheckAction
//   - captcha.enabled=false 时 CaptchaCheckAction 不实例化，跳过验证码
//   - require_captcha_after_failures 控制失败次数阈值（默认1：输错一次即要求；设0每次都需要）
// LoginResultMiddleware: 后置记录 — 失败计数、锁定通知、设备记录、登录成功清除、异常检测
Route::post('login/doLogin', 'Login/doLogin')->middleware([
    \wise\login\middleware\CsrfTokenMiddleware::class,     // 前置：包内 CSRF 令牌校验
    \wise\login\middleware\LoginGuardMiddleware::class,    // 前置：来源/IP/锁定/验证码（V2 Pipeline）
    \wise\login\middleware\LoginResultMiddleware::class,   // 后置：自动记录（需放在守卫之后）
]);

// ==================== WiseConfig 控制器拆分 — 保持前端兼容的路由映射 ====================
// 原 WiseConfig 拆分为 WiseConfig / WiseConfigGroup / WiseConfigHistory / WiseConfigImport
// 以下路由将旧的 URL 映射到新的控制器，无需修改前端 JS 和菜单配置

// 配置管理接口统一挂载 ConfigAuth（默认拒绝 + auth_callback 显式放行）
$configAuth = [\wise\config\middleware\ConfigAuth::class];

// 分组管理 → WiseConfigGroup
Route::post('wise_config/renameGroup', 'WiseConfigGroup/renameGroup')->middleware($configAuth);
Route::post('wise_config/deleteGroup', 'WiseConfigGroup/deleteGroup')->middleware($configAuth);
Route::get('wise_config/availableGroups', 'WiseConfigGroup/availableGroups')->middleware($configAuth);

// 历史记录 → WiseConfigHistory
Route::get('wise_config/history', 'WiseConfigHistory/history')->middleware($configAuth);
Route::post('wise_config/historyRevert', 'WiseConfigHistory/historyRevert')->middleware($configAuth);

// 导入导出 → WiseConfigImport
Route::get('wise_config/export', 'WiseConfigImport/export')->middleware($configAuth);
Route::post('wise_config/copyToNamespace', 'WiseConfigImport/copyToNamespace')->middleware($configAuth);
Route::post('wise_config/importConfig', 'WiseConfigImport/importConfig')->middleware($configAuth);
Route::post('wise_config/uploadImage', 'WiseConfigImport/uploadImage')->middleware($configAuth);

// 主控制器 WiseConfig 走自动路由，私有配置由控制器内 canAccessConfig() 校验，公共入口由全局 RBAC 覆盖

// ==================== 插件配置页（manifest 配置项，统一入口） ====================
// 统一为 path 参数形式：/admin/plugin/configIndex/name/{ident}
//
// 为什么不能用 query 形式（/admin/plugin/configIndex?name=xxx）：
//   1. URL → 菜单的匹配只比对路径（query 被归一掉），各插件的配置菜单 pathname 相同，
//      刷新恢复/侧边栏高亮无法区分是哪个插件的配置；
//   2. RBAC 中间件常驻**应用级**流水线、在路由分派之前执行，取到的请求路由是
//      `pathinfo`（不含 query），与菜单 path 派生的权限 route（原样带 query）比对恒不命中
//      → whitelist 模式下非超管恒 403（docs/wisecms-后台UIUX-任务清单.md 阻塞 #24）。
//      改成 path 参数形式后「请求 route ≡ 权限 route」，精确命中。
//
// 显式规则的额外收益：`url('plugin_config_index', ['name' => $ident])` 会生成 path 形式；
// 若只写控制器地址（如 url('admin/plugin/configIndex', [...])），受 url_common_param=true
// 影响仍会拼成 `?name=`，又回到上面的问题 —— 生成链接时请用下面这个命名路由。
Route::get('plugin/configIndex/name/:name', 'Plugin/configIndex')
    ->pattern(['name' => '[A-Za-z0-9_\-.]+'])
    ->name('plugin_config_index');

// ==================== 运维：清理运行时缓存 ====================
// 显式声明（而非依赖默认「控制器/方法」解析）的理由：
//   1. URL 与权限节点的 route 必须逐字一致，whitelist 模式下才能精确命中；
//   2. 该接口影响全站（清模板/配置缓存），不能因为将来把 `/admin/idler/*`
//      误加进 whitelist_routes 就变成匿名可调的 DoS 入口。
// 权限节点见 Idler::clearCache() 上的 #[AuthPermission]（action.idler.clear_cache）。
Route::post('idler/clearCache', 'Idler/clearCache')->name('admin_cache_clear');

// ==================== 图标库：单图标 SVG 下载 ====================
// 单图标 svg 文件已移除（bootstrap-icons 只保留 sprite），下载由控制器从
// bootstrap-icons.svg 里提取 symbol 生成。菜单种子仍指向 /admin/icons/download_svg，
// 这里保留该路径并映射到驼峰方法；不带 name 时控制器会跳回图标列表。
Route::get('icons/download_svg', 'Icons/downloadSvg')->name('icons_download_svg');
