'use strict';

/* ================= 業務メニューのシート ================= */
var SHEET_TITLES = { officer: '隊員情報', property: '物件情報', keys: '警備鍵貸出／返納', 'keys-out': '鍵未返納一覧', duties: '施解錠リスト' };
function openSheet(kind) {
    currentSheet = kind; $('sheet-title').textContent = SHEET_TITLES[kind] || '―'; $('sheet-overlay').classList.remove('hidden');
    if (kind === 'keys' || kind === 'keys-out') { keyData = null; loadKeys(); }
    renderSheet();
}
function loadKeys() {
    if (keyLoading) return;
    keyLoading = true;
    api({ action: 'key_list' }).then(function (r) {
        keyLoading = false;
        if (r.ok) keyData = r;
        if (currentSheet === 'keys' || currentSheet === 'keys-out') renderSheet();
    }).catch(function () { keyLoading = false; if (currentSheet === 'keys' || currentSheet === 'keys-out') renderSheet(); });
}
function closeSheet() { currentSheet = null; propSel = null; propDetail = null; $('sheet-overlay').classList.add('hidden'); }
function dtable(rows) {
    return '<div class="dtable">' + rows.map(function (r) { return '<div class="drow"><div class="dk">' + r[0] + '</div><div class="dv">' + r[1] + '</div></div>'; }).join('') + '</div>';
}
function renderSheet() {
    if (!S || !currentSheet) return;
    var el = $('sheet-body'), u = S.unit;
    if (currentSheet === 'officer') {
        var rows = [
            ['隊員名', esc(S.me ? S.me.name : '―')], ['区分', '応援隊員'],
            ['隊員表示', esc(u ? u.label : '―')], ['所属', esc(S.station_name || '―')],
            ['エリア物件数', (S.area_properties || []).length + ' 件'],
            ['状態', esc(u ? (STATE_LABEL[u.status] || u.status) : '―')]
        ];
        var html = dtable(rows) + '<h2 class="off-sec-title">所属待機所の隊員</h2>';
        html += (S.station_units || []).length ? (S.station_units || []).map(function (x) {
            return '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(x.label) +
                (u && x.id === u.id ? ' <span class="u-me">自分</span>' : '') + '</div>' +
                '<div class="lr-sub">' + (x.kind === 'human' ? '応援隊員' : '常勤隊員') + '</div></div>' +
                '<span class="off-status">' + esc(STATE_LABEL[x.status] || x.status) + '</span></div>';
        }).join('') : '<p class="empty">勤務中の隊員はいません。</p>';
        html += '<h2 class="off-sec-title">' + esc(S.station_name || '') + 'の直近案件</h2>';
        html += (S.area_cases || []).length ? (S.area_cases || []).slice(0, 8).map(function (x) {
            return '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(x.type_label) + ' ― ' + esc(x.prop_name) + '</div>' +
                '<div class="lr-sub">' + esc(dateOf(x.created_at) + ' ' + hmOf(x.created_at)) + ' ／ ' + esc(CASE_STATE_LABEL[x.state] || x.state) + ' ／ 受付番号 ' + x.reception_no + '</div></div></div>';
        }).join('') : '<p class="empty">この待機所の案件はまだありません。</p>';
        el.innerHTML = html; return;
    }
    if (currentSheet === 'property') {
        /* 物件の詳細（物件情報の一覧・発報一覧の両方から開ける。ブルーの指示） */
        if (propSel != null) {
            if (!propDetail || !propDetail.property || propDetail.property.id !== propSel) {
                el.innerHTML = '<div class="btn-row"><button class="btn ghost" type="button" id="btn-prop-back">物件一覧へ戻る</button></div>' +
                    '<p class="empty">' + (propLoading ? '取得中です。' : '物件情報を取得できませんでした。') + '</p>';
                if (!propLoading) loadPropDetail(propSel);
                $('btn-prop-back').addEventListener('click', function () { propSel = null; propDetail = null; renderSheet(); });
                return;
            }
            var pp = propDetail.property;
            var prows = [
                ['物件名', esc(pp.name)], ['顧客番号', esc(pp.cust_no || '―')], ['物件コード', esc(pp.code || '―')],
                ['号機', esc(pp.machine_no || '―')], ['所在地', esc(pp.addr || '')], ['地域', esc(pp.area || '')],
                ['鍵', pp.has_key === 0 ? 'なし' : esc(pp.key_label || '―')],
                ['警戒', (pp.sr === 'part' ? '一部警戒' : pp.sr === 'off' ? '解除' : '警戒中') + (pp.night_disarm ? '（一時解除）' : '')],
                ['緊急連絡先', esc((pp.ec_name || '') + (pp.ec_phone ? ' ' + pp.ec_phone : '')) || '―']
            ];
            var ph = '<div class="btn-row"><button class="btn ghost" type="button" id="btn-prop-back">物件一覧へ戻る</button></div>' + dtable(prows);
            ph += '<h2 class="off-sec-title">ゾーン</h2>';
            ph += (propDetail.zone_states || []).length ? (propDetail.zone_states || []).map(function (z) {
                return '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(z.name) + (z.active ? ' <span class="out-tag">発報中</span>' : '') + '</div>' +
                    '<div class="lr-sub">' + esc(z.sensor || '') + ' ／ 発報 ' + z.count + ' 件' +
                    (z.last_at ? '（最終：' + esc(dateOf(z.last_at) + ' ' + hmOf(z.last_at)) + '）' : '') + '</div></div></div>';
            }).join('') : '<p class="empty">ゾーンはありません。</p>';
            ph += '<h2 class="off-sec-title">鍵の貸出記録</h2>';
            ph += (propDetail.key_loans || []).length ? (propDetail.key_loans || []).map(function (kl) {
                return '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(kl.key_label) + ' ― ' + (kl.back_at ? '返納済み' : '貸出中') + '</div>' +
                    '<div class="lr-sub">' + esc(dateOf(kl.out_at) + ' ' + hmOf(kl.out_at)) + ' 貸出 ／ ' + esc(kl.borrower || kl.unit_label || '') +
                    (kl.back_at ? ' ／ ' + esc(dateOf(kl.back_at) + ' ' + hmOf(kl.back_at)) + ' 返納' : '') + '</div></div></div>';
            }).join('') : '<p class="empty">貸出記録はありません。</p>';
            ph += '<h2 class="off-sec-title">発報履歴</h2>';
            ph += (propDetail.history || []).length ? (propDetail.history || []).map(function (x) {
                var res = x.record_result || (x.report ? x.report.result : '');
                histCaseMap[x.id] = x; // 履歴から発報詳細を開けるように要約を保持する
                return '<button type="button" class="case-item" data-open-hist="' + x.id + '"><span class="ci-name">' + esc(x.type_label) + ' ― ' + esc(CASE_STATE_LABEL[x.state] || x.state) + '</span>' +
                    '<span class="ci-sub">' + esc(dateOf(x.created_at) + ' ' + hmOf(x.created_at)) + ' ／ ' + esc(x.zone_name || '') + ' ／ 受付番号 ' + x.reception_no +
                    (res ? ' ／ ' + esc(res) : '') + '</span></button>';
            }).join('') : '<p class="empty">発報履歴はありません。</p>';
            el.innerHTML = ph;
            $('btn-prop-back').addEventListener('click', function () { propSel = null; propDetail = null; renderSheet(); });
            el.querySelectorAll('[data-open-hist]').forEach(function (b) {
                b.addEventListener('click', function () { caseSel = parseInt(b.getAttribute('data-open-hist'), 10); closeSheet(); showView('case'); });
            });
            return;
        }
        var html2 = '<h2 class="off-sec-title">物件一覧（担当エリア ' + (S.area_properties || []).length + '件）</h2>';
        html2 += (S.area_properties || []).length ? (S.area_properties || []).map(function (p) {
            var hist = (S.area_cases || []).filter(function (x) { return x.prop_name === p.name; });
            return '<button type="button" class="case-item" data-open-prop="' + p.id + '"><span class="ci-name">' + esc(p.name) + '</span>' +
                '<span class="ci-sub">' + esc(p.addr) + ' ／ 発報履歴 ' + hist.length + ' 件' +
                (hist.length ? '（直近：' + esc(dateOf(hist[0].created_at) + ' ' + hmOf(hist[0].created_at)) + ' ' + esc(hist[0].type_label) + '）' : '') + '</span></button>';
        }).join('') : '<p class="empty">物件はありません。</p>';
        el.innerHTML = html2;
        el.querySelectorAll('[data-open-prop]').forEach(function (b) {
            b.addEventListener('click', function () { propSel = parseInt(b.getAttribute('data-open-prop'), 10); propDetail = null; loadPropDetail(propSel); renderSheet(); });
        });
        return;
    }
    if (currentSheet === 'keys') {
        if (!keyData) { el.innerHTML = '<p class="empty">' + (keyLoading ? '取得中です。' : '鍵情報を取得できませんでした。') + '</p>'; if (!keyLoading) loadKeys(); return; }
        var outByProp = {};
        (keyData.loans || []).forEach(function (l) { if (!l.back_at) outByProp[l.property_id] = l; });
        var kh = '<h2 class="off-sec-title">自待機所の担当物件（鍵）</h2>';
        kh += (keyData.properties || []).length ? (keyData.properties || []).map(function (p) {
            var loan = outByProp[p.id];
            if (p.has_key === 0) {
                return '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(p.name) + '</div>' +
                    '<div class="lr-sub">' + esc(p.addr || '') + ' ／ 鍵なし</div></div></div>';
            }
            var row = '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(p.name) + '</div>' +
                '<div class="lr-sub">' + esc(p.addr || '') + ' ／ 鍵：' + esc(p.key_label || '') +
                (loan ? ' ／ <span class="out-tag">貸出中</span> ' + esc(loan.borrower || '') + '（' + hmOf(loan.out_at) + '〜）' : ' ／ 未貸出') + '</div>';
            if (!loan) {
                row += '<label class="flabel" for="borrower-' + p.id + '">借りる人の名前（必須）</label>' +
                    '<input type="text" id="borrower-' + p.id + '" data-borrower-for="' + p.id + '" value="' + esc(keyBorrower[p.id] || '') + '" autocomplete="off">' +
                    '<div class="btn-row"><button class="btn primary" type="button" data-key-out="' + p.id + '">貸出</button></div>';
            }
            return row + '</div></div>';
        }).join('') : '<p class="empty">物件はありません。</p>';
        el.innerHTML = kh;
        el.querySelectorAll('[data-borrower-for]').forEach(function (inp) {
            inp.addEventListener('input', function () { keyBorrower[inp.getAttribute('data-borrower-for')] = inp.value; });
        });
        el.querySelectorAll('[data-key-out]').forEach(function (b) {
            b.addEventListener('click', function () {
                var pid = b.getAttribute('data-key-out');
                var borrower = ((keyBorrower[pid] || '')).trim();
                if (!borrower) { alert('借りる人の名前を入力してください'); return; }
                act({ action: 'key_out', property_id: pid, borrower: borrower }).then(function () {
                    delete keyBorrower[pid]; keyData = null; loadKeys();
                });
            });
        });
        return;
    }
    if (currentSheet === 'keys-out') {
        if (!keyData) { el.innerHTML = '<p class="empty">' + (keyLoading ? '取得中です。' : '鍵情報を取得できませんでした。') + '</p>'; if (!keyLoading) loadKeys(); return; }
        var outs = (keyData.loans || []).filter(function (l) { return !l.back_at; });
        var oh = '<h2 class="off-sec-title">鍵未返納一覧（' + outs.length + '件）</h2>';
        oh += outs.length ? outs.map(function (l) {
            return '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(l.prop_name) + '</div>' +
                '<div class="lr-sub">鍵：' + esc(l.key_label || '') + ' ／ 借り人：' + esc(l.borrower || '') +
                ' ／ 貸出：' + esc(dateOf(l.out_at) + ' ' + clockOf(l.out_at)) + ' ／ 記録隊員：' + esc(l.unit_label || '') + '</div></div>' +
                '<button type="button" class="ret" data-key-back="' + l.id + '">返納</button></div>';
        }).join('') : '<p class="empty">未返納の鍵はありません。</p>';
        el.innerHTML = oh;
        el.querySelectorAll('[data-key-back]').forEach(function (b) {
            b.addEventListener('click', function () {
                act({ action: 'key_back', loan_id: b.getAttribute('data-key-back') }).then(function () { keyData = null; loadKeys(); });
            });
        });
        return;
    }
    if (currentSheet === 'duties') {
        var DUTY_STATE = { pending: '未送付', sent: '送付済み', unlocked: '解錠済み', done: '施錠済み' };
        var dlist = S.lock_duties || [];
        var dh = '<h2 class="off-sec-title">本日の施解錠（' + esc(S.station_name || '') + '）</h2>';
        dh += dlist.length ? dlist.map(function (d) {
            var phase = d.state === 'sent' ? '解錠' : (d.state === 'unlocked' ? '施錠' : null);
            var canGo = !!phase && !d.busy_label && u && u.status === 'standby' && !S.my_case;
            /* 解錠・施錠は実際に処理した時刻を添える（ブルーの指示 2026-12-26） */
            var stateText = d.state === 'unlocked' ? '解錠済み' + (d.unlock_done_at ? ' ' + hmOf(d.unlock_done_at) : '')
                : d.state === 'done' ? '施錠済み' + (d.lock_done_at ? ' ' + hmOf(d.lock_done_at) : '')
                : (DUTY_STATE[d.state] || d.state);
            return '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(d.prop_name) + '（' + esc(d.place || '') + '）</div>' +
                '<div class="lr-sub">' + esc(d.prop_addr || '') + ' ／ 解錠 ' + hmOf(d.unlock_at) + ' ／ 施錠 ' + hmOf(d.lock_at) +
                ' ／ ' + stateText +
                (d.has_key === 0 ? ' ／ 鍵なし' : '') +
                (d.busy_label ? ' ／ 対応中：' + esc(d.busy_label) : '') +
                (d.unlock_unit ? ' ／ 解錠担当：' + esc(d.unlock_unit) : '') +
                (d.lock_unit ? ' ／ 施錠担当：' + esc(d.lock_unit) : '') + '</div></div>' +
                (canGo ? '<button type="button" class="ret" data-duty-go="' + d.id + '">' + phase + 'へ出向</button>' : '') + '</div>';
        }).join('') : '<p class="empty">本日の施解錠リストはありません。</p>';
        el.innerHTML = dh;
        el.querySelectorAll('[data-duty-go]').forEach(function (b) {
            b.addEventListener('click', function () {
                act({ action: 'duty_depart', duty_id: b.getAttribute('data-duty-go') }).then(function () { closeSheet(); caseSel = null; showView('case'); });
            });
        });
        return;
    }
    el.innerHTML = '<p class="empty">この機能は端末からは操作できません。</p>';
}

