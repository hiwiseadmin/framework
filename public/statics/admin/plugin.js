/**
 * plugin.js — ESM 模块（已从 AMD 迁移）
 */
const $ = window.jQuery;
const Table = window.EnhancedTable;
// toast / getChildFrame 仍走 ws-layer 底层（合法导出）；弹窗一律走 Wise.ui.dialog。
const layer = window.parent.Layer || window.Layer;

/**
 * 弹窗门面（UIS v1.1 §4）：优先取父窗口的 Wise.ui.dialog（插件页运行在标签页 iframe 内），
 * 惰性解析 —— 本脚本执行时 wise-bundle 尚未就绪。
 */
function wui() {
    const candidates = [];
    try {
        if (window.parent && window.parent !== window) candidates.push(window.parent);
    } catch (e) { /* 跨域 */ }
    candidates.push(window);
    for (let i = 0; i < candidates.length; i++) {
        try {
            const w = candidates[i];
            if (w.Wise && w.Wise.ui) return w.Wise.ui;
        } catch (e) { /* 跨域访问被拒 */ }
    }
    return null;
}
const dialog = {
    open(content, title, options) {
        const ui = wui();
        if (ui && ui.dialog && typeof ui.dialog.open === 'function') {
            return ui.dialog.open(content, title || '', options || {});
        }
        layer && layer.toast && layer.toast({ content: '弹窗组件未加载，无法打开弹窗', type: 'danger' });
        return null;
    },
    iframe(url, options) {
        const ui = wui();
        if (ui && ui.dialog && typeof ui.dialog.iframe === 'function') {
            return ui.dialog.iframe(url, options || {});
        }
        return dialog.open(url, (options || {}).title || '', options || {});
    },
    confirm(message, options) {
        const ui = wui();
        if (ui && ui.dialog && typeof ui.dialog.confirm === 'function') {
            return ui.dialog.confirm(message, options || {});
        }
        return Promise.resolve(typeof window.confirm === 'function' ? window.confirm(message) : false);
    },
    getChildFrame(selector, index) {
        const ui = wui();
        if (ui && ui.dialog && typeof ui.dialog.getChildFrame === 'function') {
            return ui.dialog.getChildFrame(selector, index);
        }
        return layer && typeof layer.getChildFrame === 'function' ? layer.getChildFrame(selector, index) : $();
    },
};

const OK_CODE = 0;

/** 读取后台 CSRF Cookie（登录等本地写接口需要） */
function csrfToken() {
    const match = document.cookie.match(/(?:^|;\s*)csrf_token=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * 列表行数据缓存（ident → 行）。
 *
 * 行内按钮只能拿到 data-* 属性，而「安装状态冲突」弹窗需要整行数据
 * （severity / state_key / migration_rows / declared_tables / residual_tables），
 * 故在 load-success 里按 ident 建索引供弹窗取用。
 */
const rowIndex = {};

/** HTML 转义（弹窗内容含表名/插件名，需防注入） */
function esc(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, (m) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[m]));
}

/**
 * 插件配置弹层的标题 HTML（图标 + 插件名）。
 *
 * 配置页（admin/view/plugin/config.html）已不再渲染 `.ws-page-header`，标题上移到
 * ws-layer 的框架标题栏。图标只能由服务端给出（manifest 顶层 icon），故配置页用
 * `#ws-plugin-config-meta` 暴露元信息，本函数在 iframe 加载完成后读取并拼装。
 *
 * 标题写入走 ws-layer 的 setTitle()，内部是 `.html()`，因此允许内联标签。
 *
 * @param {Object} layero ws-layer 传入的 $layer（顶层窗口里的 jQuery 对象）
 * @returns {string} 标题 HTML；读不到元信息时返回空串，由调用方回落纯文本标题
 */
