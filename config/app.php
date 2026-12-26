<?php
// +----------------------------------------------------------------------
// | 应用设置
// +----------------------------------------------------------------------

return [
    // 应用地址
    'app_host'         => env('APP_HOST', 'http://192.168.31.151/'),
    // 域名访问控制：主域名全放行，本地/IP 放行，其它域名只认 wise-url 显式绑定空间
    'domain_guard'     => [
        'enable'                 => env('APP_DOMAIN_GUARD', true),
        'allow_local'            => true,
        'allow_ip'               => true,
        'allow_wildcard_binding' => false,
        'status'                 => 403,
        'message'                => 'Forbidden host',
    ],
    // 应用的命名空间
    'app_namespace'    => '',
    // 是否启用路由
    'with_route'       => true,
    // 默认应用
    'default_app'      => 'index',
    // 默认时区
    'default_timezone' => 'Asia/Shanghai',

    // 应用映射（自动多应用模式有效）
    'app_map'          => [],
    // 域名绑定（自动多应用模式有效）
    'domain_bind'      => [],
    // 禁止URL访问的应用列表（自动多应用模式有效）
    'deny_app_list'    => ['common'],

    // 异常页面的模板文件
    'exception_tmpl'   => base_path() . 'exception/exception.tpl',
    // 'exception_tmpl'   => base_path() . app()->getThinkPath() . 'tpl/think_exception.tpl',

    // 错误显示信息,非调试模式有效
    'error_message'    => '页面错误！请稍后再试～',
    // 显示错误信息
    'show_error_msg'   => false,
    // 调试模式
    'debug'            => env('APP_DEBUG', false),
    // 超级管理员ID列表
    'super_admin_ids'  => [1],
];