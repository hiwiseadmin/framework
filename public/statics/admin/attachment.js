/**
 * attachment.js — ESM 模块（已从 AMD 迁移）
 */
import TrashController from './attachment_trash.js';

const $ = window.jQuery;
const Layer = window.parent.Layer || window.Layer;

/** HTML 转义（拼接弹窗/列表 HTML 用） */
function esc(value) {
    return String(value == null ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function toast(message, type = 'success') {
    const ui = window.Wise && window.Wise.ui;
    if (ui && ui.toast) {
        const method = type === 'danger' ? 'error' : type;
        if (typeof ui.toast[method] === 'function') {
            ui.toast[method](message);
            return;
        }
        if (typeof ui.toast.show === 'function') {
            ui.toast.show(message, method);
            return;
        }
    }
    if (Layer && typeof Layer.toast === 'function') {
        Layer.toast({ content: message, type: type === 'success' ? 'success' : (type === 'warning' ? 'warning' : 'danger') });
    }
}

function toastSuccess(message) { toast(message, 'success'); }
function toastError(message) { toast(message, 'danger'); }
function toastWarning(message) { toast(message, 'warning'); }

/** 统一确认框：返回 Promise<boolean>，自动兼容 iframe 顶层弹层 */
function confirmDialog(message, title = '确认操作') {
    const dialog = window.Wise && window.Wise.ui && window.Wise.ui.dialog;
    if (dialog && typeof dialog.confirm === 'function') {
        return dialog.confirm(message, { title });
    }
    return new Promise((resolve) => {
        if (Layer && typeof Layer.confirm === 'function') {
            Layer.confirm(message, { title }, () => { resolve(true); return true; }, () => { resolve(false); return true; });
        } else {
            resolve(window.confirm(message));
        }
    });
}

async function copyText(text) {
    const ui = window.Wise && window.Wise.ui;
    if (ui && ui.clipboard && typeof ui.clipboard.copy === 'function') {
        try {
            return await ui.clipboard.copy(text);
        } catch (e) {
            // 降级到原生 API
        }
    }
    try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(text);
            return true;
        }
    } catch (e) {
        // 继续降级
    }
    try {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.style.position = 'fixed';
        textarea.style.opacity = '0';
        document.body.appendChild(textarea);
        textarea.select();
        const ok = document.execCommand('copy');
        document.body.removeChild(textarea);
        return ok;
    } catch (e) {
        return false;
    }
}

function absoluteUrl(rawUrl) {
    const url = String(rawUrl || '');
    if (!url) return '';
    if (/^https?:\/\//i.test(url)) return url;
    if (url.startsWith('//')) return window.location.protocol + url;
    return window.location.origin + (url.startsWith('/') ? url : '/' + url);
}

function parseDownloadName(disposition, fallback) {
    const cd = String(disposition || '');
    const utf8 = /filename\*\s*=\s*UTF-8''([^;]+)/i.exec(cd);
    const plain = /filename\s*=\s*"?([^";]+)"?/i.exec(cd);
    const raw = (utf8 && utf8[1]) || (plain && plain[1]) || '';
    if (!raw) return fallback || 'download';
    try {
        return decodeURIComponent(raw.trim());
    } catch (e) {
        return raw.trim() || fallback || 'download';
    }
}

function triggerBlobDownload(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename || 'download';
    a.style.display = 'none';
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1500);
}

function getCsrfToken() {
    if (window.Framework && window.Framework.api && typeof window.Framework.api.getCsrfToken === 'function') {
        const token = window.Framework.api.getCsrfToken();
        if (token) return token;
    }
    const match = document.cookie.match(/(?:^|;\s*)csrf_token=([^;]+)/);
    if (match) {
        try {
            return decodeURIComponent(match[1]);
        } catch (e) {
            return match[1];
        }
    }
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta && meta.getAttribute('content')) return meta.getAttribute('content');
    if (typeof window.csrfToken !== 'undefined' && window.csrfToken) return window.csrfToken;
    return '';
}

function downloadViaDirectLink(url) {
    const a = document.createElement('a');
    a.href = url;
    a.style.display = 'none';
    document.body.appendChild(a);
    a.click();
    a.remove();
}

function getFileIconClass(ext) {
    const iconMap = {
        'jpg': 'bi-filetype-jpg',
        'jpeg': 'bi-filetype-jpg',
        'png': 'bi-filetype-png',
        'gif': 'bi-filetype-gif',
        'bmp': 'bi-filetype-bmp',
        'pdf': 'bi-file-earmark-pdf',
        'doc': 'bi-file-earmark-word',
        'docx': 'bi-file-earmark-word',
        'xls': 'bi-file-earmark-excel',
        'xlsx': 'bi-file-earmark-excel',
        'ppt': 'bi-file-earmark-ppt',
        'pptx': 'bi-file-earmark-ppt',
        'zip': 'bi-file-earmark-zip',
        'rar': 'bi-file-earmark-zip',
        '7z': 'bi-file-earmark-zip',
        'txt': 'bi-file-earmark-text',
        'mp3': 'bi-file-earmark-music',
        'mp4': 'bi-file-earmark-play',
        'avi': 'bi-file-earmark-play',
        'mov': 'bi-file-earmark-play'
    };
    return iconMap[String(ext || '').toLowerCase()] || 'bi-file-earmark';
}