/* ================= 画面操作 ================= */
document.querySelectorAll('#menu-grid [data-menu]').forEach(function (b) {
    b.addEventListener('click', function () {
        ac();
        var k = b.getAttribute('data-menu');
        if (k === 'case') { caseSel = null; patrolPick = false; showView('case'); }
        else if (k === 'patrol') { caseSel = null; patrolPick = true; patrolDest = ''; showView('case'); }
        else if (k === 'map') showView('map');
        else if (k === 'position') showView('position');
        else if (k === 'history') showView('history');
        else openSheet(k);
    });
});
$('menu-case-banner').addEventListener('click', function () { caseSel = null; showView('case'); });
$('btn-back').addEventListener('click', function () { showView('menu'); });
$('btn-case-list').addEventListener('click', function () { caseSel = null; patrolPick = false; render(); });
$('btn-sheet-close').addEventListener('click', closeSheet);
$('btn-msg-yes').addEventListener('click', function () { ac(); if (S && S.my_case) dialogDone[S.my_case.id] = true; act({ action: 'view_case' }).then(function () { caseSel = null; showView('case'); }); });
$('btn-msg-no').addEventListener('click', function () { if (S && S.my_case) dialogDone[S.my_case.id] = true; $('msg-dialog').classList.add('hidden'); });
$('btn-end').addEventListener('click', function () { stopAlarmSound(); stopGps(true); location.href = 'logout.php'; });
document.querySelectorAll('#gps-seg [data-gps]').forEach(function (b) {
    b.addEventListener('click', function () {
        if (b.getAttribute('data-gps') === 'real') startGps(); else stopGps();
        render();
    });
});
$('btn-follow').addEventListener('click', function () { followMe = true; this.classList.add('on'); render(); });
$('btn-center').addEventListener('click', function () {
    followMe = false; $('btn-follow').classList.remove('on');
    if (tmap) { var pts = []; var pos = interpPos(S.unit); if (pos) pts.push(pos); if (S.my_case) pts.push([S.my_case.prop_lat, S.my_case.prop_lng]); (S.all_units || []).forEach(function (x) { var xp = interpPos(x); if (xp) pts.push(xp); }); if (pts.length) tmap.fitBounds(pts, { padding: [30, 30] }); }
});
$('btn-sound').addEventListener('click', function () { SND = !SND; this.textContent = SND ? '通知音 ON' : '通知音 OFF'; if (!SND) stopAlarmSound(); else { ac(); updateSound(); } });
function syncThemeBtn() { $('btn-theme').textContent = 'テーマ ' + (document.documentElement.getAttribute('data-theme') === 'dark' ? 'ダーク' : 'ライト'); }
$('btn-theme').addEventListener('click', function () {
    var h = document.documentElement;
    var next = h.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    if (next === 'light') h.removeAttribute('data-theme'); else h.setAttribute('data-theme', 'dark');
    try { localStorage.setItem('s24t-theme', next); } catch (e) {}
    syncThemeBtn();
    if (tmap) { tmap.remove(); tmap = null; render(); }
});
(function initTheme() {
    var t = 'light';
    try { t = localStorage.getItem('s24t-theme') || 'light'; } catch (e) {}
    if (t === 'dark') document.documentElement.setAttribute('data-theme', 'dark');
    syncThemeBtn();
})();

/* 保持された設定が実GPSなら、開いた時点で自動で実GPSを開始する */
if (gpsMode === 'real') startGps();
refresh();
setInterval(refresh, 3000);