<?php
/**
 * WiseAdmin OAuth 第三方登录 — 默认配置
 *
 * 可通过 config('wise-oauth.xxx') 读取所有配置项。
 * 发布后自动复制到项目 config/ 目录，业务可按需覆盖。
 */
return [
    // ================================================================
    // 用户模型映射
    // ================================================================

    /**
     * 多用户类型映射
     * key: 用户类型标识符（admin / member）
     * value: 用户模型类 (FQCN)
     *
     * 用户模型需要 use wise\oauth\traits\HasOAuth，且具备 status 字段
     * （Admin 要求 status=1；Member 默认读取 wise-auth.member_status_field /
     * member_active_status 或模型 isActive()）。
     */
    'user_models' => [
        'admin'  => \app\admin\model\Admin::class,
        'member' => \plugin\member\model\Member::class,
    ],

    // ================================================================
    // 自动注册
    // ================================================================

    /**
     * 当 OAuth 用户无法匹配到本地用户时，是否自动创建账号
     */
    'auto_register' => true,

    /**
     * 自动注册 Admin 时的默认角色（角色 ID 数组）
     * 空数组表示不分配角色，仅创建基础账号
     */
    'default_admin_roles' => [],

    // ================================================================
    // 自动关联
    // ================================================================

    /**
     * 是否通过邮箱/手机号自动关联已有账号
     *
     * 仅使用第三方平台明确标记为已验证（emailVerified / mobileVerified）的
     * 邮箱/手机号；平台未提供验证标记时不会自动关联，避免账号接管。
     * 默认关闭。
     */
    'auto_link' => [
        'email'  => false,
        'mobile' => false,
    ],

    // ================================================================
    // 安全配置
    // ================================================================

    /**
     * State 防 CSRF 令牌有效期（秒）
     */
    'state_ttl' => 600,

    /**
     * State / PKCE 数据使用的缓存连接名（对应 config/cache.php 的 stores 键）
     * 留空表示使用应用默认缓存。多机部署必须指向共享缓存（如 Redis），
     * 否则其他节点无法校验 state。
     */
    'state_store' => '',

    /**
     * PKCE (Proof Key for Code Exchange) 增强
     * 推荐在 SPA / 移动端等无法安全存储 client_secret 的场景下启用
     *
     * 注意：只有声明 supportsPkce() 的驱动才生效（目前为 Google / GitHub / Gitee），
     * 微信、QQ、微博、钉钉不支持 PKCE，开启该开关对它们不会产生效果。
     */
    'pkce_enabled' => false,

    /**
     * Token 加密存储
     * access_token / refresh_token 落库前 AES-256-CBC 加密
     */
    'encrypt_tokens' => true,

    /**
     * 加密密钥
     * 默认由环境变量 OAUTH_ENCRYPT_KEY 提供；null 时回退使用 config('app.app_key')
     * 无可用密钥且 encrypt_tokens=true 时，加密 Token 会抛 RuntimeException
     */
    'encrypt_key' => env('OAUTH_ENCRYPT_KEY', null),

    /**
     * 频率限制
     * 按 平台 + IP 维度限制 OAuth 回调请求频率（固定窗口）
     *
     * - store: 计数使用的缓存连接名（对应 config/cache.php 的 stores 键）；
     *          留空表示使用应用默认缓存。多机部署必须指向 Redis，
     *          否则每个节点各自计数，限流形同虚设。
     */
    'rate_limit' => [
        'enabled'       => true,
        'max_attempts'  => 10,
        'decay_minutes' => 1,
        'store'         => '',
    ],

    // ================================================================
    // HTTP 客户端
    // ================================================================

    /**
     * OAuth 平台 HTTP 请求参数
     * - timeout:         总超时（秒）
     * - connect_timeout: 连接超时（秒）
     * - max_body_bytes:  响应体最大字节数（超过即拒绝，防异常大响应占满内存）
     */
    'http' => [
        'timeout'         => 10,
        'connect_timeout' => 5,
        'max_body_bytes'  => 2097152,
    ],

    // ================================================================
    // 平台驱动配置
    // ================================================================

    /**
     * OAuth 平台配置
     *
     * 每个平台包含以下字段：
     *   - driver:       驱动类 FQCN（必填）
     *   - app_id / client_id / app_key:
     *                   应用 ID / Client ID / AppKey 任一字段名均可（驱动按此顺序读取）
     *   - app_secret / client_secret:
     *                   应用密钥 / Client Secret 任一字段名均可（驱动按此顺序读取）
     *   - redirect_uri: 回调地址（必填，必须与开放平台登记一致）
     *   - scopes:       授权范围（可选，不填用驱动默认值）
     *   - enabled:      是否启用（可选，默认 true）
     *
     * 驱动命名约定：
     *   内置驱动位于 \wise\oauth\driver\ 下，自定义驱动放应用目录。
     *
     * 说明：微信小游戏（platform = 'wechat_minigame'）不使用驱动，也不需要在此配置；
     * 小游戏登录拿到 openid 后直接构造 OAuthUserInfo 交给 OAuthManager::loginOrRegister()。
     */
    'platforms' => [
        // ---- 微信开放平台（扫码登录） ----
        'wechat_open' => [
            'driver'       => \wise\oauth\driver\WechatOpenDriver::class,
            'app_id'       => env('WECHAT_OPEN_APP_ID', ''),
            'app_secret'   => env('WECHAT_OPEN_APP_SECRET', ''),
            'redirect_uri' => '',
            'scopes'       => ['snsapi_login'],
            'enabled'      => false,
        ],

        // ---- 微信公众平台（网页授权） ----
        'wechat_mp' => [
            'driver'       => \wise\oauth\driver\WechatMpDriver::class,
            'app_id'       => env('WECHAT_MP_APP_ID', ''),
            'app_secret'   => env('WECHAT_MP_APP_SECRET', ''),
            'redirect_uri' => '',
            'scopes'       => ['snsapi_userinfo'],
            'enabled'      => false,
        ],

        // ---- QQ 互联 ----
        'qq' => [
            'driver'       => \wise\oauth\driver\QqDriver::class,
            'app_id'       => env('QQ_APP_ID', ''),
            'app_secret'   => env('QQ_APP_SECRET', ''),
            'redirect_uri' => '',
            'enabled'      => false,
        ],

        // ---- GitHub OAuth ----
        'github' => [
            'driver'        => \wise\oauth\driver\GithubDriver::class,
            'client_id'     => env('GITHUB_CLIENT_ID', ''),
            'client_secret' => env('GITHUB_CLIENT_SECRET', ''),
            'redirect_uri'  => '',
            'scopes'        => ['user:email'],
            'enabled'       => false,
        ],

        // ---- 钉钉 ----
        'dingtalk' => [
            'driver'       => \wise\oauth\driver\DingtalkDriver::class,
            'app_key'      => env('DINGTALK_APP_KEY', ''),
            'app_secret'   => env('DINGTALK_APP_SECRET', ''),
            'redirect_uri' => '',
            'enabled'      => false,
        ],

        // ---- 码云 Gitee ----
        'gitee' => [
            'driver'        => \wise\oauth\driver\GiteeDriver::class,
            'client_id'     => env('GITEE_CLIENT_ID', ''),
            'client_secret' => env('GITEE_CLIENT_SECRET', ''),
            'redirect_uri'  => '',
            'enabled'       => false,
        ],

        // ---- Google OAuth ----
        'google' => [
            'driver'        => \wise\oauth\driver\GoogleDriver::class,
            'client_id'     => env('GOOGLE_CLIENT_ID', ''),
            'client_secret' => env('GOOGLE_CLIENT_SECRET', ''),
            'redirect_uri'  => '',
            'enabled'       => false,
        ],

        // ---- 微博 ----
        'weibo' => [
            'driver'       => \wise\oauth\driver\WeiboDriver::class,
            'app_key'      => env('WEIBO_APP_KEY', ''),
            'app_secret'   => env('WEIBO_APP_SECRET', ''),
            'redirect_uri' => '',
            'enabled'      => false,
        ],
    ],

    // ================================================================
    // 平台级断路器（Circuit Breaker）
    // ================================================================

    /**
     * - enabled: 是否启用熔断（默认 true）；关闭后不再读写任何缓存
     * - store:   熔断状态使用的缓存连接名（对应 config/cache.php 的 stores 键）；
     *            留空表示使用应用默认缓存（cache.default），不会硬绑定 Redis
     */
    'circuit' => [
        'enabled'           => true,
        'store'             => '',
        'failure_threshold' => 5,
        'timeout'           => 30,
        'key_prefix'        => 'wise_oauth:cb',
    ],
];
