/**
 * theme.js — 主题设置页（ESM 页面控制器）
 *
 * 入口由 wise-bootstrap.js 按 WS_CONFIG.js = ../admin/theme 动态 import，
 * DOMContentLoaded 后调用 Controller.index()。
 *
 * 职责：
 *   - 明暗 / 配色 / 侧栏：调用 Wise.theme.setMode / setScheme / setSidebar（改属性，即时生效）
 *   - 主题包卡片：调用 Wise.theme.setPack(id)（先加载新包 CSS，成功后再切 data-ws-theme）
 *   - 卡片选中态、预览加载失败占位
 *
 * 不写安装记录、不直接发安装/启用请求。
 */
const Controller = {
    index() {
        const W = window.Wise;
        const page = document.querySelector('.theme-page');
        if (!page) {
            return;
        }

        const theme = W && W.theme;
        if (!theme) {
            return;
        }

        const toast = W.ui && W.ui.toast ? W.ui.toast : null;
        const notify = (message, type) => {
            if (toast) {
                toast.show(message, type || 'info');
            }
        };

        const $ = window.jQuery;

        const sync = (themeState) => {
            const t = themeState || theme.get();

            page.querySelectorAll('[data-ws-theme-mode]').forEach((btn) => {
                const active = btn.getAttribute('data-ws-theme-mode') === t.mode;
                btn.classList.toggle('active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });

            page.querySelectorAll('[data-ws-scheme]').forEach((btn) => {
                const active = btn.getAttribute('data-ws-scheme') === t.scheme;
                btn.classList.toggle('active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });

            page.querySelectorAll('[data-ws-theme-sidebar]').forEach((btn) => {
                const active = btn.getAttribute('data-ws-theme-sidebar') === t.sidebar;
                btn.classList.toggle('active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });

            page.querySelectorAll('.theme-pack-card').forEach((card) => {
                const current = card.getAttribute('data-pack-id') === t.pack;
                card.classList.toggle('is-current', current);

                const thumb = card.querySelector('.theme-pack-thumb');
                let badge = card.querySelector('.theme-pack-current');
                if (current) {
                    if (!badge && thumb) {
                        badge = document.createElement('span');
                        badge.className = 'badge text-bg-primary theme-pack-current';
                        badge.textContent = '当前使用';
                        thumb.appendChild(badge);
                    }
                } else if (badge) {
                    badge.remove();
                }

                const btn = card.querySelector('[data-theme-pack-apply]');
                if (btn) {
                    btn.disabled = current;
                    btn.classList.toggle('btn-secondary', current);
                    btn.classList.toggle('btn-primary', !current);
                    btn.innerHTML = current
                        ? '<i class="bi bi-check2-circle me-1"></i>当前使用'
                        : '<i class="bi bi-palette me-1"></i>应用主题';
                }
            });

            const currentCode = document.getElementById('ws-current-pack');
            if (currentCode) {
                currentCode.textContent = t.pack;
            }
        };

        page.addEventListener('click', async (e) => {
            const target = e.target.closest(
                '[data-ws-theme-mode], [data-ws-scheme], [data-ws-theme-sidebar], [data-theme-pack-apply], #ws-theme-reset'
            );
            if (!target || !page.contains(target)) {
                return;
            }

            if (target.hasAttribute('data-ws-theme-mode')) {
                theme.setMode(target.getAttribute('data-ws-theme-mode'));
                return;
            }
            if (target.hasAttribute('data-ws-scheme')) {
                theme.setScheme(target.getAttribute('data-ws-scheme'));
                return;
            }
            if (target.hasAttribute('data-ws-theme-sidebar')) {
                theme.setSidebar(target.getAttribute('data-ws-theme-sidebar'));
                return;
            }
            if (target.id === 'ws-theme-reset') {
                target.disabled = true;
                try {
                    await theme.reset();
                    notify('已恢复网站默认主题', 'success');
                } catch (err) {
                    notify('恢复默认失败，请稍后重试', 'error');
                } finally {
                    target.disabled = false;
                    sync();
                }
                return;
            }

            const packId = target.getAttribute('data-theme-pack-apply');
            if (!packId || target.disabled) {
                return;
            }

            const previousHtml = target.innerHTML;
            target.disabled = true;
            target.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>应用中…';

            try {
                const resolved = await theme.setPack(packId);
                if (resolved && resolved.pack === packId) {
                    notify('已应用主题：' + packId, 'success');
                } else {
                    target.innerHTML = previousHtml;
                    notify('主题包加载失败，已保留当前主题', 'error');
                }
            } catch (err) {
                target.innerHTML = previousHtml;
                notify('主题包加载失败，已保留当前主题', 'error');
            } finally {
                sync();
            }
        });

        // 预览图加载失败：隐藏图片，露出包名占位
        document.addEventListener('error', (e) => {
            const img = e.target;
            if (!img || !img.matches || !img.matches('[data-pack-preview]')) {
                return;
            }
            const fallback = img.parentNode ? img.parentNode.querySelector('.theme-pack-fallback') : null;
            img.hidden = true;
            if (fallback) {
                fallback.hidden = false;
            }
        }, true);

        sync();
        theme.onChange((payload) => sync(payload));

        // 与其它标签页同步包/维度后，页面按钮也跟随
        if ($) {
            $(window).on('pageshow', () => sync());
        }
    },
};

export default Controller;
