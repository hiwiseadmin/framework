<?php

use think\facade\Route;

// 未命中路由统一入口：前台 URL 的唯一来源是「URL 空间」（host + prefix → 插件）。
// 未命中空间 / 域名不在白名单 / `wise-url.space.enable=false` 一律 404，
// 不再回落任何「默认插件」兜底 —— 插件的功能端点走 /plugin/{ident}/*，
// 前台展示页走 URL 空间 + 伪静态。
Route::miss(\app\plugin\dispatch\SpaceDispatch::class);