function configLayerTitle(layero) {
    try {
        const $layer = layero && typeof layero.find === 'function' ? layero : $(layero);
        const iframe = $layer.find('iframe')[0];
        const doc = iframe && (iframe.contentDocument || (iframe.contentWindow && iframe.contentWindow.document));
        const meta = doc && doc.getElementById('ws-plugin-config-meta');
        if (!meta) return '';

        const title = meta.getAttribute('data-plugin-title') || '插件配置';
        const type = (meta.getAttribute('data-plugin-icon-type') || 'bi').toLowerCase();
        const value = meta.getAttribute('data-plugin-icon-value') || '';
        const color = meta.getAttribute('data-plugin-icon-color') || '';
        // color 是图标主题色（可选）：只保留颜色字面量需要的字符，
        // 去掉 ; : " 等，避免把 primary/danger 之类主题名或注入片段塞进 style
        const safeColor = color.replace(/[^#0-9a-zA-Z(),.%\-\s]/g, '').trim();
        const colorStyle = safeColor ? 'color:' + safeColor + ';' : '';

        let icon;
        if (!value) {
            icon = '<i class="bi bi-gear"></i>';
        } else if (type === 'image') {
            icon = '<img src="' + esc(value) + '" alt="" style="width:1em;height:1em;object-fit:contain;">';
        } else if (type === 'emoji') {
            icon = '<span style="font-size:1.1em;' + colorStyle + '">' + esc(value) + '</span>';
        } else {
            icon = '<i class="' + esc(value) + '" style="' + colorStyle + '"></i>';
        }

        return '<span style="display:inline-flex;align-items:center;gap:.4rem;">'
            + icon + '<span>' + esc(title) + '</span></span>';
    } catch (e) {
        // 跨域/iframe 尚未就绪：保持调用方给的标题
        return '';
    }
}

/**
 * 通知顶部框架刷新「应用启动台」。
 *
 * 启动台在首页是服务端直出的快照，安装/卸载插件会改变插件入口集合。
 * 页面控制器（admin/index.js）已把刷新能力挂到 window.Wise.launcher.reload，
 * 这里通过 window.parent 调用；非 iframe / 无该 API 时静默降级。
 */
function notifyLauncherReload() {
    try {
        const topWin = window.parent || window;
        const api = topWin.Wise && topWin.Wise.launcher;
        if (api && typeof api.reload === 'function') {
            api.reload();
        }
    } catch (e) {
        // 独立打开页面或跨域时忽略，不影响插件操作本身
    }
}

/**
 * 重装请求（P1）：/admin/plugin/reinstall
 *
 * @param {string} ident   插件标识
 * @param {string} mode    repair（保留数据）| force（清库重建，删数据）
 * @param {Function} onDone 成功回调（通常是刷新表格）
 */
function doReinstall(ident, mode, onDone) {
    $.ajax({
        url: '/admin/plugin/reinstall',
        type: 'POST',
        data: { plugin: ident, mode: mode },
        dataType: 'json',
        success(res) {
            if (res && res.code === OK_CODE) {
                layer.top().toast({ content: res.msg || '操作成功', type: 'success' });
                if (typeof onDone === 'function') onDone();
            } else {
                layer.top().toast({ content: '操作失败：' + ((res && res.msg) || '未知错误'), type: 'error' });
            }
        },
        error() {
            layer.top().toast({ content: '操作失败：请求错误', type: 'error' });
        },
    });
}

/**
 * 安装状态冲突弹窗（P1）。
 *
 * 把后端自检的三处事实摆给运营看，并给出两条出路：
 *   仅修复状态（保留数据，安全） / 清库重装（删除数据表，危险，二次确认）
 * 这样"列表未安装、点安装报表已存在"就不再是死路。
 */
function showConflictDialog(row, onDone) {
    const tables = row.residual_tables || [];
    const shown = tables.slice(0, 20);
    const rest = tables.length > shown.length
        ? '<li class="text-muted">… 其余 ' + (tables.length - shown.length) + ' 张</li>'
        : '';
    const tableList = tables.length
        ? '<ul class="mb-2 ps-3">' + shown.map((t) => '<li><code>' + esc(t) + '</code></li>').join('') + rest + '</ul>'
        : '<div class="text-muted mb-2">未检测到残留数据表</div>';

    const html = ''
        + '<div style="line-height:1.7">'
        + '<div class="mb-2">插件 <b>' + esc(row.name || row.ident) + '</b>'
        + '（<code>' + esc(row.ident) + '</code>）的安装记录不一致：</div>'
        + '<table class="table table-sm mb-2"><tbody>'
        + '<tr><td style="width:140px">① 安装状态键</td><td>'
        + (Number(row.state_key) ? '已记录' : '<span class="text-danger">未记录</span>') + '</td></tr>'
        + '<tr><td>② 迁移记录</td><td>' + Number(row.migration_rows || 0) + ' 条</td></tr>'
        + '<tr><td>③ 数据库实际表</td><td>' + tables.length + ' / '
        + Number(row.declared_tables || 0) + ' 张仍存在</td></tr>'
        + '</tbody></table>'
        + '<div class="mb-1">该插件声明的数据表：</div>' + tableList
        + '<div class="text-danger mb-2">「清库重装」会<strong>永久删除</strong>以上数据表的全部数据。</div>'
        + '<div class="text-muted small">命令行等价操作：'
        + '<code>php think plugin:migrate:rollback -p ' + esc(row.ident) + ' --all</code></div>'
        + '</div>';

    dialog.open(html, '安装状态冲突', {
        icon: -1,
        area: ['640px', 'auto'],
        btn: ['仅修复状态（保留数据）', '清库重装（删除数据表）', '取消'],
        yes() {
            doReinstall(row.ident, 'repair', onDone);
            return true;
        },
        btn2() {
            dialog.confirm(
                '将删除该插件的 ' + tables.length + ' 张数据表并重新建表灌初始数据，'
                + '全部业务数据不可恢复。确定继续吗？',
                { icon: 'danger' }
            ).then((ok) => {
                if (ok) doReinstall(row.ident, 'force', onDone);
            });
            return true;
        },
    });
}

/**
 * 弹层内容所在窗口的 jQuery
 *
 * 插件中心运行在后台标签页 iframe 中，而 `layer.open` 的弹层内容创建在父窗口，
 * 因此弹层内的选择器必须用父窗口的 jQuery（与 config 弹层同一约束）。
 */
function layer$() {
    return window.parent && window.parent.jQuery ? window.parent.jQuery : $;
}

/**
 * 打开市场访问令牌弹窗
 *
 * 触发场景：
 *  - 在线插件列表返回 auth_required 且服务端 auth_action !== 'none'；
 *  - 评价接口返回 401 / auth_required；
 *  - 用户点击工具栏「访问令牌」按钮（data-bs-toggle 打开）。
 *
 * @param {string} [message] 服务端下发的提示文案（展示在弹窗内）
 */
function openTokenModal(message) {
    const modalEl = document.getElementById('tokenModal');
    if (!modalEl) return;

    const notice = modalEl.querySelector('#tokenNotice');
    if (notice) {
        if (message) {
            notice.textContent = message;
            notice.hidden = false;
        } else {
            notice.hidden = true;
            notice.textContent = '';
        }
    }

    try {
        if (window.bootstrap && window.bootstrap.Modal) {
            const inst = typeof window.bootstrap.Modal.getOrCreateInstance === 'function'
                ? window.bootstrap.Modal.getOrCreateInstance(modalEl)
                : new window.bootstrap.Modal(modalEl);
            inst.show();
        } else {
            const btn = document.getElementById('plugin_token');
            if (btn) btn.click();
        }
    } catch (e) { /* 弹窗组件异常时保留当前列表 */ }

    loadTokenStatus();
}

/** 读取并展示当前令牌状态（只显示前缀，不回显明文） */
function loadTokenStatus() {
    const statusEl = document.getElementById('tokenStatus');
    const clearBtn = document.getElementById('tokenClearBtn');
    if (!statusEl) return;

    $.ajax({
        url: '/admin/plugin/marketTokenStatus',
        type: 'GET',
        dataType: 'json',
        success(res) {
            if (!res || res.code !== OK_CODE) {
                statusEl.textContent = (res && res.msg) || '读取访问令牌状态失败';
                return;
            }
            const d = res.data || {};
            if (d.configured) {
                statusEl.innerHTML = '<span class="badge bg-success me-1">已配置</span>'
                    + '<code>' + esc(d.token_prefix || '') + '…</code>'
                    + (d.token_type === 'personal_access_token'
                        ? ' <span class="text-secondary">个人访问令牌</span>'
                        : ' <span class="text-warning">非 wspat_ 前缀（可能是临时 JWT），建议改用个人访问令牌</span>');
                if (clearBtn) clearBtn.hidden = false;
            } else {
                statusEl.innerHTML = '<span class="badge bg-secondary me-1">未配置</span>'
                    + '<span class="text-secondary">在线插件列表需要访问令牌</span>';
                if (clearBtn) clearBtn.hidden = true;
            }
        },
        error() {
            statusEl.textContent = '读取访问令牌状态失败';
        },
    });
}

/** 绑定访问令牌弹窗交互（保存 / 清除），页面初始化时调用一次 */
function initTokenModal() {
    const modalEl = document.getElementById('tokenModal');
    if (!modalEl) return;

    const form = document.getElementById('tokenForm');
    const input = document.getElementById('tokenInput');
    const errorBox = document.getElementById('tokenError');
    const saveBtn = document.getElementById('tokenSaveBtn');
    const clearBtn = document.getElementById('tokenClearBtn');
    const tokenBtn = document.getElementById('plugin_token');

    const showErr = (msg) => {
        if (!errorBox) return;
        errorBox.textContent = msg || '';
        errorBox.hidden = !msg;
    };

    if (tokenBtn) tokenBtn.addEventListener('click', loadTokenStatus);

    if (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            showErr('');

            const token = (input ? input.value : '').trim();
            if (!token) {
                showErr('请输入访问令牌');
                return;
            }

            if (saveBtn) saveBtn.disabled = true;

            $.ajax({
                url: '/admin/plugin/marketTokenSave',
                type: 'POST',
                data: { token: token },
                dataType: 'json',
                headers: { 'X-CSRF-TOKEN': csrfToken() },
                success(res) {
                    if (res && res.code === OK_CODE) {
                        if (input) input.value = '';
                        layer.toast({ content: (res && res.msg) || '访问令牌已保存', type: 'success' });
                        try {
                            const inst = window.bootstrap && window.bootstrap.Modal
                                ? window.bootstrap.Modal.getInstance(modalEl)
                                : null;
                            if (inst) inst.hide();
                        } catch (e) { /* ignore */ }
                        window.setTimeout(() => window.location.reload(), 400);
                    } else {
                        showErr((res && res.msg) || '保存失败');
                        if (saveBtn) saveBtn.disabled = false;
                    }
                },
                error() {
                    showErr('网络错误，请重试');
                    if (saveBtn) saveBtn.disabled = false;
                },
            });
        });
    }

    if (clearBtn) {
        clearBtn.addEventListener('click', function () {
            dialog.confirm('确认清除已保存的市场访问令牌？清除后在线插件列表将无法加载。', {
                title: '清除访问令牌',
                okText: '确认清除',
            }).then(function (ok) {
                if (!ok) return;

                $.ajax({
                    url: '/admin/plugin/marketTokenClear',
                    type: 'POST',
                    data: {},
                    dataType: 'json',
                    headers: { 'X-CSRF-TOKEN': csrfToken() },
                    success(res) {
                        if (res && res.code === OK_CODE) {
                            layer.toast({ content: (res && res.msg) || '访问令牌已清除', type: 'success' });
                            window.setTimeout(() => window.location.reload(), 400);
                        } else {
                            showErr((res && res.msg) || '清除失败');
                        }
                    },
                    error() {
                        showErr('网络错误，请重试');
                    },
                });
            });
        });
    }
}

