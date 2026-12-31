/**
 * admin/login.js — 登录页控制器（ESM）
 *
 * 依赖：jQuery/Bootstrap（全局 script）、
 *       FormValidator（window.WsFormValidator）、
 *       Layer（window.Layer）、Wise.util/Cookie（ESM 门面）
 */
const $ = window.jQuery;
const Layer = window.Layer;
const FormValidator = window.WsFormValidator;
const Cookie = window.Cookie;

const Controller = {
    index() {
        const captchaEnabled = window.captcha_enabled !== false;

        // 表单校验器实例：revealCaptcha() 需要调用 refresh() 让动态规则生效
        let validator = null;

        // 刷新验证码
        function refreshCaptcha(retryCount = 0) {
            const img = document.getElementById('captchaImg');
            const keyInput = document.getElementById('captcha-key');
            if (!img || !keyInput) return;
            const url = window.captcha_image_url + '?t=' + Date.now();

            fetch(url)
                .then(function (response) {
                    const key = response.headers.get('X-Captcha-Key');
                    if (key) keyInput.value = key;
                    return response.blob();
                })
                .then(function (blob) {
                    if (img._captchaObjectUrl) URL.revokeObjectURL(img._captchaObjectUrl);
                    img._captchaObjectUrl = URL.createObjectURL(blob);
                    img.src = img._captchaObjectUrl;
                    img.style.opacity = '1';
                })
                .catch(function () {
                    // 第一次失败：自动重试一次
                    if (retryCount < 1) {
                        return refreshCaptcha(retryCount + 1);
                    }
                    // 二次失败：清空 key，降级直接加载图片，并提示用户
                    keyInput.value = '';
                    img.src = url;
                    img.style.opacity = '0.6';
                    Layer.toast({ content: '验证码加载失败，请刷新重试', type: 'warning', time: 3000 });
                });
        }

        /**
         * 显示验证码（首次登录默认隐藏，由服务端指令触发）
         *
         * 服务端 LoginGuardMiddleware → CaptchaCheckAction 只在失败次数达到
         * require_captcha_after_failures 阈值时才校验验证码，并返回
         * data.need_captcha=true。此时才把验证码行显示出来并挂上必填规则。
         *
         * 规则延迟挂载的原因：#captchaCode 初始没有 data-validation，
         * 隐藏期间不会被 FormValidator 判为必填而挡住提交。
         */
        function revealCaptcha() {
            const row = document.getElementById('captcha-row');
            const input = document.getElementById('captchaCode');
            if (!row || !input) return;

            const firstTime = row.style.display === 'none';
            row.style.display = '';

            if (firstTime) {
                input.setAttribute('data-validation', 'required|minLength:4|maxLength:4');
                if (validator && typeof validator.refresh === 'function') {
                    validator.refresh();
                }
            }

            input.value = '';
            refreshCaptcha();
            input.focus();
        }

        if (captchaEnabled) {
            // 不在加载时生成验证码：绝大多数首次登录用不到，
            // 白白消耗一次生成频率配额，也会让"首屏就显示验证码"。
            $('.captcha-img').click(function () { refreshCaptcha(); });
        }

        // 表单校验 + 提交
        validator = new FormValidator('loginForm', {
            liveValidation: true,
            showIcons: true,
            feedbackPlaceholder: true,
            onSubmit(form, e) {
                const data = $(form).serialize();
                $.ajax({
                    url: window.dologin_url,
                    type: 'post',
                    data: data,
                    dataType: 'json',
                    beforeSend() {
                        $('button[type="submit"]').prop('disabled', true).text('登录中...');
                    },
                    success(res) {
                        if (res.code == 0) {
                            // 清掉上一个账号的权限缓存，避免同标签换账号后沿用旧权限做按钮显隐
                            try {
                                sessionStorage.removeItem('ws:permission:v1');
                            } catch (e) {
                                // 隐私模式下不可用，忽略
                            }

                            // 仅记住勾选偏好；真正的免登录令牌由服务端以 HttpOnly Cookie 下发
                            $('[name="keeplogin"]').prop('checked')
                                ? Cookie.set('keeplogin', '1', { days: 7, path: '/' })
                                : Cookie.delete('keeplogin', { path: '/' });
                            Layer.toast({
                                content: res.msg,
                                type: 'success',
                                time: 2000,
                                end() {
                                    if (window.self === window.top) {
                                        window.location.href = res.data.url;
                                    } else {
                                        const referer = (Wise?.util?.url?.getParam?.('referer')) || res.data.url;
                                        window.location.href = referer;
                                    }
                                },
                            });
                        } else {
                            Layer.toast({ content: res.msg, type: 'warning' });
                            // 服务端要求验证码时才显示：CaptchaCheckAction 的响应数据是
                            // snake_case 的 need_captcha（旧前端误读过 camelCase 的 needcaptcha，
                            // 两个都兼容，避免服务端字段调整后再次静默失效）
                            const data = (res && res.data) ? res.data : {};
                            if (captchaEnabled && (data.need_captcha === true || data.needcaptcha === true)) {
                                revealCaptcha();
                            }
                            $('button[type="submit"]').prop('disabled', false).text('登录');
                        }
                    },
                    error(jqXHR) {
                        const status = jqXHR.status;
                        const bizCode = jqXHR.responseJSON && jqXHR.responseJSON.code;
                        let msg;

                        // 1080/1081/1082：wise-login-security 的 CSRF 令牌缺失/过期/不匹配。
                        // 令牌存在 Session 里，页面停留过久或换标签页会失效，刷新即可。
                        if (bizCode === 1080 || bizCode === 1081 || bizCode === 1082) {
                            msg = '页面已过期，请刷新后重试';
                        } else {
                            switch (status) {
                                case 401: msg = '登录凭证无效或已过期，请刷新页面重试'; break;
                                case 403: msg = '账号已被禁用或IP受限，请联系管理员'; break;
                                case 429: msg = '请求过于频繁，请稍后再试'; break;
                                case 500: msg = '服务器内部错误，请稍后重试'; break;
                                case 503: msg = '服务暂不可用，请稍后重试'; break;
                                default:  msg = '网络错误，请检查网络连接后重试'; break;
                            }
                        }
                        Layer.toast({ content: msg, type: 'warning', time: 4000 });
                        $('button[type="submit"]').prop('disabled', false).text('登录');
                    },
                });
            },
        });

        // 首屏即需要验证码（输错达阈值后刷新页面 / 阈值为 0）：直接显示
        // 服务端 Login::index 通过 captcha_required 下发，见 wise\login\captcha\CaptchaPolicy
        if (captchaEnabled && window.captcha_required === true) {
            revealCaptcha();
        }

        // 密码可见性切换
        $('#togglePassword').on('click', function () {
            var input = document.getElementById('loginPassword');
            var icon = this.querySelector('i');
            var isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            icon.className = isPassword ? 'bi bi-eye-slash' : 'bi bi-eye';
            this.setAttribute('aria-label', isPassword ? '隐藏密码' : '显示密码');
        });
    },
};

export default Controller;