function formatFileSize(bytes) {
    const size = Number(bytes) || 0;
    if (size === 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(size) / Math.log(k));
    return parseFloat((size / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
}

function buildPreviewHtml(attachment) {
    const url = esc(absoluteUrl(attachment.url));
    const mime = String(attachment.mime_type || '').toLowerCase();
    const ext = String(attachment.ext || '').toLowerCase();
    let body = '';

    if (attachment.is_image == 1 || mime.indexOf('image/') === 0) {
        body = `<div class="text-center"><img src="${url}" alt="${esc(attachment.name)}" style="max-width:100%;max-height:52vh;object-fit:contain;border-radius:6px;"></div>`;
    } else if (mime.indexOf('video/') === 0) {
        body = `<div class="text-center"><video controls autoplay playsinline style="max-width:100%;max-height:52vh;"><source src="${url}" type="${esc(attachment.mime_type || 'video/mp4')}"></video></div>`;
    } else if (mime.indexOf('audio/') === 0) {
        body = `<div class="py-4"><audio controls style="width:100%;"><source src="${url}" type="${esc(attachment.mime_type || 'audio/mpeg')}"></audio></div>`;
    } else if (mime === 'application/pdf' || ext === 'pdf') {
        body = `<iframe src="${url}" title="${esc(attachment.name)}" style="width:100%;height:52vh;border:0;background:#fff;border-radius:6px;"></iframe>`;
    } else {
        body = `<div class="text-center py-5"><i class="bi ${getFileIconClass(ext)} display-1 text-muted"></i><p class="text-muted mt-3 mb-0">该文件类型暂不支持在线预览，请下载后查看</p></div>`;
    }

    const metaRows = [
        ['文件名', attachment.name],
        ['大小', attachment.human_size || formatFileSize(attachment.size)],
        ['类型', attachment.mime_type || '-'],
        ['上传时间', attachment.upload_time || '-']
    ];
    const metaHtml = metaRows.map(([label, value]) => (
        `<div class="col-sm-6 mb-1"><span class="text-muted">${esc(label)}：</span><span class="text-break">${esc(value)}</span></div>`
    )).join('');

    return `
        <div class="attachment-preview-dialog">
            ${body}
            <div class="row small mt-3 pt-3 border-top">${metaHtml}</div>
        </div>
    `;
}

function viewAttachment(attachment) {
    const dialog = window.Wise && window.Wise.ui && window.Wise.ui.dialog;
    if (!dialog || typeof dialog.open !== 'function') {
        toastError('弹窗组件未加载，请刷新页面后重试');
        return;
    }

    dialog.open(buildPreviewHtml(attachment), attachment.name || '附件预览', {
        area: ['860px', '640px'],
        shadeClose: true,
        btn: ['下载', '关闭'],
        yes: () => {
            downloadAttachment(attachment);
            return false;
        }
    });
}

async function downloadAttachment(attachment) {
    if (!attachment) return;
    const url = `/admin/attachment/download?id=${encodeURIComponent(attachment.id)}`;
    try {
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const contentType = (res.headers.get('content-type') || '').toLowerCase();
        if (!res.ok) {
            throw new Error(`下载失败（HTTP ${res.status}）`);
        }
        if (contentType.includes('application/json')) {
            const json = await res.json().catch(() => null);
            throw new Error((json && json.msg) || '下载失败');
        }
        const blob = await res.blob();
        const filename = parseDownloadName(res.headers.get('content-disposition'), attachment.name);
        triggerBlobDownload(blob, filename);
        toastSuccess('开始下载');
    } catch (e) {
        // 仅云存储（302 到跨域临时 URL）可能被 CORS 拦截，降级为直接链接下载；
        // 本地存储失败（含网络异常）走 toast，避免把页面导航成 JSON 响应。
        if (e instanceof TypeError && attachment.storage && attachment.storage !== 'local') {
            downloadViaDirectLink(url);
            return;
        }
        toastError(e.message || '下载失败');
    }
}

const Controller = {
        index(){
            
            var selectedAttachments = new Set();
            var attachmentMap = new Map();

// 分类扁平列表（供 Wise.ui.dialog.picker 使用；由 renderCategories() 填充）
var categoryOptions = [{ value: '0', label: '未分类' }];
            var currentPage = 1;
            var pageSize = 12;
            var currentCategory = 0;
            var currentKeyword = '';
            var uploadQueue = [];
            var isUploading = false;
            var clipboardIndicator = null;
 
            function init() {
                initAttachmentSelection();
                initEvents();
                loadCategories();
                loadAttachments();
                initClipboardPaste();
            }
            
            function initEvents() {
                // 筛选事件
                $('#categoryFilter').on('change', () => {
                    currentCategory = $('#categoryFilter').val();
                    currentPage = 1;
                    loadAttachments();
                });
                
                $('#keywordFilter').on('keypress', (e) => {
                    if (e.which == 13) {
                        currentKeyword = $('#keywordFilter').val();
                        currentPage = 1;
                        loadAttachments();
                    }
                });
                
                $('#searchBtn').on('click', () => {
                    currentKeyword = $('#keywordFilter').val();
                    currentPage = 1;
                    loadAttachments();
                });
                
                // 批量操作事件
                $('#batchDeleteBtn').on('click', () => {
                    batchDelete();
                });
                
                $('#batchDownloadBtn').on('click', () => {
                    batchDownload();
                });
                
                $('#batchMoveBtn').on('click', () => {
                    showMoveCategoryModal();
                });
                
                $('#clearSelectionBtn').on('click', () => {
                    clearSelection();
                });
                
                // 上传相关事件
                $('#selectFilesBtn').on('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    $('#fileInput').val('');
                    $('#fileInput').click();
                });
                
                $('#fileInput').on('change', (e) => {
                    addFilesToQueue(e.target.files);
                });
                
                $('#startUploadBtn').on('click', () => {
                    startUpload();
                });
                
                // 移动分类：确认按钮已由 dialog.picker 的「确定」取代，无需再绑

                $('input[name="viewMode"]').on('change', () => {
                    const viewMode = $('input[name="viewMode"]:checked').val();
                    if (viewMode == 'gridView') {
                        $('#attachmentList').removeClass('list-view').addClass('grid-view');
                    } else {
                        $('#attachmentList').removeClass('grid-view').addClass('list-view');
                    }
                });
                $('#attachmentList').addClass('grid-view');
                // 拖拽上传
                initDragAndDrop();
            }
            
            function initDragAndDrop() {
                const dropzone = $('#uploadDropzone')[0];
                
                dropzone.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    $('#fileInput').val('');
                    $('#fileInput').click();
                });

                dropzone.addEventListener('dragover', (e) => {
                    e.preventDefault();
                    $('#uploadDropzone').addClass('dragover');
                });
                
                dropzone.addEventListener('dragleave', (e) => {
                    e.preventDefault();
                    $('#uploadDropzone').removeClass('dragover');
                });
                
                dropzone.addEventListener('drop', (e) => {
                    e.preventDefault();
                    $('#uploadDropzone').removeClass('dragover');
                    
                    const files = e.dataTransfer.files;
                    addFilesToQueue(files);
                });
            }

            // 剪贴板粘贴上传：支持 Ctrl+V 粘贴截图/复制的文件
            function initClipboardPaste() {
                document.addEventListener('paste', (e) => {
                    const files = getClipboardFiles(e.clipboardData);
                    if (!files.length) {
                        return; // 纯文本粘贴交给输入框默认行为
                    }

                    e.preventDefault();
                    openUploadModal();
                    addFilesToQueue(files);
                    Layer.toast({content: `已从剪贴板添加 ${files.length} 个文件`, type: 'success'});
                });
            }

            function getClipboardFiles(clipboardData) {
                const files = [];
                if (!clipboardData) {
                    return files;
                }

                if (clipboardData.items && clipboardData.items.length) {
                    for (let i = 0; i < clipboardData.items.length; i++) {
                        const item = clipboardData.items[i];
                        if (item.kind === 'file') {
                            const file = item.getAsFile();
                            if (file) {
                                files.push(file);
                            }
                        }
                    }
                }

                if (!files.length && clipboardData.files && clipboardData.files.length) {
                    for (let i = 0; i < clipboardData.files.length; i++) {
                        files.push(clipboardData.files[i]);
                    }
                }

                return normalizeClipboardFiles(files);
            }

            function normalizeClipboardFiles(files) {
                const now = new Date();
                const pad = (n) => String(n).padStart(2, '0');
                const stamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}_${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;

                return files.map((file, index) => {
                    let name = (file.name || '').trim();
                    const mimeExt = ((file.type || '').split('/')[1] || 'png').replace('jpeg', 'jpg');
                    // 浏览器剪贴板截图通常叫 image.png 或没有文件名，统一生成可读名称
                    if (!name || /^image(\.\w+)?$/i.test(name)) {
                        name = `clipboard_${stamp}_${index + 1}.${mimeExt}`;
                    }

                    if (name === file.name) {
                        return file;
                    }

                    try {
                        return new File([file], name, {
                            type: file.type || 'application/octet-stream',
                            lastModified: file.lastModified || Date.now()
                        });
                    } catch (err) {
                        return file;
                    }
                });
            }

            function openUploadModal() {
                const modalEl = document.getElementById('uploadModal');
                if (!modalEl) {
                    return;
                }

                if (window.bootstrap && window.bootstrap.Modal) {
                    window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
                } else if ($.fn.modal) {
                    $(modalEl).modal('show');
                }
            }
            
            // 加载分类列表
            function loadCategories() {
                $.get('/admin/attachment/categories', (result) => {
                    if (result.code == 0) {
                        renderCategories(result.data);
                    }
                });
            }
            
            function renderCategories(categories) {
                const $categoryFilter = $('#categoryFilter');

                // 清空现有选项（保留第一个选项）
                $categoryFilter.find('option:not(:first)').remove();

                // 移动分类已改为 dialog.picker，这里同时维护一份扁平选项
                const flat = [{ value: '0', label: '未分类' }];

                const renderOptions = (items, level = 0) => {
                    items.forEach(item => {
                        const prefix = '&nbsp;'.repeat(level * 4);
                        $categoryFilter.append(`<option value="${item.id}">${prefix}${item.name}</option>`);
                        flat.push({ value: String(item.id), label: '　'.repeat(level) + item.name });

                        if (item.children && item.children.length > 0) {
                            renderOptions(item.children, level + 1);
                        }
                    });
                };

                renderOptions(categories);
                categoryOptions = flat;
            }
            
            // 加载附件列表
            function loadAttachments() {
                const params = {
                    page: currentPage,
                    limit: pageSize,
                    category_id: currentCategory,
                    keyword: currentKeyword
                };
                
                $.get('/admin/attachment/getList', params, (result) => {
                    if (result.code == 0) {
                        renderAttachments(result.data);
                    } else {
                        Layer.toast({content: '加载失败: ' + result.msg, type: 'danger'});
                    }
                }).fail(() => {
                    Layer.toast({content: '网络错误，请稍后重试', type: 'danger'});
                });
            }
            
            function renderAttachments(data) {
                const $attachmentList = $('#attachmentList');
                const $paginationContainer = $('#paginationContainer');
                
                // 渲染附件卡片
                attachmentMap.clear();
                data.list && data.list.forEach(attachment => {
                    attachmentMap.set(attachment.id, attachment);
                });
                if (data.list && data.list.length > 0) {
                    let html = '';
                    data.list.forEach(attachment => {
                        html += renderAttachmentCard(attachment);
                    });
                    $attachmentList.html(html);
                } else {
                    $attachmentList.html(`
                        <div class="col-12 text-center py-5">
                            <i class="bi bi-inbox display-1 text-muted"></i>
                            <p class="mt-3 text-muted">暂无文件</p>
                        </div>
                    `);
                }
                
                // 渲染分页
                renderPagination(data);
                
                // 更新选择状态
                updateBatchToolbar();
            }
            
            function renderAttachmentCard(attachment) {
                const isImage = attachment.is_image == 1;
                const isSelected = selectedAttachments.has(attachment.id);
                const selectedClass = isSelected ? 'selected' : '';
                const fileSize = formatFileSize(attachment.size);
                const uploadTime = attachment.upload_time;
                const name = esc(attachment.name);
                const url = esc(attachment.url);
                let thumbContent = '';
                if (isImage) {
                    thumbContent = `<img src="${url}" alt="${name}" class="img-fluid">`;
                } else {
                    const iconClass = getFileIconClass(attachment.ext);
                    thumbContent = `<i class="bi ${iconClass} file-icon"></i>`;
                }
                
                return `
                    <div class="col-xl-2 col-lg-3 col-md-4 col-sm-6 mb-4">
                        <div class="card attachment-card ${selectedClass}" data-id="${attachment.id}">
                            <div class="attachment-thumb">
                                ${thumbContent}
                            </div>
                            <div class="card-body">
                                <h6 class="card-title text-truncate" title="${name}">${name}</h6>
                                <div class="card-text small text-muted">
                                    <span>${fileSize}</span>
                                    <p>${esc(uploadTime)}</p>
                                </div>
                                <div class="btn-group w-100">
                                    <button type="button" class="btn btn-sm btn-outline-primary view-btn" data-id="${attachment.id}" title="预览">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                    <a class="btn btn-sm btn-outline-info download-btn" data-id="${attachment.id}" href="/admin/attachment/download?id=${attachment.id}" title="下载">
                                        <i class="bi bi-download"></i>
                                    </a>
                                    <button type="button" class="btn btn-sm btn-outline-success copy-btn" data-id="${attachment.id}" title="复制链接">
                                        <i class="bi bi-clipboard"></i>
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-danger delete-btn" data-id="${attachment.id}" title="删除">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                `;
            }
            
            function renderPagination(data) {
                const $paginationContainer = $('#paginationContainer');
                const totalPages = data.total_page;
                
                if (totalPages <= 1) {
                    $paginationContainer.html('');
                    return;
                }
                
                let html = '<ul class="pagination justify-content-center">';
                
                // 上一页
                if (currentPage > 1) {
                    html += `<li class="page-item">
                        <a class="page-link" href="javascript:void(0)" data-page="${currentPage - 1}">上一页</a>
                    </li>`;
                }
                
                // 页码
                for (let i = 1; i <= totalPages; i++) {
                    const active = i === currentPage ? 'active' : '';
                    html += `<li class="page-item ${active}">
                        <a class="page-link" href="javascript:void(0)" data-page="${i}">${i}</a>
                    </li>`;
                }
                
                // 下一页
                if (currentPage < totalPages) {
                    html += `<li class="page-item">
                        <a class="page-link" href="javascript:void(0)" data-page="${currentPage + 1}">下一页</a>
                    </li>`;
                }
                
                html += '</ul>';
                $paginationContainer.html(html);
                
                // 绑定分页事件（先解绑，避免重复加载时叠加多个处理器）
                $paginationContainer.off('click.attachmentPage').on('click.attachmentPage', '.page-link', (e) => {
                    e.preventDefault();
                    const page = $(e.currentTarget).data('page');
                    if (page) {
                        currentPage = page;
                        loadAttachments();
                    }
                });
            }
            
            // 附件选择处理
            function initAttachmentSelection() {
                $('#attachmentList').on('click', '.attachment-card', (e) => {
                    // 防止点击按钮时触发选择
                    if ($(e.target).closest('.btn-group').length === 0) {
                        const $card = $(e.currentTarget);
                        const attachmentId = Number($card.data('id'));
                        
                        if (selectedAttachments.has(attachmentId)) {
                            selectedAttachments.delete(attachmentId);
                            $card.removeClass('selected');
                        } else {
                            selectedAttachments.add(attachmentId);
                            $card.addClass('selected');
                        }
                        
                        updateBatchToolbar();
                    }
                });
                
                // 查看/预览按钮：页内弹层预览，不打开独立新页面
                $('#attachmentList').on('click', '.view-btn', (e) => {
                    e.stopPropagation();
                    const attachmentId = Number($(e.currentTarget).closest('.view-btn').data('id'));
                    const attachment = attachmentMap.get(attachmentId);
                    if (attachment) {
                        viewAttachment(attachment);
                    } else {
                        toastError('附件不存在，请刷新后重试');
                    }
                });

                // 下载按钮
                $('#attachmentList').on('click', '.download-btn', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    const attachmentId = Number($(e.currentTarget).closest('.download-btn').data('id'));
                    const attachment = attachmentMap.get(attachmentId);
                    if (attachment) {
                        downloadAttachment(attachment);
                    } else {
                        toastError('附件不存在，请刷新后重试');
                    }
                });
                
                // 复制链接按钮
                $('#attachmentList').on('click', '.copy-btn', async (e) => {
                    e.stopPropagation();
                    const attachmentId = Number($(e.currentTarget).closest('.copy-btn').data('id'));
                    const attachment = attachmentMap.get(attachmentId);
                    if (!attachment || !attachment.url) {
                        toastError('附件链接不存在');
                        return;
                    }
                    const copied = await copyText(absoluteUrl(attachment.url));
                    if (copied) {
                        toastSuccess('链接已复制到剪贴板');
                    } else {
                        toastError('复制失败，请手动复制链接');
                    }
                });
                
                // 删除按钮
                $('#attachmentList').on('click', '.delete-btn', (e) => {
                    e.stopPropagation();
                    const attachmentId = Number($(e.currentTarget).closest('.delete-btn').data('id'));
                    deleteAttachment(attachmentId);
                });
            }
            
            // 更新批量操作工具栏
            function updateBatchToolbar() {
                $('#selectedCount').text(`已选择 ${selectedAttachments.size} 个文件`);
                if (selectedAttachments.size > 0) {
                    $('#batchToolbar button').prop('disabled', false);
                } else {
                    $('#batchToolbar button').prop('disabled', true);
                }
            }
            
            // 清空选择
            function clearSelection() {
                selectedAttachments.clear();
                $('.attachment-card').removeClass('selected');
                updateBatchToolbar();
            }
            
            // 删除单个附件
            async function deleteAttachment(attachmentId) {
                const id = Number(attachmentId);
                const attachment = attachmentMap.get(id);
                const name = attachment ? attachment.name : '该文件';
                const confirmed = await confirmDialog(`确定要删除「${name}」吗？删除后将移入回收站。`, '删除附件');
                if (!confirmed) return;

                $.post('/admin/attachment/delete', { ids: id }, (result) => {
                    if (result.code == 0) {
                        toastSuccess('已移入回收站');
                        selectedAttachments.delete(id);
                        loadAttachments();
                        updateBatchToolbar();
                    } else {
                        toastError('删除失败: ' + (result.msg || '未知错误'));
                    }
                }).fail(() => {
                    toastError('删除失败，请检查网络后重试');
                });
            }
            
            // 批量删除
            async function batchDelete() {
                if (selectedAttachments.size === 0) {
                    toastWarning('请先选择要删除的文件');
                    return;
                }

                const confirmed = await confirmDialog(`确定要删除选中的 ${selectedAttachments.size} 个文件吗？删除后将移入回收站。`, '批量删除');
                if (!confirmed) return;

                const ids = Array.from(selectedAttachments).join(',');
                $.post('/admin/attachment/delete', { ids: ids }, (result) => {
                    if (result.code == 0) {
                        toastSuccess('批量删除成功');
                        clearSelection();
                        loadAttachments();
                    } else {
                        toastError('删除失败: ' + (result.msg || '未知错误'));
                    }
                }).fail(() => {
                    toastError('删除失败，请检查网络后重试');
                });
            }
            
            // 批量下载
            async function batchDownload() {
                if (selectedAttachments.size === 0) {
                    toastWarning('请先选择要下载的文件');
                    return;
                }
                if (selectedAttachments.size > 50) {
                    toastWarning('单次最多下载 50 个文件');
                    return;
                }

                // 单个文件直接走单文件下载，避免浏览器处理跨域重定向
                if (selectedAttachments.size === 1) {
                    const [onlyId] = Array.from(selectedAttachments);
                    const attachment = attachmentMap.get(Number(onlyId));
                    if (attachment) {
                        downloadAttachment(attachment);
                        return;
                    }
                }

                const ids = Array.from(selectedAttachments).join(',');
                try {
                    const headers = {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    };
                    const token = getCsrfToken();
                    if (token) {
                        headers['X-CSRF-TOKEN'] = token;
                    }
                    const res = await fetch('/admin/attachment/batchDownload', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: headers,
                        body: new URLSearchParams({ ids: ids }).toString(),
                    });
                    const contentType = (res.headers.get('content-type') || '').toLowerCase();
                    if (!res.ok) {
                        throw new Error(`下载失败（HTTP ${res.status}）`);
                    }
                    if (contentType.includes('application/json')) {
                        const json = await res.json().catch(() => null);
                        throw new Error((json && json.msg) || '批量下载失败');
                    }
                    const blob = await res.blob();
                    const fallbackName = 'attachments_' + new Date().toISOString().slice(0, 10).replace(/-/g, '') + '.zip';
                    const filename = parseDownloadName(res.headers.get('content-disposition'), fallbackName);
                    triggerBlobDownload(blob, filename);
                    toastSuccess('开始下载压缩包');
                } catch (e) {
                    toastError(e.message || '批量下载失败');
                }
            }
            
            // 移动分类：选择目标分类后批量移动（UIS v1 §4.2：选择类弹窗统一走 dialog.picker）
            function showMoveCategoryModal() {
                if (selectedAttachments.size === 0) {
                    Layer.toast({content: '请先选择要移动的文件', type: 'warning'});
                    return;
                }

                const dialog = window.Wise && window.Wise.ui && window.Wise.ui.dialog;
                if (!dialog || typeof dialog.picker !== 'function') {
                    Layer.toast({content: '弹窗组件未加载，请刷新页面', type: 'danger'});
                    return;
                }

                dialog.picker({
                    title: '移动分类（已选 ' + selectedAttachments.size + ' 个文件）',
                    mode: 'single',
                    items: categoryOptions,
                    emptyText: '请选择目标分类',
                }).then((picked) => {
                    if (!picked) return;   // 用户取消

                    const targetCategoryId = typeof picked === 'object' ? picked.value : picked;
                    batchMoveCategory(targetCategoryId);
                });
            }

            // 批量移动分类
            function batchMoveCategory(targetCategoryId) {
                const ids = Array.from(selectedAttachments).join(',');

                $.post('/admin/attachment/moveCategory', {
                    ids: ids,
                    category_id: targetCategoryId
                }, (result) => {
                    if (result.code == 0) {
                        Layer.toast({content: '移动成功', type: 'success'});
                        loadAttachments();
                        clearSelection();
                    } else {
                        Layer.toast({content: '移动失败: ' + result.msg, type: 'danger'});
                    }
                });
            }
            
            // 上传相关方法
            function addFilesToQueue(files) {
                for (let i = 0; i < files.length; i++) {
                    const file = files[i];
                    uploadQueue.push({
                        file: file,
                        status: 'pending', // pending, uploading, success, error
                        progress: 0
                    });
                }
                
                renderUploadQueue();
                $('#startUploadBtn').prop('disabled', false);
            }
            
            function renderUploadQueue() {
                const $uploadQueue = $('#uploadQueue');
                let html = '';
                
                uploadQueue.forEach((item, index) => {
                    const file = item.file;
                    const statusIcon = getUploadStatusIcon(item.status);
                    const progressBar = item.status === 'uploading' ? 
                        `<div class="progress mt-1">
                            <div class="progress-bar" style="width: ${item.progress}%"></div>
                        </div>` : '';
                    
                    html += `
                        <div class="d-flex align-items-center mb-2 upload-queue-item" data-index="${index}">
                            <div class="me-2">${statusIcon}</div>
                            <div class="flex-grow-1">
                                <div class="small">${file.name}</div>
                                ${progressBar}
                            </div>
                            <div class="text-muted small">${formatFileSize(file.size)}</div>
                        </div>
                    `;
                });
                
                $uploadQueue.html(html);
            }
            
            function getUploadStatusIcon(status) {
                const icons = {
                    'pending': '<i class="bi bi-clock text-warning"></i>',
                    'uploading': '<i class="bi bi-arrow-up-circle text-primary"></i>',
                    'success': '<i class="bi bi-check-circle text-success"></i>',
                    'error': '<i class="bi bi-x-circle text-danger"></i>'
                };
                return icons[status] || icons.pending;
            }
            
            function startUpload() {
                if (isUploading || uploadQueue.length === 0) {
                    return;
                }
                
                isUploading = true;
                $('#startUploadBtn').prop('disabled', true);
                $('#uploadProgress').show();
                
                uploadNextFile();
            }
            
            function uploadNextFile() {
                const pendingItem = uploadQueue.find(item => item.status === 'pending');
                
                if (!pendingItem) {
                    // 所有文件上传完成
                    isUploading = false;
                    $('#uploadProgress').hide();
                    Layer.toast({content: '所有文件上传完成', type: 'success'});
                    
                    // 刷新附件列表
                    loadAttachments();
                    return;
                }
                
                pendingItem.status = 'uploading';
                renderUploadQueue();
                
                const formData = new FormData();
                formData.append('file', pendingItem.file);
                formData.append('category_id', currentCategory);
                
                $.ajax({
                    url: '/admin/attachment/upload',
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    xhr: () => {
                        const xhr = new XMLHttpRequest();
                        
                        xhr.upload.addEventListener('progress', (e) => {
                            if (e.lengthComputable) {
                                const percent = Math.round((e.loaded / e.total) * 100);
                                pendingItem.progress = percent;
                                
                                $('#uploadProgressBar').css('width', percent + '%');
                                $('#uploadPercent').text(percent + '%');
                                $('#uploadStatus').text(`正在上传: ${pendingItem.file.name}`);
                                
                                renderUploadQueue();
                            }
                        }, false);
                        
                        return xhr;
                    },
                    success: (result) => {
                        if (result.code == 0) {
                            pendingItem.status = 'success';
                            Layer.toast({content: `文件 ${pendingItem.file.name} 上传成功`, type: 'success'});
                        } else {
                            pendingItem.status = 'error';
                            Layer.toast({content: `文件 ${pendingItem.file.name} 上传失败: ${result.msg}`, type: 'danger'});
                        }
                        
                        renderUploadQueue();
                        uploadNextFile();
                    },
                    error: () => {
                        pendingItem.status = 'error';
                        Layer.toast({content: `文件 ${pendingItem.file.name} 上传失败: 网络错误`, type: 'danger'});
                        renderUploadQueue();
                        uploadNextFile();
                    }
                });
            }

            // 初始化事件和数据
            init();
        },

        // 附件详情页（/admin/attachment/info）：版本历史 + 操作日志
        info() {
            const $detail = $('#attachmentDetail');
            if (!$detail.length) return;
            const attachId = Number($detail.data('id')) || 0;
            if (!attachId) return;

            // 预览按钮
            $('#detailPreviewBtn').on('click', () => {
                $.get('/admin/attachment/getInfo', { id: attachId }, (r) => {
                    if (r.code == 0) {
                        viewAttachment(r.data);
                    } else {
                        toastError(r.msg || '获取附件信息失败');
                    }
                }).fail(() => toastError('获取附件信息失败'));
            });

            // 删除按钮
            $('#detailDeleteBtn').on('click', async () => {
                const confirmed = await confirmDialog('确定要删除这个附件吗？删除后将移入回收站。', '删除附件');
                if (!confirmed) return;
                $.post('/admin/attachment/delete', { ids: attachId }, (r) => {
                    if (r.code == 0) {
                        toastSuccess('已移入回收站');
                        setTimeout(() => { window.location.href = '/admin/attachment/index'; }, 800);
                    } else {
                        toastError('删除失败: ' + (r.msg || '未知错误'));
                    }
                }).fail(() => toastError('删除失败，请检查网络后重试'));
            });

            // 版本历史
            $.get('/admin/attachment/versions', { id: attachId }, (r) => {
                $('#versionsLoading').hide();
                if (r.code !== 0) {
                    toastError(r.msg || '版本历史加载失败');
                    return;
                }
                let rows = '';
                if (!r.data.versions.length) {
                    rows = '<tr><td colspan="6" class="text-center text-muted">暂无版本记录</td></tr>';
                } else {
                    r.data.versions.forEach((v) => {
                        const badge = v.is_current ? '<span class="badge bg-success version-badge-current">当前</span>' : '';
                        const rollbackBtn = !v.is_current
                            ? `<button type="button" class="btn btn-outline-warning btn-sm rollback-btn" data-ver="${esc(v.version_number)}"><i class="bi bi-arrow-counterclockwise"></i> 回滚</button>`
                            : '';
                        const objName = v.object_name ? String(v.object_name).split('/').pop() : '';
                        rows += '<tr>' +
                            '<td>v' + esc(v.version_number) + ' ' + badge + '</td>' +
                            '<td class="text-truncate" style="max-width:150px;">' + esc(objName) + '</td>' +
                            '<td>' + esc(v.human_size || '') + '</td>' +
                            '<td>' + esc(v.note || '') + '</td>' +
                            '<td>' + esc(v.create_time || '') + '</td>' +
                            '<td>' + rollbackBtn + '</td>' +
                            '</tr>';
                    });
                }
                $('#versionsBody').html(rows);
                $('#versionsContent').show();

                $('#versionsBody').off('click.attachmentRollback').on('click.attachmentRollback', '.rollback-btn', async function () {
                    const ver = Number($(this).data('ver'));
                    const confirmed = await confirmDialog('确定要回滚到版本 v' + ver + ' 吗？', '版本回滚');
                    if (!confirmed) return;
                    $.post('/admin/attachment/rollback', { id: attachId, version_number: ver }, (r2) => {
                        if (r2.code === 0) {
                            toastSuccess('回滚成功');
                            setTimeout(() => { window.location.reload(); }, 800);
                        } else {
                            toastError(r2.msg || '回滚失败');
                        }
                    }).fail(() => toastError('回滚失败，请检查网络后重试'));
                });
            }).fail(() => {
                $('#versionsLoading').hide();
                toastError('版本历史加载失败');
            });

            // 操作日志
            let logPage = 1;
            const renderLogPagination = (data) => {
                let html = '';
                if (data.total_page > 1) {
                    html += '<ul class="pagination pagination-sm justify-content-center">';
                    for (let i = 1; i <= data.total_page; i++) {
                        html += '<li class="page-item ' + (i === logPage ? 'active' : '') + '"><a class="page-link log-page-link" href="#" data-page="' + i + '">' + i + '</a></li>';
                    }
                    html += '</ul>';
                }
                $('#logsPagination').html(html);
                $('#logsPagination').off('click.attachmentLogPage').on('click.attachmentLogPage', '.log-page-link', function (e) {
                    e.preventDefault();
                    logPage = Number($(this).data('page')) || 1;
                    loadLogs(logPage);
                });
            };
            const loadLogs = (page) => {
                $('#logsLoading').show();
                $('#logsContent').hide();
                $.get('/admin/attachment/logs', { id: attachId, page: page }, (r) => {
                    $('#logsLoading').hide();
                    if (r.code !== 0) {
                        toastError(r.msg || '操作日志加载失败');
                        return;
                    }
                    let rows = '';
                    if (!r.data.list.length) {
                        rows = '<tr><td colspan="5" class="text-center text-muted">暂无日志记录</td></tr>';
                    } else {
                        r.data.list.forEach((l) => {
                            const actionClass = l.action === 'upload' ? 'text-success' : (l.action === 'delete' || l.action === 'force_delete' ? 'text-danger' : 'text-primary');
                            const operator = l.operator_name || (l.operator_type === 'admin' ? '管理员#' + l.operator_id : '系统');
                            let detailText = '';
                            try { detailText = JSON.stringify(l.detail || {}); } catch (e) { detailText = ''; }
                            if (detailText.length > 80) detailText = detailText.slice(0, 80);
                            rows += '<tr>' +
                                '<td><span class="log-action ' + actionClass + '">' + esc(l.action_label || l.action || '') + '</span></td>' +
                                '<td>' + esc(operator) + '</td>' +
                                '<td>' + esc(l.ip || '-') + '</td>' +
                                '<td>' + esc(l.create_time || '') + '</td>' +
                                '<td class="text-truncate" style="max-width:200px;">' + esc(detailText) + '</td>' +
                                '</tr>';
                        });
                    }
                    $('#logsBody').html(rows);
                    $('#logsContent').show();
                    renderLogPagination(r.data);
                }).fail(() => {
                    $('#logsLoading').hide();
                    toastError('操作日志加载失败');
                });
            };
            loadLogs(logPage);
        },

        // 回收站页面（/admin/attachment/trash）
        trash() {
            TrashController.index();
        },

        // 预览页（/admin/attachment/preview）无需额外脚本逻辑
        preview() {}
    }

export default Controller;