/**
 * 打开评价弹层：先取资格与我的评价，再渲染表单。
 *
 * 未配置/失效访问令牌时打开令牌输入弹窗（不自动提交、不打断其它操作）；
 * 服务端返回 auth_action=none（如账号冻结）时只提示文案，不引导更换令牌。
 */
function openReviewDialog(ident, fallbackVersion, pluginId) {
    $.ajax({
        url: '/admin/plugin/review',
        type: 'GET',
        data: { ident: ident, plugin_id: pluginId || 0 },
        dataType: 'json',
        success(res) {
            if (res && res.code === 401) {
                const msg = res.msg || '需要访问令牌';
                layer.toast({ content: msg, type: 'warning' });
                if (!res.data || res.data.auth_action !== 'none') {
                    openTokenModal(msg);
                }
                return;
            }

            if (!res || res.code !== OK_CODE) {
                layer.toast({ content: (res && res.msg) || '获取评价状态失败', type: 'error' });
                return;
            }

            showReviewForm(ident, res.data || {}, fallbackVersion || '', pluginId || 0);
        },
        error() {
            layer.toast({ content: '请求失败', type: 'error' });
        },
    });
}

/**
 * 评价表单（评分 + 使用标签 + 一句话 + 使用版本）
 *
 * 提交后进入审核；已有评价时预填并显示「修改评价」。
 * 标签是固定四类（与后端 Review::TAGS 同源），不接受自由文本。
 */
