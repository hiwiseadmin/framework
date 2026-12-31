<?php

return [
    "base" => [
        "site_name" => '首页'
    ],
    'register' => [
        // 手机号注册是否校验短信验证码
        'verify_sms_code' => true,

        // 邮箱注册是否验证邮箱归属（默认开启）
        //   true  → 注册后 status=0（待激活），须在 /member/verify-email 输入邮件验证码才转 active；
        //   false → 注册即 active，邮箱退化为"账号标识"（本地无 SMTP 时用这个）。
        'verify_email' => true,

        // 本地开发无 SMTP 时的调试开关：为 true 且 app_debug 开启时，
        // /member/email/code 的响应会带回 debug_code（生产必须为 false）。
        'debug_code' => false,

        // 开放的注册方式（按顺序渲染为注册页 tab）：
        //   mobile   手机号 + 短信验证码（受 verify_sms_code 控制）
        //   email    邮箱 + 密码
        //   username 自定义账号 + 密码
        // 只留一种时注册页不显示切换 tab；留空 / 全部非法时回落到 mobile。
        // 改完即生效：配置缓存带本文件 mtime 指纹，文件一改旧缓存自动作废。
        // 注意优先级——若在后台（wise-config，namespace=member）保存过同名键，
        // DB 值会覆盖本文件，此时请改后台或先删掉 DB 覆盖项。
        'methods' => ['mobile', 'email', 'username'],
    ],
];
