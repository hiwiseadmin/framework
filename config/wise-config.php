<?php
/**
 * WiseConfig 配置文件（宿主覆盖版）
 *
 * 与 wiseadmin/wise-config 包内 config/wise-config.php 保持键一致，
 * 仅覆盖 auth_callback 为宿主登录态校验（供 ConfigAuth 中间件使用）。
 */
return [

    // 缓存键前缀
    'cache_key_prefix' => 'wise_config:',

    // 图片上传磁盘（filesystem.php 中配置的磁盘名）
    'upload_disk' => 'public',

    // 图片上传路径前缀
    'upload_path' => 'uploads/config/',

    // 缓存标签
    'cache_tag' => 'wise_config',

    // 缓存有效期（秒），0 表示永久
    'cache_ttl' => 0,

    // 空值缓存 TTL（秒），空值标记（防穿透）使用独立的缓存时间
    'cache_null_ttl' => 3600,

    // 读取时是否仅返回公开（visibility=1）配置
    'filter_private_on_read' => false,

    // 权限验证回调：接收当前请求，必须显式返回 true 才放行
    // 私有配置的读写另由各控制器通过 AccessPolicy::canAccessConfig() 校验
    'auth_callback' => static function (\think\Request $request): bool {
        try {
            return \app\admin\facade\CurrentAdmin::isLogin() === true;
        } catch (\Throwable $e) {
            return false;
        }
    },

    // 是否允许在未配置 auth_callback 时放行（默认 false，仅用于兼容旧行为）
    'auth_allow_when_unconfigured' => false,

    // 历史记录写入时的操作者 ID 解析回调；未配置时回退 AuthManager / 宿主 facade
    'history_user_id_callback' => null,

    // 富文本 XSS 过滤（需要 HTMLPurifier 库）
    'html_filter' => true,

    // 图片上传允许的扩展名
    'image_extensions' => 'jpg,jpeg,png,gif,webp,bmp',

    // 图片上传最大大小（KB）
    'image_max_size' => 2048,

    // ========== 字典模块配置 ==========
    'dict' => [
        'cache_ttl' => 86400,
    ],

    // ========== 命名空间 ==========
    'namespace' => [
        'default' => 'default',
        'auto_resolve' => true,
        // 请求头推断默认关闭，开启后仍受格式与白名单校验
        'allow_request_header' => false,
        'allowed' => [],
    ],

    // ========== 继承 ==========
    'inheritance' => [
        'enabled' => true,
        'max_depth' => 5,
        // 已失效（兼容保留）：getResolved() 使用请求级内存缓存
        'cache_ttl' => 300,
        'apply_on_get' => false,
    ],

    // ========== 标签 ==========
    'tag' => [
        'max_per_config' => 10,
    ],

    // ========== TP Config 整合 ==========
    'tp_integration' => [
        'auto_inject' => false,
        'inject_prefix' => 'wise',
    ],
];
