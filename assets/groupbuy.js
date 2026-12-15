/**
 * MiraiGroupbuy · 拼团页面脚本
 */
(function () {
    'use strict';

    var stateEl = document.getElementById('gb-state');
    if (!stateEl) return;
    var S = {};
    try { S = JSON.parse(stateEl.textContent || '{}'); } catch (e) {}

    var LEAD = 'lead', JOIN = 'join';
    var $ = function (s, r) { return (r || document).querySelector(s); };
    var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
    var el = function (id) { return document.getElementById('gb-' + id); };
    var esc = function (s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    };
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var fmtTime = function (ts) {
        if (!ts) return '';
        var d = new Date(ts * 1000);
        return pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    };
    var fmtLeft = function (ts) {
        var left = Math.max(0, ts - Math.floor(Date.now() / 1000));
        if (!left) return '已截止';
        var h = Math.floor(left / 3600), m = Math.floor(left % 3600 / 60);
        return h ? '剩 ' + h + ' 小时 ' + m + ' 分' : '剩 ' + m + ' 分钟';
    };
    var avatar = function (url, cls) {
        return '<span class="' + (cls || 'gb-member-avatar') + '"><img src="' + esc(url) + '" alt="" loading="lazy"></span>';
    };

    // 弹层与提示挂在 body 下，避免被主题容器截断
    var ui = {
        init: function () {
            var self = this;
            this.toastWrap = document.createElement('div');
            this.toastWrap.className = 'gb-toast-wrap';
            document.body.appendChild(this.toastWrap);

            this.modal = document.createElement('div');
            this.modal.className = 'gb-modal';
            this.modal.hidden = true;
            this.modal.innerHTML = '<div class="gb-modal-mask" data-close></div>'
                + '<div class="gb-modal-box" role="dialog" aria-modal="true" aria-label="拼团信息">'
                + '<button type="button" class="gb-modal-close" data-close aria-label="关闭">×</button>'
                + '<div class="gb-modal-body"></div></div>';
            document.body.appendChild(this.modal);
            this.body = $('.gb-modal-body', this.modal);
            this.modal.addEventListener('click', function (e) {
                if (e.target.closest('[data-close]')) self.close();
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !self.modal.hidden) self.close();
            });
        },
        toast: function (msg, type) {
            var t = document.createElement('div');
            t.className = 'gb-toast' + (type ? ' is-' + type : '');
            t.textContent = msg;
            this.toastWrap.appendChild(t);
            setTimeout(function () {
                t.classList.add('is-leaving');
                setTimeout(function () { t.remove(); }, 300);
            }, 2400);
        },
        open: function (html) {
            this.modal.classList.toggle('is-detail', html.indexOf('class="gb-detail') !== -1);
            this.body.innerHTML = html;
            this.modal.hidden = false;
            document.body.style.overflow = 'hidden';
        },
        close: function () {
            this.modal.hidden = true;
            this.modal.classList.remove('is-detail');
            this.body.innerHTML = '';
            document.body.style.overflow = '';
            stopPolling();
        }
    };

    var st = { mode: LEAD, size: 0, price: '0.00', method: 'balance', groupId: '', busy: false, timer: null };
    if (S.methods && S.methods.length) st.method = S.methods.indexOf('balance') > -1 ? 'balance' : S.methods[0];

    // ------------------------------------------------------------ 接口
    function request(data) {
        return fetch(S.api, { method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(data) })
            .then(function (r) { return r.text().then(function (t) { return { status: r.status, text: t }; }); })
            .then(function (r) {
                try { return JSON.parse(r.text); }
                catch (e) { throw new Error('服务器返回异常（HTTP ' + r.status + '），请稍后重试'); }
            });
    }
    function api(data) {
        data.token = S.token || '';
        return request(data);
    }

    // ------------------------------------------------------------ 表单
    function pickTier(size) {
        var tier = $$('.gb-tier').filter(function (t) { return t.dataset.size === String(size); })[0];
        if (!tier) return;
        st.size = parseInt(tier.dataset.size, 10) || 0;
        st.price = tier.dataset.price || '0.00';
        $$('.gb-tier').forEach(function (t) {
            var on = t === tier;
            t.classList.toggle('is-active', on);
            t.setAttribute('aria-checked', on ? 'true' : 'false');
        });
        summary();
    }

    function pickMethod(key) {
        st.method = key;
        $$('.gb-method').forEach(function (m) {
            var on = $('input', m).value === key;
            m.classList.toggle('is-active', on);
            $('input', m).checked = on;
        });
        summary();
    }

    function summary() {
        var method = $$('.gb-method').filter(function (m) { return $('input', m).value === st.method; })[0];
        el('summary-tier').textContent = st.size ? st.size + ' 人团' : '—';
        el('summary-method').textContent = method ? method.textContent.trim() : st.method;
        el('summary-price').textContent = st.price;
        if (!st.busy) el('submit').textContent = S.enabled === false ? '活动暂未开放' : submitText();
    }

    function submitText() {
        return st.mode === JOIN ? '立即支付参团' : '立即支付开团';
    }

    function loading(on, text) {
        st.busy = !!on;
        var btn = el('submit');
        btn.classList.toggle('is-loading', st.busy);
        btn.disabled = st.busy || S.enabled === false;
        btn.textContent = st.busy ? (text || '处理中…') : S.enabled === false ? '活动暂未开放' : submitText();
    }

    function switchMode(mode, groupId) {
        st.mode = mode;
        $$('.gb-mode-btn').forEach(function (b) {
            var on = b.dataset.mode === mode;
            b.classList.toggle('is-active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        var join = mode === JOIN;
        el('target-step').hidden = !join;
        el('tier-step').hidden = join;
        el('form-title').textContent = join ? '参与现有团' : '我要开团';

        if (!join) {
            st.groupId = '';
            st.target = null;
            syncUrl('');
            pickTier(($$('.gb-tier')[0] || { dataset: {} }).dataset.size);
        } else if (groupId && groupId !== st.groupId) {
            loadTarget(groupId);
        } else if (st.target) {
            renderTarget(st.target);
        } else {
            renderTarget(null);
        }
        summary();
    }

    /** 把当前选中的团写进地址栏，登录/刷新后不丢失 */
    function syncUrl(groupId) {
        if (!window.history || !window.history.replaceState) return;
        var url = S.pageUrl + (groupId ? '?group=' + encodeURIComponent(groupId) : '');
        try { window.history.replaceState(null, '', url); } catch (e) {}
    }

    // ------------------------------------------------------------ 参团：选择目标拼团
    function renderTarget(g) {
        var has = !!g;
        el('target-empty').hidden = has;
        el('target-set').hidden = !has;
        if (!has) {
            st.groupId = '';
            st.target = null;
            syncUrl('');
            return;
        }
        st.groupId = g.group_id;
        st.target = g;
        syncUrl(g.group_id);
        var left = g.left !== undefined ? Math.max(0, +g.left || 0) : Math.max(0, (+g.size || 0) - (+g.count || 0));
        el('target-avatar').src = g.leader_avatar || '';
        el('target-title').textContent = g.leader + ' 发起的 ' + g.size + ' 人团 · ¥' + g.price + ' / 人';
        el('target-meta').textContent = (left ? '还差 ' + left + ' 人成团' : '已满员') + (g.expire_at ? ' · ' + fmtTime(g.expire_at) + ' 截止' : '');
        pickTier(g.size);
    }

    function loadTarget(groupId) {
        groupId = String(groupId || '').replace(/[^A-Za-z0-9]/g, '');
        if (!groupId) { renderTarget(null); return Promise.resolve(null); }
        return api({ action: 'group', group_id: groupId }).then(function (res) {
            var g = res && res.success ? res.group : null;
            if (!g) { ui.toast((res && res.msg) || '拼团不存在', 'error'); renderTarget(null); return null; }
            if (!g.can_join) {
                ui.toast(g.success ? '该团已成团，无法参团' : g.expired ? '该团已过期，无法参团' : g.my_role ? '你已在该团中，无需重复参团' : '该团名额已被锁定，暂时无法参团', 'error');
                renderTarget(null);
                openGroup(g);
                return null;
            }
            renderTarget(g);
            return g;
        }).catch(function (e) { ui.toast(e.message || '查询失败，请稍后重试', 'error'); renderTarget(null); });
    }

    function openPicker() {
        ui.open('<div class="gb-pick"><div class="gb-detail-head"><h3>选择要参与的拼团</h3></div>'
            + '<p class="gb-field-hint">下面是当前正在进行、还可以加入的拼团。</p>'
            + '<div class="gb-pick-list" id="gb-pick-list"><p class="gb-empty">加载中…</p></div></div>');
        request({ action: 'open' }).then(function (r) {
            var list = (r && Array.isArray(r.list)) ? r.list : [];
            var box = document.getElementById('gb-pick-list');
            if (!box) return;
            if (!list.length) {
                box.innerHTML = '<p class="gb-empty">暂无可加入的拼团，您可以自己开一个。</p>'
                    + '<button type="button" class="gb-submit" id="gb-pick-lead">我要开团</button>';
                var lead = document.getElementById('gb-pick-lead');
                if (lead) lead.addEventListener('click', function () { ui.close(); switchMode(LEAD); el('form').scrollIntoView({ behavior: 'smooth', block: 'center' }); });
                return;
            }
            box.innerHTML = list.map(function (g) {
                var left = g.left !== undefined ? Math.max(0, +g.left || 0) : Math.max(0, (+g.size || 0) - (+g.count || 0));
                return '<button type="button" class="gb-pick-item" data-group="' + esc(g.group_id) + '">'
                    + '<img src="' + esc(g.leader_avatar) + '" alt="" loading="lazy">'
                    + '<div class="gb-target-main"><b>' + esc(g.leader) + ' 发起 · ' + (+g.size || 0) + ' 人团</b>'
                    + '<span>' + (left ? '还差 ' + left + ' 人' : '已满员') + ' · ¥' + esc(g.price) + ' / 人' + (g.expire_at ? ' · ' + fmtTime(g.expire_at) + ' 截止' : '') + '</span></div>'
                    + '<em>参团</em></button>';
            }).join('');
            box.addEventListener('click', function (e) {
                var item = e.target.closest('[data-group]');
                if (!item) return;
                var g = list.filter(function (x) { return x.group_id === item.dataset.group; })[0];
                ui.close();
                if (g) { renderTarget(g); el('form').scrollIntoView({ behavior: 'smooth', block: 'center' }); }
            });
        }).catch(function (e) { ui.toast(e.message || '加载失败，请稍后重试', 'error'); });
    }

    function requireLogin() {
        if (S.loginModal && typeof window.openLoginModal === 'function') window.openLoginModal();
        else window.location.href = S.loginUrl + '?referer=' + encodeURIComponent(window.location.href);
    }

    function validate() {
        var ok = true, err;
        var qq = el('qq').value.trim();
        var domain = el('domain').value.trim().toLowerCase().replace(/^https?:\/\//, '').replace(/\/.*$/, '');

        err = $('[data-error="qq"]');
        if (!/^[1-9]\d{4,10}$/.test(qq)) { ok = false; err.textContent = '请输入 5-11 位数字的 QQ 号码'; el('qq').classList.add('is-invalid'); }
        else { err.textContent = ''; el('qq').classList.remove('is-invalid'); }

        err = $('[data-error="domain"]');
        if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/.test(domain)) {
            ok = false; err.textContent = '请输入有效域名，例如 example.com'; el('domain').classList.add('is-invalid');
        } else { err.textContent = ''; el('domain').classList.remove('is-invalid'); el('domain').value = domain; }

        if (!st.size) { ok = false; ui.toast('请选择团型', 'error'); }
        if (st.mode === JOIN && !st.groupId) { ok = false; ui.toast('请先选择要参与的拼团', 'error'); }
        return ok;
    }

    // ------------------------------------------------------------ 拼团详情弹窗
    function openGroup(g) {
        var size = +g.size || 0, count = +g.count || 0;
        var left = g.left !== undefined ? Math.max(0, +g.left || 0) : Math.max(0, size - count);
        var percent = size ? Math.min(100, Math.round(count / size * 100)) : 0;
        var status = g.success ? '<span class="gb-status gb-status-success">已成团</span>'
            : g.expired ? '<span class="gb-status gb-status-closed">已过期</span>'
            : '<span class="gb-status gb-status-paid">拼团中</span>';
        var pendingCount = +g.pending || 0;
        var hint = g.success ? '恭喜，本次拼团已成团'
            : g.expired ? '本次拼团已结束'
            : left > 0 ? '还剩 ' + left + ' 个名额' + (pendingCount > 0 ? '（' + pendingCount + ' 人待支付）' : '')
            : '名额已锁定，等待支付确认';
        var officialUrl = S.officialUrl || 'https://www.miraisea.com/groupbuy';
        var qqGroup = S.qqGroup || '1095102565';
        var qqGroupUrl = S.qqGroupUrl || 'https://qm.qq.com/q/uBPADmPAQM';

        var members = '';
        (g.members || []).forEach(function (m) {
            members += '<div class="gb-detail-member">' + avatar(m.avatar)
                + '<div class="gb-detail-member-info"><div class="gb-detail-name">' + esc(m.name) + (m.role === 'leader' ? '<small>团长</small>' : '') + '</div>'
                + '<div class="gb-detail-sub">QQ ' + esc(m.qq) + '</div></div></div>';
        });
        for (var i = count; i < size; i++) {
            members += '<div class="gb-detail-member is-empty"><span class="gb-member-avatar">?</span><div class="gb-detail-member-info"><div class="gb-detail-name">虚位以待</div><div class="gb-detail-sub">等待好友加入</div></div></div>';
        }

        var expireText = g.success ? '请通过官方 QQ 群联系群主或管理员开通'
            : g.expire_at ? '截止 ' + fmtTime(g.expire_at) + ' · ' + fmtLeft(g.expire_at) : '';
        var support = '<section class="gb-detail-support" aria-label="成团开通指引">'
            + '<div class="gb-detail-support-title"><span class="gb-detail-qq-icon" aria-hidden="true">Q</span><div><b>加入官方 QQ 群开通</b>'
            + '<p>入群后联系群主或管理员，并提供团号与站点域名。</p></div></div>'
            + '<a class="gb-detail-qqgroup" href="' + esc(qqGroupUrl) + '" target="_blank" rel="noopener noreferrer">'
            + '<span><small>官方 QQ 群</small><b>' + esc(qqGroup) + '</b></span><em>立即加入 <i aria-hidden="true">→</i></em></a>'
            + '<p class="gb-detail-fraud"><b>防诈骗提醒</b>请认准本页面的官方群入口，勿轻信陌生私聊或转账要求，切勿泄露账号密码及短信验证码。</p>'
            + '</section>';

        ui.open('<div class="gb-detail' + (g.success ? ' is-success' : '') + '">'
            + '<div class="gb-detail-kicker">GROUP PROGRESS · 拼团进度</div>'
            + '<div class="gb-detail-head"><div><h3>' + size + ' 人团 · ' + hint + '</h3>'
            + (expireText ? '<span class="gb-detail-sub">' + expireText + '</span>' : '') + '</div>' + status + '</div>'
            + '<div class="gb-detail-progress"><div class="gb-detail-progress-meta"><span>拼团进度</span><b>' + count + ' / ' + size + ' 人 · ' + percent + '%</b></div>'
            + '<div class="gb-progress-bar" role="progressbar" aria-label="拼团进度" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + percent + '"><i style="width:' + percent + '%"></i></div></div>'
            + '<div class="gb-detail-stats">'
            + '<div><span>拼团单价</span><b class="gb-detail-price"><em>¥</em>' + esc(g.price) + '</b></div>'
            + '<div><span>剩余名额</span><b>' + left + ' 人</b></div>'
            + '<div class="gb-detail-stats-full"><span>团号</span><b class="gb-detail-mono">' + esc(g.group_id) + '</b></div>'
            + '</div>'
            + (g.success ? support : '')
            + '<div class="gb-detail-section-head"><p class="gb-detail-label">参团成员</p><span>' + count + ' / ' + size + '</span></div>'
            + '<div class="gb-detail-members">' + members + '</div>'
            + (g.can_join ? '<button type="button" class="gb-submit" id="gb-detail-join">立即参团 · ¥' + esc(g.price) + '</button>' : '')
            + (!g.success ? '<div class="gb-detail-share"><p class="gb-detail-label">邀请好友参团</p><div class="gb-share-row"><input type="text" id="gb-detail-link" aria-label="拼团邀请链接" readonly value="' + esc(S.pageUrl + '?group=' + g.group_id) + '">'
            + '<button type="button" class="gb-btn-ghost" id="gb-detail-copy">复制链接</button></div>'
            + '<p class="gb-field-hint">把链接发给好友，好友打开后即可直接参团。</p></div>' : '')
            + '<a class="gb-detail-official" href="' + esc(officialUrl) + '" target="_blank" rel="noopener noreferrer"><span>如有疑问，请前往本次拼团活动官网查阅</span><b>拼团规则与活动说明</b></a>'
            + '</div>');

        var copyBtn = document.getElementById('gb-detail-copy');
        if (copyBtn) copyBtn.addEventListener('click', function () { copy(el('detail-link').value); });
        var joinBtn = document.getElementById('gb-detail-join');
        if (joinBtn) joinBtn.addEventListener('click', function () {
            ui.close();
            switchMode(JOIN, g.group_id);
            pickTier(size);
            el('form').scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    }

    function showProgress(groupId) {
        groupId = String(groupId || '').replace(/[^A-Za-z0-9]/g, '');
        if (!groupId) { ui.toast('团号格式不正确', 'error'); return; }
        ui.toast('正在加载拼团信息…');
        return api({ action: 'group', group_id: groupId }).then(function (res) {
            if (!res || !res.success || !res.group) { ui.toast((res && res.msg) || '拼团不存在', 'error'); return null; }
            openGroup(res.group);
            return res.group;
        }).catch(function (e) { ui.toast(e.message || '查询失败，请稍后重试', 'error'); });
    }

    // ------------------------------------------------------------ 列表
    function renderOpen(list) {
        list = Array.isArray(list) ? list : [];
        el('open-list').innerHTML = list.map(function (g) {
            var size = +g.size || 0, count = +g.count || 0, pending = +g.pending || 0;
            var left = g.left !== undefined ? Math.max(0, +g.left || 0) : Math.max(0, size - count);
            var percent = size ? Math.min(100, Math.round(count / size * 100)) : 0;
            var progressText = '已拼 ' + count + '/' + size + (pending > 0 ? ' · ' + pending + ' 人待支付' : '');
            return '<article class="gb-plaza-card">'
                + '<div class="gb-plaza-top"><div class="gb-plaza-leader"><img src="' + esc(g.leader_avatar) + '" alt="" loading="lazy"><div><b>' + esc(g.leader) + '</b><span>' + size + ' 人团 · 已拼 ' + count + ' 人</span></div></div>'
                + '<span class="gb-tag' + (left === 1 ? ' gb-tag-hot' : '') + '">' + (left === 1 ? '仅剩 1 个名额' : '剩 ' + left + ' 个名额') + '</span></div>'
                + '<div class="gb-plaza-main">'
                + '<div class="gb-plaza-price"><em>¥</em>' + esc(g.price) + '<span>/人</span></div>'
                + '<div class="gb-plaza-progress"><div class="gb-plaza-progress-meta"><span>' + esc(progressText) + '</span><b>' + percent + '%</b></div>'
                + '<div class="gb-progress-bar" role="progressbar" aria-label="拼团进度" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + percent + '"><i style="width:' + percent + '%"></i></div></div></div>'
                + '<div class="gb-plaza-bottom"><span class="gb-plaza-deadline">' + esc(g.expire_at ? '截止 ' + fmtTime(g.expire_at) : '截止时间待定') + '</span>'
                + '<button type="button" class="gb-plaza-join" data-group="' + esc(g.group_id) + '" aria-label="加入 ' + esc(g.leader) + ' 发起的 ' + size + ' 人团">参团</button></div></article>';
        }).join('');
        el('open-list').hidden = !list.length;
        el('open-empty').hidden = !!list.length;
    }

    function renderMy(list) {
        var myList = el('my-list');
        if (!myList) return;
        var map = { success: ['已成团', 'success'], refunded: ['已退款', 'refunded'], pending: ['待支付', 'pending'], paid: ['拼团中', 'paid'] };
        myList.innerHTML = (Array.isArray(list) ? list : []).map(function (o) {
            var s = map[o.gb_status] || map[o.status] || ['已关闭', 'closed'];
            return '<li class="gb-my-item" data-group="' + esc(o.group_id) + '">'
                + '<div class="gb-my-main"><span class="gb-my-title">' + (o.role === 'leader' ? '团长' : '成员') + ' · ' + (+o.size || 0) + '人团</span>'
                + '<span class="gb-my-meta">¥' + esc(o.amount) + ' · ' + esc(o.domain) + '</span></div>'
                + '<div class="gb-my-side"><span class="gb-status gb-status-' + s[1] + '">' + s[0] + '</span>'
                + (o.status === 'pending' ? '<button type="button" class="gb-my-link gb-my-pay" data-pay-order="' + esc(o.order_no) + '" data-pay-amount="' + esc(o.amount) + '">继续支付</button>' : '')
                + (o.group_id ? '<button type="button" class="gb-my-link" data-group="' + esc(o.group_id) + '">查看进度</button>' : '') + '</div></li>';
        }).join('');
        el('my-empty').hidden = !!myList.children.length;
    }

    function refreshLists() {
        var jobs = [request({ action: 'open' }).then(function (r) { renderOpen(r && r.list); })];
        if (S.logged) {
            jobs.push(request({ action: 'my' }).then(function (r) {
                if (r && r.success) renderMy(r.list);
            }).catch(function () {}));
        }
        return Promise.all(jobs);
    }

    // ------------------------------------------------------------ 下单与支付
    function copy(text) {
        var ok = function () { ui.toast('已复制到剪贴板', 'success'); };
        var fallback = function () {
            var ta = document.createElement('textarea');
            ta.value = text; ta.style.cssText = 'position:fixed;opacity:0';
            document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); ok(); } catch (e) { ui.toast('复制失败，请手动复制', 'error'); }
            ta.remove();
        };
        if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(ok, fallback);
        else fallback();
    }

    function afterPaid(res, text) {
        ui.close();
        result('success', '支付成功', text, res.group_id);
        refreshLists().catch(function () {});
    }

    function result(type, title, text, groupId) {
        var icon = type === 'success' ? '✓' : type === 'error' ? '!' : 'i';
        ui.open('<div class="gb-result"><div class="gb-result-icon is-' + type + '">' + icon + '</div>'
            + '<h3>' + esc(title) + '</h3><p>' + esc(text) + '</p>'
            + (groupId ? '<div class="gb-result-actions"><button type="button" class="gb-submit" id="gb-result-progress">查看拼团进度</button></div>' : '')
            + '<div class="gb-result-actions"><button type="button" class="gb-btn-text" data-close>关闭</button></div></div>');
        var btn = document.getElementById('gb-result-progress');
        if (btn && groupId) btn.addEventListener('click', function () { showProgress(groupId); });
    }

    function onSubmit(e) {
        e.preventDefault();
        if (st.busy) return;
        if (S.enabled === false) { ui.toast('拼团活动暂未开放', 'info'); return; }
        if (!S.logged) { requireLogin(); return; }
        if (!validate()) return;

        loading(true, '正在创建订单…');
        api({ action: 'create', size: st.size, qq: el('qq').value.trim(), domain: el('domain').value.trim(),
            group_id: st.mode === JOIN ? st.groupId : '', payment_method: st.method })
            .then(function (res) {
                if (res.need_login) { loading(false); requireLogin(); return; }
                if (res.paid) { loading(false); afterPaid(res, st.mode === JOIN ? '你已成功加入拼团，快邀请好友参团吧。' : '拼团已开启，快邀请好友参团吧。'); return; }
                if (!res.success) { loading(false); ui.toast(res.msg || '下单失败', 'error'); return; }
                handleGateway(res);
            })
            .catch(function (e) { loading(false); ui.toast(e.message || '网络异常，请稍后重试', 'error'); });
    }

    function resumePayment(orderNo, amount, button) {
        if (st.busy) return;
        if (!S.logged) { requireLogin(); return; }
        st.price = amount || st.price;
        button.disabled = true;
        loading(true, '正在发起支付…');
        api({ action: 'resume', order_no: orderNo, payment_method: st.method })
            .then(function (res) {
                button.disabled = false;
                if (res.need_login) { loading(false); requireLogin(); return; }
                if (res.paid) { loading(false); afterPaid(res, '支付成功，拼团状态已更新。'); return; }
                if (!res.success) { loading(false); ui.toast(res.msg || '支付发起失败', 'error'); refreshLists().catch(function () {}); return; }
                handleGateway(res);
            })
            .catch(function (e) {
                button.disabled = false;
                loading(false);
                ui.toast(e.message || '网络异常，请稍后重试', 'error');
            });
    }

    function handleGateway(res) {
        var no = res.order_no;
        if (res.pay_type === 'qrcode' && res.qr_code) { loading(false); showQr(res, no); startPolling(no); return; }
        if (res.pay_type === 'jsapi' && res.jsapi_params) { jsapi(res, no); return; }
        if (res.form_html) {
            document.body.insertAdjacentHTML('beforeend', res.form_html);
            var f = document.body.lastElementChild;
            if (f && f.tagName === 'FORM') f.submit(); else location.reload();
            return;
        }
        if (res.url) { location.href = res.url; return; }
        loading(false);
        ui.toast(res.msg || '支付发起失败', 'error');
    }

    function showQr(res, no) {
        ui.open('<div class="gb-result"><div class="gb-result-icon is-info">▣</div><h3>扫码完成支付</h3>'
            + '<p>请使用对应 App 扫描二维码，支付完成后自动更新。</p>'
            + '<div class="gb-result-qr" id="gb-qr-box"></div>'
            + '<div class="gb-result-meta"><div><span>订单号</span><b>' + esc(no) + '</b></div><div><span>金额</span><b>¥' + esc(st.price) + '</b></div></div>'
            + '<div class="gb-result-actions"><button type="button" class="gb-btn-text" data-close>关闭</button></div></div>');
        var load = typeof window.QRCode !== 'undefined' ? Promise.resolve(window.QRCode) : new Promise(function (resolve) {
            var s = document.createElement('script');
            s.src = (S.themeUrl || '') + 'assets/js/qrcode/qrcode.min.js';
            s.onload = function () { resolve(window.QRCode); };
            s.onerror = function () { resolve(null); };
            document.head.appendChild(s);
        });
        load.then(function (QR) {
            var box = document.getElementById('gb-qr-box');
            if (QR && box) new QR(box, { text: res.qr_code, width: 200, height: 200, correctLevel: QR.CorrectLevel.H });
        });
    }

    function jsapi(res, no) {
        if (typeof WeixinJSBridge === 'undefined') { loading(false); ui.toast('请在微信浏览器中完成支付', 'error'); return; }
        loading(true, '等待支付…');
        WeixinJSBridge.invoke('getBrandWCPayRequest', res.jsapi_params, function (r) {
            if (res.jsapi_return) { location.href = res.jsapi_return; return; }
            loading(false);
            if (r && r.err_msg === 'get_brand_wcpay_request:ok') {
                ui.open('<div class="gb-result"><div class="gb-result-icon is-info">…</div><h3>正在确认支付结果</h3><p>支付完成后将自动更新拼团状态。</p></div>');
                startPolling(no);
            } else ui.toast('支付未完成', 'info');
        });
    }

    function startPolling(no) {
        stopPolling();
        var tries = 0;
        st.timer = setInterval(function () {
            if (++tries > 200) { stopPolling(); return; }
            api({ action: 'status', order_no: no }).then(function (res) {
                if (res && res.success && res.paid) afterPaid(res, '你已成功加入拼团，快邀请好友参团吧。');
            }).catch(function () {});
        }, 3000);
    }

    function stopPolling() {
        if (st.timer) { clearInterval(st.timer); st.timer = null; }
    }

    // ------------------------------------------------------------ 事件
    function init() {
        ui.init();

        $$('.gb-tier').forEach(function (t) { t.addEventListener('click', function () { pickTier(t.dataset.size); }); });
        $$('.gb-method').forEach(function (m) { m.addEventListener('click', function () { pickMethod($('input', m).value); }); });
        $$('.gb-mode-btn').forEach(function (b) { b.addEventListener('click', function () { switchMode(b.dataset.mode); }); });
        el('form').addEventListener('submit', onSubmit);
        ['qq', 'domain'].forEach(function (k) {
            el(k).addEventListener('input', function () { el(k).classList.remove('is-invalid'); $('[data-error="' + k + '"]').textContent = ''; });
        });
        el('pick-open').addEventListener('click', openPicker);
        el('pick-change').addEventListener('click', openPicker);
        el('refresh').addEventListener('click', function () {
            var btn = this;
            if (btn.disabled) return;
            btn.disabled = true;
            btn.classList.add('is-loading');
            refreshLists().then(function () {
                ui.toast('拼团信息已刷新', 'success');
            }).catch(function (e) {
                ui.toast(e.message || '刷新失败，请稍后重试', 'error');
            }).finally(function () {
                btn.disabled = false;
                btn.classList.remove('is-loading');
            });
        });

        el('open-list').addEventListener('click', function (e) {
            var item = e.target.closest('[data-group]');
            if (!item || !item.dataset.group) return;
            switchMode(JOIN, item.dataset.group);
            el('form').scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
        var myList = el('my-list');
        if (myList) myList.addEventListener('click', function (e) {
            var payButton = e.target.closest('[data-pay-order]');
            if (payButton) {
                resumePayment(payButton.dataset.payOrder, payButton.dataset.payAmount, payButton);
                return;
            }
            var item = e.target.closest('[data-group]');
            if (item && item.dataset.group) showProgress(item.dataset.group);
        });

        pickTier(($$('.gb-tier')[0] || { dataset: {} }).dataset.size);
        pickMethod(st.method);
        el('submit').disabled = S.enabled === false;
        if (S.prefillGroup) switchMode(JOIN, S.prefillGroup);

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') refreshLists().catch(function () {});
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
