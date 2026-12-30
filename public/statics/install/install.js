/**
 * WiseAdmin 安装向导 - 公共工具脚本
 *
 * 通用提示/转义/密码强度函数在 layout.html 内联脚本中定义（所有页面共用）；
 * 本文件只放独立工具，不再绑定全局表单事件、也不覆盖密码强度实现，
 * 避免与各页面自己的提交流程互相干扰。
 */
(function (window) {
    'use strict';

    window.WiseInstall = window.WiseInstall || {};

    /**
     * 生成随机密码（优先使用 Crypto API）
     */
    window.WiseInstall.generatePassword = function (length) {
        const chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*';
        const size = Math.min(Math.max(parseInt(length, 10) || 12, 8), 64);
        const buf = new Uint32Array(size);

        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(buf);
        } else {
            for (let i = 0; i < size; i++) {
                buf[i] = Math.floor(Math.random() * 0xffffffff);
            }
        }

        let password = '';
        for (let i = 0; i < size; i++) {
            password += chars.charAt(buf[i] % chars.length);
        }
        return password;
    };
})(window);