function showReviewForm(ident, data, fallbackVersion, pluginId) {
    var review = data.review || null;
    var rating = review ? Number(review.rating) : 5;
    var version = review && review.version ? review.version : fallbackVersion;
    var selected = review && review.tags ? review.tags : [];

    var options = [5, 4, 3, 2, 1].map(function (n) {
        return '<option value="' + n + '"' + (n === rating ? ' selected' : '') + '>' + n + ' 星</option>';
    }).join('');

    var tagLabels = {
        docs: '文档清楚',
        out_of_box: '开箱可用',
        upgrade: '升级无痛',
        pitfalls: '有坑',
    };

    var tagsHtml = Object.keys(tagLabels).map(function (key) {
        var checked = selected.indexOf(key) >= 0 ? ' checked' : '';
        return '<label class="form-check form-check-inline">'
            + '<input class="form-check-input" type="checkbox" name="review-tags" value="' + key + '"' + checked + '>'
            + '<span class="form-check-label">' + tagLabels[key] + '</span></label>';
    }).join('');

    var html = '<div style="padding:16px 18px;">'
        + (data.allowed === false
            ? '<div class="alert alert-warning py-2">' + esc(data.reason || '当前账号暂不具备评价资格') + '</div>'
            : '')
        + '<div class="row g-2 mb-3">'
        + '<div class="col-6"><label class="form-label">评分</label>'
        + '<select class="form-select" id="review-rating">' + options + '</select></div>'
        + '<div class="col-6"><label class="form-label">使用版本</label>'
        + '<input type="text" class="form-control" id="review-version" maxlength="32" value="'
        + esc(version || '') + '" placeholder="如 1.0.0"></div>'
        + '</div>'
        + '<div class="mb-3"><label class="form-label">使用标签（可多选）</label><div>' + tagsHtml + '</div></div>'
        + '<div class="mb-1"><label class="form-label">一句话评价（≤200 字）</label>'
        + '<textarea class="form-control" id="review-content" rows="4" maxlength="200">'
        + esc(review ? review.content : '') + '</textarea></div>'
        + '<div class="form-text">提交后进入审核；同一插件只有一条评价，再次提交视为修改。</div>'
        + '</div>';

    layer.open({
        type: 1,
        title: (review ? '修改评价' : '评价插件') + ' - ' + ident,
        area: ['560px', 'auto'],
        content: html,
        btn: ['提交', '取消'],
        yes: function (index) {
            var $layer = layer$();
            var tags = $layer('input[name="review-tags"]:checked').map(function () {
                return $(this).val();
            }).get();

            $.ajax({
                url: '/admin/plugin/reviewSubmit',
                type: 'POST',
                data: {
                    ident: ident,
                    plugin_id: pluginId || 0,
                    rating: $layer('#review-rating').val(),
                    content: $layer('#review-content').val(),
                    version: $layer('#review-version').val(),
                    tags: tags,
                },
                headers: { 'X-CSRF-TOKEN': csrfToken() },
                dataType: 'json',
                success(res) {
                    if (res && res.code === 401) {
                        const msg = res.msg || '需要访问令牌';
                        layer.toast({ content: msg, type: 'warning' });
                        if (!res.data || res.data.auth_action !== 'none') {
                            layer.close(index);
                            openTokenModal(msg);
                        }
                        return;
                    }
                    if (res && res.code === OK_CODE) {
                        layer.toast({ content: res.msg || '评价已提交', type: 'success' });
                        layer.close(index);
                    } else {
                        layer.toast({ content: (res && res.msg) || '提交失败', type: 'error' });
                    }
                },
                error() {
                    layer.toast({ content: '请求失败', type: 'error' });
                },
            });
            return false;
        },
    });
}

