<?php
declare(strict_types=1);

/**
 * Wise-JWT 配置文件
 *
 */

return [
    // ── 默认 Guard 与密钥 ──
    'default'     => 'app',
    'algorithm'   => 'HS256',

    // HMAC 密钥（HS256/HS384/HS512）
    // 优先级：secret > secret_base64 > secret_file
    'secret'      => env('JWT_SECRET', ''),
    'secret_base64' => env('JWT_SECRET_BASE64', ''),
    'secret_file'   => env('JWT_SECRET_FILE', ''),

    // RSA/EC/EdDSA 非对称密钥（仅在使用非对称算法时需要）
    // 优先级：直接值 > _base64 > _file
    'private_key'      => env('JWT_PRIVATE_KEY', ''),
    'private_key_base64' => env('JWT_PRIVATE_KEY_BASE64', ''),
    'private_key_file'   => env('JWT_PRIVATE_KEY_FILE', ''),
    'public_key'       => env('JWT_PUBLIC_KEY', ''),
    'public_key_base64'  => env('JWT_PUBLIC_KEY_BASE64', ''),
    'public_key_file'    => env('JWT_PUBLIC_KEY_FILE', ''),

    // ── 签发参数 ──
    'issuer'      => 'wiseadmin',
    'audience'    => '',
    'ttl'         => 7200,
    'refresh_ttl' => 1800,

    // ── 时间容差（秒） ──
    'leeway'      => 0,

    // ── 黑名单 ──
    'blacklist' => [
        'enable'   => true,
        'driver'   => 'cache',
        'prefix'   => 'jwt:blacklist:',
        'db_table' => 'jwt_blacklist',
        // 惰性清理过期条目的概率（0-100）；默认 0，避免在 HTTP 请求路径执行 DELETE，
        // 建议通过 `php think wise:jwt:blacklist --clear` 定时清理
        'cleanup_probability' => 0,
    ],

    // ── Refresh Token 双令牌模式 ──
    'refresh_token' => [
        // 旧开关（兼容保留）：与 rotation 任一为 false 即关闭 Rotation
        'enable'      => true,
        // 是否启用 Rotation（旧 Refresh Token 一次换票即失效）；关闭后重放检测失效
        'rotation'    => true,
        'ttl'         => 2592000,  // Refresh Token 有效期，默认 30 天（guard 级 refresh_token_ttl 可覆盖）
        'fingerprint' => false,
    ],

    // ── 设备指纹绑定 ──
    'fingerprint' => [
        'enable' => false,
        'level'  => 'MEDIUM',  // LOW(仅UA) | MEDIUM(UA+IP) | HIGH(UA+IP+Lang+Encoding)
        'strict' => false,
    ],

    // ── 频率限制 ──
    'throttle' => [
        'enable'       => false,
        'max_attempts' => 5,
        'decay_seconds' => 60,
        'key_type'     => 'ip',
        'prefix'       => 'jwt:throttle:',
        // 限流使用的缓存 store。留空 = 自动探测（存在 redis store 就用 redis）。
        // 必须落在支持原子自增的后端：file 驱动的自增是「读 + 写」两步，
        // Swoole 并发下计数会丢，爆破防护会失效。
        'store'        => '',
    ],

    // ── 全局令牌失效 ──
    'global_revoke' => [
        'enable' => false,
    ],

    // ── 令牌版本号持久化（防缓存清除导致令牌重新有效） ──
    'version_persistence' => [
        // 是否启用文件持久化（强烈建议开启）
        'enable'    => true,
        // 持久化文件存储目录，留空使用默认 runtime/wise-jwt/version/
        // 建议配置到项目 data 目录，确保不随 cache:clear 丢失
        'file_path' => '',
        // 持久化文件损坏时的策略：zero=回退 0 并记录 error（兼容旧行为）；reject=拒绝校验（fail-closed）
        'corrupt_strategy' => 'zero',
        // 持久化写入失败时是否抛异常（true=fail-closed；false=仅记录 error，缓存仍生效）
        'fail_on_persist_error' => false,
    ],

    // ── 密钥轮换 ──
    'keys' => [],

    // ── Token 提取 ──
    // 默认仅 Bearer：query 会让令牌进入 URL/日志/Referer，cookie 需配套 CSRF 防护，
    // 二者应由使用方按场景显式开启（路由级参数或此处追加）。
    'token' => [
        'extractors'  => ['bearer'],
        'header_name' => 'Authorization',
        'cookie_name' => 'wise_token',
        'query_name'  => 'token',
    ],

    // ── 多 Guard 支持 ──
    'guards' => [
        'app' => [
            'algorithm'         => 'HS256',
            // 留空则自动继承顶层 secret
            'secret'            => '',
            'private_key'       => '',
            'public_key'        => '',
            'issuer'            => 'wiseadmin-app',
            'audience'          => '',
            'ttl'               => 7200,
            'refresh_ttl'       => 1800,
            // Refresh Token 有效期留空/不配置时继承顶层 refresh_token.ttl
            'blacklist'         => [
                'enable'   => true,
                'driver'   => 'cache',
                'prefix'   => 'jwt:blacklist:',
                'db_table' => 'jwt_blacklist',
            ],
        ],
        'admin' => [
            'algorithm'         => 'HS256',
            // 管理后台独立 HMAC 密钥，通过 JWT_ADMIN_SECRET 环境变量配置
            'secret'            => env('JWT_ADMIN_SECRET', ''),
            'private_key'       => '',
            'public_key'        => '',
            'issuer'            => 'wiseadmin-admin',
            'audience'          => '',
            'ttl'               => 3600,
            'refresh_ttl'       => 900,
            // 后台独立 Refresh Token 有效期（14 天），覆盖顶层 refresh_token.ttl
            'refresh_token_ttl' => 1209600,
            'blacklist'         => [
                'enable'   => true,
                'driver'   => 'cache',
                'prefix'   => 'jwt:admin:blacklist:',
                'db_table' => 'jwt_blacklist',
            ],
        ],
    ],

    // ── 自动续签 ──
    'auto_refresh' => true,

    // ── 中间件行为 ──
    'hook' => [
        // 认证成功钩子抛异常时是否拒绝请求（fail-closed）；false=记录日志后继续
        'fail_closed' => true,
    ],
    'context' => [
        // 无 user_id 自定义声明时，是否用 sub 填充 RequestContext 的 user_id
        'user_id_from_sub' => false,
    ],

    // ── 校验规则 ──
    'validation' => [
        'check_expiration' => true,
        'check_not_before' => true,
        'check_issued_at'  => true,
        'check_issuer'     => true,
        'check_audience'   => false,
    ],
];
