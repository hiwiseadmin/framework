<?php
// 会员应用中间件定义文件（应用入口层）
//
// 应用级只挂「框架自身」的共性中间件；插件提供的应用级中间件（如 member 插件的
// MemberContext 软认证）经 app.middleware.member 扩展点投递，由
// wise\support\middleware\AppMiddleware::get('member') 统一读取——框架不认任何具体插件。
//
// 「强制登录」不下沉到应用级（会拦掉登录/注册/找回等公开页），由各路由分组显式
// 声明（member 插件 route/web.php 的会话保护区挂 RequireMemberAuth）。
return array_merge(
    [
        // 多语言侦测（应用级，必须最先执行）
        //   think-multi-app 切换应用时会调用 App::loadLangPack() 把当前语言重置为
        //   default_lang（见 MultiApp::loadApp() 末行），而全局的 LoadLangPack 跑在
        //   应用切换之前，其侦测结果会被这一步覆盖。故应用级需要再侦测一次。
        \think\middleware\LoadLangPack::class,
    ],
    \wise\support\middleware\AppMiddleware::get('member'),
);