const Controller = {
        index() {
            // 当前激活的分类（0 = 全部）。
            // 用变量维护而非依赖 DOM 的 active 状态：切换「全部/本地插件」后
            // 分类 tab 会按响应重建，DOM active 不再可靠，必须以本值为准。
            let currentCatid = 0;

            // 安装状态列：正常态沿用通用 normal 渲染（颜色徽标 + searchList 文案）；
            // 因库包依赖缺失而**不会被加载**时，改为展示诊断徽标（tooltip 给出缺失的包），
            // 避免"已启用却没效果"无从排查。
            const stateColumn = {
                field: 'state',
                title: '安装状态',
                searchList: {
                    not_installed: '未安装',
                    installed: '已安装·未启用',
                    enabled: '已启用',
                    // 数据与状态不一致：库里有残留表却无安装状态，或状态说装过而表不在。
                    // 这类插件既不能装（撞 1050 表已存在）也不该启用（表不可用），
                    // 只能走「重装」把两头对齐。
                    inconsistent: '数据残留·需修复',
                },
                custom: {
                    not_installed: 'gray',
                    installed: 'warning',
                    enabled: 'success',
                    inconsistent: 'danger',
                },
                width: 130,
            };

            stateColumn.formatter = function (value, row, index) {
                if (row && row.blocked) {
                    const reason = String(row.block_reason || '依赖的库包未安装，该插件不会被加载')
                        .replace(/&/g, '&amp;')
                        .replace(/"/g, '&quot;')
                        .replace(/</g, '&lt;');

                    return '<span class="badge text-bg-warning" data-bs-toggle="tooltip" '
                        + 'data-bs-placement="top" title="' + reason + '">依赖缺失·未加载</span>';
                }

                return window.EnhancedTable.FORMATTERS.normal.call(stateColumn, null, value, row, index);
            };

            // 框架兼容列：三态（compatible / incompatible / unknown）。
            // unknown = 作者未声明 compatible_with —— 存量插件都在这档，**不能标红**，
            // 否则会把「没声明」误读成「不兼容」，引发无谓的升级/卸载。
            const compatColumn = {
                field: 'compat_status',
                title: '框架兼容',
                width: 110,
                formatter: function (value, row) {
                    const raw = String((row && row.compat_note) || '');
                    const note = raw
                        .replace(/&/g, '&amp;')
                        .replace(/"/g, '&quot;')
                        .replace(/</g, '&lt;');

                    // 实测优先：有 CI 结果时不再用「作者声明」冒充兼容结论。
                    // 无 verified_status（本地已装插件）时回落到声明徽章。
                    const verified = row && row.verified_status;

                    if (verified === 'verified') {
                        const ok = String(row.verified_ok || '-')
                            .replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
                        const at = String(row.verified_at || '')
                            .replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
                        const tip = '实测通过：' + ok + (at !== '' ? '；最近：' + at : '');

                        return '<span class="badge text-bg-success" data-bs-toggle="tooltip" '
                            + 'title="' + tip + '">已验证</span>';
                    }

                    if (verified === 'failed') {
                        const fail = String(row.verified_fail || '-')
                            .replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

                        return '<span class="badge text-bg-danger" data-bs-toggle="tooltip" '
                            + 'title="实测失败：' + fail + '">验证失败</span>';
                    }

                    if (value === 'compatible') {
                        return '<span class="badge text-bg-success" data-bs-toggle="tooltip" '
                            + 'title="声明范围：' + note + '">兼容</span>';
                    }

                    if (value === 'incompatible') {
                        return '<span class="badge text-bg-danger" data-bs-toggle="tooltip" '
                            + 'title="声明范围：' + note + '（当前框架不满足）">不兼容</span>';
                    }

                    return '<span class="badge text-bg-secondary" data-bs-toggle="tooltip" '
                        + 'title="作者未声明 compatible_with，安装不做兼容拦截">未声明</span>';
                },
            };

            // 初始化表格
            const table = new Table({
                idTable: 'table',
                // 用 ident（插件目录名）作为主键：name 是 manifest 的 title（可能是中文），
                // 后端生命周期操作按插件标识校验，传 name 会被拒绝
                pk: 'ident',
                url: '/admin/plugin/getList',
                extend: {
                    edit_url: '/admin/plugin/edit',
                    del_url: '/admin/plugin/uninstall',
                    multi_url: '/admin/plugin/multi'
                },
                toolbarBtn:[],
                columns: [{
                    field: 'index_url',
                    title: '前台',
                    formatter: 'link',
                    text: ' ',
                    alt: '点击打开插件前台',
                    underline: false,
                    icon: 'bi bi-house-heart-fill',
                    width: 60
                }, {
                    field: 'name',
                    title: '插件名称',
                    formatter: 'normal',
                    width: 200
                }, {
                    field: 'description',
                    title: '插件描述',
                    formatter: 'normal',
                }, {
                    field: 'author',
                    title: '作者',
                    formatter: 'normal',
                    width: 120
                }, {
                    field: 'version',
                    title: '版本号',
                    formatter: 'normal',
                    width: 100
                }, compatColumn, stateColumn, {
                    field: 'status',
                    title: '启用',
                    formatter: 'toggle',
                    yes: 1,
                    no: 0,
                    url: '/admin/plugin/toggle',
                    // 未安装的插件禁用开关：建库属于"安装"动作，
                    // 开关只翻转 enabled 状态位，不允许隐式建表；
                    // 硬依赖缺失（blocked）时启用也毫无效果（initServiceProvider 会跳过），一并禁用
                    disable: (value, row) => !row.installed || !!row.blocked,
                    width: 80
                }, {
                    field: 'operate',
                    title: '操作',
                    buttons: [{
                        text: '配置',
                        extend: 'data-bs-toggle="tooltip" title="配置"',
                        icon: 'bi bi-gear-fill',
                        url: '/admin/plugin/config',
                        classname: 'btn-secondary',
                        event: 'config',
                        data(row) {
                            return {'plugin-ident': row.ident};
                        },
                        hidden(value, row, button){
                            return !(row.actions || []).includes('config');
                        }
                    },{
                        text: '升级',
                        extend: 'data-bs-toggle="tooltip" title="升级"',
                        icon: 'bi bi-cloud-arrow-down-fill',
                        url: '/admin/plugin/upgrade',
                        classname: 'btn-primary',
                        event: 'upgrade',
                        data(row, index){
                            return {version: 'last', 'plugin-ident': row.ident};
                        },
                        dropdown: 'versions',
                        hidden(value, row, button){
                            return !(row.actions || []).includes('upgrade');
                        }
                    },{
                        text: '安装',
                        extend: 'data-bs-toggle="tooltip" title="安装"',
                        icon: 'bi bi-cloud-arrow-down-fill',
                        url: '/admin/plugin/install',
                        classname: 'btn-primary',
                        event: 'install',
                        data(row, index){
                            return {version: 'last', 'plugin-ident': row.ident};
                        },
                        dropdown: 'versions',
                        hidden(value, row, button){
                            return !(row.actions || []).includes('install');
                        }
                    }, {
                        // 评价：只对已安装插件展示（未安装没有使用证据，必然被资格判定拒绝）
                        text: '评价',
                        extend: 'data-bs-toggle="tooltip" title="评价该插件（需访问令牌：market:review）"',
                        icon: 'bi bi-star',
                        url: '/admin/plugin/review',
                        classname: 'btn-secondary',
                        event: 'review',
                        data(row) {
                            return {'plugin-ident': row.ident};
                        },
                        hidden(value, row) {
                            return !row.installed;
                        }
                    },                    {
                        text: '卸载',
                        extend: 'data-bs-toggle="tooltip" title="卸载"',
                        icon: 'bi bi-trash3',
                        url: '/admin/plugin/uninstall',
                        classname: 'btn-danger',
                        event: 'uninstall',
                        data(row) {
                            return {'plugin-ident': row.ident};
                        },
                        hidden(value, row, button){
                            return !(row.actions || []).includes('uninstall');
                        }
                    },                    {
                        // 安装状态冲突时的唯一出路：仅修复状态 / 清库重装
                        text: '重装',
                        extend: 'data-bs-toggle="tooltip" title="安装状态冲突，点此修复"',
                        icon: 'bi bi-arrow-repeat',
                        url: '/admin/plugin/reinstall',
                        classname: 'btn-warning',
                        event: 'reinstall',
                        data(row){
                            return {'plugin-ident': row.ident, 'mode': 'repair'};
                        },
                        hidden(value, row, button){
                            return !(row.actions || []).includes('reinstall');
                        }
                    }],
                    formatter: 'operate',
                    width: 'auto'
                }]
            });

            /**
             * 只刷新单行（安装 / 卸载 / 升级 / 重装成功后）。
             *
             * 不再整表 refresh：整表重取会让列表重排、滚动复位，运营"装一个、找一次"，
             * 连续安装多个插件时体验极差。这里按 ident 重取该行数据并原地 updateRow，
             * 行的操作按钮（安装/卸载/配置/重装…）、安装状态徽标与启用开关一并更新。
             *
             * 取不到单行（插件目录已删除等）时回落到整表刷新，保证状态最终一致。
             */
            function refreshRow(ident, fallback) {
                const fallbackRefresh = () => {
                    if (typeof fallback === 'function') fallback();
                    else table.refresh();
                };

                if (!ident) return fallbackRefresh();

                $.ajax({
                    url: '/admin/plugin/getList',
                    type: 'GET',
                    data: { row_ident: ident },
                    dataType: 'json',
                    success(res) {
                        const fresh = (res && res.code === OK_CODE && res.data
                            && res.data.list && res.data.list[0]) || null;
                        if (!fresh) return fallbackRefresh();

                        const jq = table.getTable();
                        const data = jq.bootstrapTable('getData') || [];
                        const index = data.findIndex((r) => r && r.ident === ident);
                        if (index < 0) return fallbackRefresh();

                        // 合并而非整行替换：远程市场列表特有的展示字段保持原值
                        // （如分类），避免被本地 manifest 数据覆盖
                        const original = data[index];
                        const row = Object.assign({}, original, fresh);
                        if (original.category !== undefined) row.category = original.category;

                        jq.bootstrapTable('updateRow', { index: index, row: row });
                        rowIndex[ident] = row;
                    },
                    error() {
                        fallbackRefresh();
                    },
                });
            }

            /**
             * 生命周期操作（安装/卸载/升级/重装）成功后的统一收尾：
             * 局部刷新该行 + 通知顶部框架刷新启动台入口。
             */
            function afterLifecycleChange(ident, fallback) {
                refreshRow(ident, fallback);
                notifyLauncherReload();
            }

            // 启用/禁用成功后联动刷新「安装状态」徽标（已启用 ⇄ 已安装·未启用）。
            // EnhancedTable 仅在请求成功时派发该事件；业务失败会走 catch 恢复开关，
            // 故这里无需处理失败分支。只替换该单元格（reinit:false），不重绘整表。
            table.getTable().on('ws:table:toggle-success', function(e, field, value, row, index) {
                if (field !== 'status' || !row) return;

                row.state = Number(value) == 1 ? 'enabled' : 'installed';
                rowIndex[row.ident] = row;

                try {
                    table.getTable().bootstrapTable('updateCell', {
                        index: index,
                        field: 'state',
                        value: row.state,
                        reinit: false,
                    });
                } catch (err) {
                    console.warn('[plugin] 安装状态徽标联动失败', err);
                }
            });

            // 行内安装插件（安装 = 建表 + 灌初始数据 + 框架集成，需二次确认）
            table.getTable().on('click', '[data-event="install"]', function(e) {
                e.preventDefault();
                let $btn = $(this);
                let url = $btn.data('url');
                let version = $btn.data('version');
                let pluginIdent = $btn.data('pluginIdent');
                let mainBtn = $btn.hasClass('dropdown-item') ? $btn.closest('.btn-group').find('button:first') : this;

                // 安装状态冲突（库里有残留表但状态说没装）时，"安装"必然撞 1050。
                // 直接改走冲突弹窗，避免用户点一次、看一次无解的报错。
                let row = rowIndex[pluginIdent];
                if (row && row.state === 'inconsistent') {
                    showConflictDialog(row, () => afterLifecycleChange(pluginIdent));
                    return;
                }

                dialog.confirm(
                    '安装将创建该插件所需的数据表并写入初始数据，确定安装吗？',
                    {icon: 'primary'}
                ).then((ok) => {
                    if (!ok) return;
                    let html = $(mainBtn).html();
                    $(mainBtn).text('安装中...').prop('disabled', true);
                    $.ajax({
                        url: url,
                        type: 'POST',
                        data: {
                            plugin: pluginIdent,
                            version: version,
                        },
                        dataType: 'json',
                        success(data){
                            if(data.code === OK_CODE) {
                                layer.top().toast({content: '安装成功', type: 'success'});
                                afterLifecycleChange(pluginIdent);
                            } else {
                                layer.top().toast({content: '安装失败:' + data.msg, type: 'error'});
                            }
                            $(mainBtn).html(html).prop('disabled', false);
                        },
                        error(){
                            $(mainBtn).html(html).prop('disabled', false);
                            layer.top().toast({content: '安装失败: 请求错误', type: 'error'});
                        }
                    });
                });
            });

            // 行内升级插件
            table.getTable().on('click', 'a[data-event="upgrade"]', function(e) {
                e.preventDefault();
                let url = $(this).data('url');
                let version = $(this).data('version') || 'last';
                let pluginIdent = $(this).data('pluginIdent') || ($(this).closest('.btn-group').length ? $(this).closest('.btn-group').find('button:first').data('pluginIdent') : '');
                let mainBtn = $(this).hasClass('dropdown-item') ? $(this).closest('.btn-group').find('button:first') : this;
                let html = $(mainBtn).html();
                $(mainBtn).text('升级中...').prop('disabled', true);
                $.ajax({
                    url: url,
                    type: 'POST',
                    data: {
                        name: pluginIdent,
                        version: version,
                    },
                    dataType: 'json',
                    success(data){
                        if(data.code === OK_CODE) {
                            layer.top().toast({content: '安装成功', type: 'success'});
                            afterLifecycleChange(pluginIdent, () => table.refresh());
                        } else {
                            layer.top().toast({content: '安装失败:' + data.msg, type: 'error'});
                        }
                        $(mainBtn).html(html).prop('disabled', false);
                    },
                    error(){
                        $(mainBtn).html(html).prop('disabled', false);
                        layer.top().toast({content: '安装失败: 请求错误', type: 'error'});
                    }
                });
            });

            // 行内卸载插件（卸载 = 回滚迁移删表 + 清菜单权限 + 删静态资源，需二次确认）
            table.getTable().on('click', 'a[data-event="uninstall"]', function(e) {
                e.preventDefault();
                let $btn = $(this);
                let url = $btn.data('url');
                let pluginIdent = $btn.data('pluginIdent');

                dialog.confirm(
                    '卸载将删除该插件的数据表、菜单权限与静态资源，且不可恢复，确定卸载吗？',
                    {icon: 'danger'}
                ).then((ok) => {
                    if (!ok) return;
                    let html = $btn.html();
                    $btn.text('卸载中...').prop('disabled', true);
                    let that = $btn[0];
                    $.ajax({
                        url: url,
                        type: 'POST',
                        data: { plugin: pluginIdent },
                        success(data){
                            if(data.code === OK_CODE) {
                                layer.top().toast({content: '卸载成功', type: 'success'});
                                afterLifecycleChange(pluginIdent);
                            } else {
                                layer.top().toast({content: '卸载失败:' + data.msg, type: 'error'});
                            }
                            $(that).html(html).prop('disabled', false);
                        },
                        error(){
                            $(that).html(html).prop('disabled', false);
                            layer.top().toast({content: '卸载失败: 请求错误', type: 'error'});
                        }
                    });
                });
            });

            // 行内重装（安装状态冲突修复）：弹窗里再选"仅修复状态 / 清库重装"
            table.getTable().on('click', 'a[data-event="reinstall"]', function(e) {
                e.preventDefault();

                let pluginIdent = $(this).data('pluginIdent');
                let row = rowIndex[pluginIdent];

                if (!row) {
                    layer.top().toast({ content: '未获取到该插件的自检信息，请刷新列表后重试', type: 'error' });
                    return;
                }

                showConflictDialog(row, () => afterLifecycleChange(pluginIdent, () => table.refresh()));
            });

            // 行内配置按钮
            // URL 形态与「插件配置」菜单保持一致：/admin/plugin/configIndex/name/{ident}
            // （path 参数形式 —— 请求路由与菜单派生的权限节点 route 同构，非超管才不会被 RBAC 拦掉；
            //   历史 query 形式 /admin/plugin/configIndex?name=xxx 因权限 route 带 query 而恒 403）
            //
            // `?layer=1` 只是打开方式标记（RBAC 比对的是 pathinfo，query 归一后不影响命中）：
            // 页面据此隐藏页内页头，把标题让给弹层标题栏；菜单/收藏直开不带该参数 → 保留页头。
            table.getTable().on('click', 'a[data-event="config"]', function(e) {
                e.preventDefault();
                var pluginName = $(this).data('pluginIdent');
                // 标题栏：先用行数据拼「插件配置 - 插件名」（iframe 加载前就可见），
                // iframe 加载完成后由 configLayerTitle() 补上 manifest 图标
                var row = rowIndex[pluginName];
                var fallbackTitle = '插件配置' + (row && row.name ? ' - ' + row.name : '');
                var url = '/admin/plugin/configIndex/name/' + encodeURIComponent(pluginName) + '?layer=1';
                dialog.iframe(url, {title: fallbackTitle, area: ['80%', '80%'], btn: ['保存配置', '关闭'],
                    iframeTitle: function(iframeTitle, index, layero){
                        return configLayerTitle(layero) || fallbackTitle;
                    },
                    yes: function(index, layero){
                        // 插件页运行在标签页 iframe 中，弹层在父窗口：
                        // 必须用 getChildFrame（在弹层所在窗口查找），
                        // 否则 document.getElementById 查不到父文档里的弹层 iframe。
                        var $form = dialog.getChildFrame('form', index);
                        if (!$form || !$form.length) {
                            layer.toast({content: '未找到配置表单，请刷新后重试', type: 'danger'});
                            return false;
                        }

                        var formData = $form.serialize();
                        $.ajax({
                            url: '/admin/plugin/config',
                            type: 'POST',
                            data: formData,
                            dataType: 'json',
                            success: function(res) {
                                if (res.code == 0) {
                                    layer.toast({content: '配置保存成功', type: 'success'});
                                    layer.close(index);
                                } else {
                                    layer.toast({content: res.msg || '保存失败', type: 'danger'});
                                }
                            },
                            error: function() {
                                layer.toast({content: '网络错误', type: 'danger'});
                            }
                        });
                        return false;
                    }
                });
            });
            
            // 行内评价：后台 admin 会话 → 服务端代理 → 市场会员评价 API（访问令牌）
            table.getTable().on('click', 'a[data-event="review"]', function(e) {
                e.preventDefault();
                var ident = $(this).data('pluginIdent');
                var row = rowIndex[ident] || {};
                openReviewDialog(ident, row.version || '', row.id || 0);
            });

            //***************  列表相关  **************/

            // 列表加载完成后，按本次响应重建分类选项卡（与「全部」并列）。
            //
            // 支持两种模式共用同一套分类 tab：
            //   - 「全部」模式：分类来自服务器端远程插件市场的 category（数字 catid）
            //   - 「本地插件」模式：分类来自本地插件 manifest 的 category 字段（分类名）
            // 切换模式后响应返回不同的 category，这里整体重建并恢复当前激活分类；
            // 若当前分类在新模式下不存在（例如本地无该分类），自动回落到「全部」。
            table.on('load-success', function(data){
                if(!data || data.code !== OK_CODE) return;

                // 市场在线列表需要访问令牌：由服务端返回 auth_action / reason / message 决定 UI。
                // auth_action !== 'none'（缺失/无效/过期/吊销/scope 不足）→ 弹令牌输入框；
                // auth_action === 'none'（如会员冻结）→ 只提示，不引导更换令牌。
                if(data.data && data.data.auth_required){
                    const message = data.data.message || data.msg || '市场需要访问令牌后才能查看';
                    layer.toast({content: message, type: 'warning'});
                    if (data.data.auth_action !== 'none') {
                        openTokenModal(message);
                    }
                    return;
                }

                // 重建行索引：重装弹窗需要整行自检信息（含残留表清单）
                Object.keys(rowIndex).forEach((k) => delete rowIndex[k]);
                ((data.data && data.data.list) || []).forEach((row) => {
                    if (row && row.ident) rowIndex[row.ident] = row;
                });

                let category = (data?.data && data.data.category) || [];
                let catid = currentCatid;

                // 重建：保留首个「全部」tab，其余移除后按本次响应追加
                $('#category li:not(:first)').remove();
                if(category.length > 0){
                    $('#category').append(category.map(item =>
                        `<li class="nav-item"><a class="nav-link" data-bs-toggle="tab" data-catid="${item.id}" href="#">${item.name}</a></li>`
                    ).join(''));
                }

                // 恢复激活态；当前分类在本次响应中不存在时回落到「全部」
                let $active = $('#category a[data-catid="' + catid + '"]');
                if($active.length === 0){
                    catid = 0;
                    $active = $('#category a[data-catid="0"]');
                }
                $('#category .nav-link').removeClass('active');
                $active.addClass('active');
                currentCatid = catid;
            });

            // 切换插件类型（全部 / 本地插件），保持当前分类
            $('input[name="soft_type"]').on('change', function(event) {
                event.preventDefault();
                table.replaceUrl('/admin/plugin/getList?catid=' + currentCatid + '&type=' + $(this).val());
            });

            // 切换插件分类（两种模式下共用）
            $('#category').on('click', 'a[data-bs-toggle="tab"]', function(event) {
                event.preventDefault();
                currentCatid = $(this).data('catid') || 0;
                table.replaceUrl('/admin/plugin/getList?catid=' + currentCatid + '&type=' + $('input[name="soft_type"]:checked').val());
            });

            // 本地安装插件
            const validExtensions = ['.zip'];
            $('#local_install_file').attr('accept', validExtensions.join(','));
            $('#local_install').on('click', function(event) {
                event.preventDefault();
                $('#local_install_file').val('');
                $('#local_install_file').click();
            });

            // 监听本地安装文件选择
            $('#local_install_file').on('change', function(event) {
                event.preventDefault();
                let file = $(this)[0].files[0];
                if(!file) {
                    return layer.top().toast({content:'请选择插件文件', type:'error'});
                }
                const fileName = file.name.toLowerCase();
                const isValid = validExtensions.some(ext => fileName.endsWith(ext));
                if(!isValid) {
                    return layer.top().toast({content:'请选择ZIP格式压缩包文件', type:'error'});
                }
                // 上传文件
                let formData = new FormData();
                formData.append('file', file);
                $.ajax({
                    url: '/admin/plugin/localInstall',
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success(data) {
                        if(data.code === OK_CODE) {
                            layer.top().toast({content:'安装成功', type:'success'});
                            // 本地安装返回的 ident 用于定位并局部刷新该行；
                            // 取不到时回落到整表刷新（本地插件模式下列表本就很短）
                            const ident = (data.data && data.data.ident) || '';
                            afterLifecycleChange(ident, () => table.replaceUrl(table.url));
                        } else {
                            layer.top().toast({content:data.msg || '安装失败', type:'error'});
                        }
                    }
                });
            });

            /***** 市场访问令牌相关 *****/
            initTokenModal();
        },
    };

export default Controller;
