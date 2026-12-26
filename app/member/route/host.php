<?php
/**
 * 会员应用 · 宿主页面路由
 *
 * 只放「不属于任何插件」的会员页；插件功能页仍由各自插件经
 * ExtPoints::ROUTE_MEMBER 投递（见 app/member/route/packages.php）。
 */

use think\facade\Route;

// member 插件停用时中间件类不存在：整条宿主路由一起下线，避免 500
if (class_exists(\plugin\member\middleware\RequireMemberAuth::class)) {
    Route::group('', static function (): void {
        // 我的插件：/member/plugins（会员本人，需登录）
        Route::get('plugins', 'app\member\controller\Plugins@index');
    })->middleware([\plugin\member\middleware\RequireMemberAuth::class]);
}
