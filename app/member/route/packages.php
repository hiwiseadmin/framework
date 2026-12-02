<?php
// 会员应用 — 插件投递路由的落地口
//
// 会员端路由声明在 member 插件的 route/web.php（公开页 / 会话保护区 / 旧前缀 301），
// 由 plugin\member\Routes 投递到 ExtPoints::ROUTE_MEMBER；本文件只负责在会员应用内
// 以「相对前缀」落地（如插件声明 'web' → 实际 URL /member/web/**）。
// 文件名排在字典序末尾，保证会员端其它路由文件优先匹配。

use think\facade\Route;
use wise\support\ExtPoints;
use wise\support\router\RouteRegistrar;

Route::group(function () {
    RouteRegistrar::applyRoutes(ExtPoints::ROUTE_MEMBER);
});
