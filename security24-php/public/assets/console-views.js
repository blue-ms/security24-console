'use strict';

/* ================= ヘッダー ================= */
function renderHeader() {
    var on = !!(S && S.shift);
    var trainingShift = !!(on && S.shift.mode === 'training');
    $('btn-shift').textContent = on ? '勤務を終える' : '勤務開始';
    /* 通常（管制）モードでは「勤務を終える」を出さない（ブルーの指示）。
       訓練モードでは従来どおり表示し、速度調整も訓練モードでのみ出す（正本と同じ出し分け） */
    $('btn-shift').hidden = on && !trainingShift;
    $('speed-ctl').hidden = !trainingShift;
    $('start-overlay').hidden = on;
    var modeLabel = on && S.shift.mode === 'training' ? ' ／ 訓練モード' : '';
    $('shiftline').textContent = (on ? '勤務中' : '勤務開始前') + modeLabel + ' ／ 管制員：' + (S && S.me ? S.me.label : '—');
    var unacked = 0, ownOpen = 0;
    (S && S.cases || []).forEach(function (c) {
        if (c.state === 'closed' || isNpc(c)) return;
        if (c.state === 'new') unacked++;
        else ownOpen++;
    });
    $('led-alm').className = 'led' + (unacked > 0 ? ' on-red' : ownOpen > 0 ? ' on-amber' : '');
    /* 速度・一時停止（world と同期） */
    if (S && S.world) {
        var sp = $('speed-select');
        if (document.activeElement !== sp) sp.value = String(S.world.speed || 1);
        var paused = !!S.world.paused;
        $('btn-pause').textContent = paused ? '再開する' : '一時停止';
        $('btn-pause').setAttribute('aria-pressed', paused ? 'true' : 'false');
        $('btn-pause').classList.toggle('paused', paused);
        document.body.classList.toggle('world-paused', paused);
    }
    /* 視点セレクト（待機所一覧は勤務開始後に state から作る。訓練中は全体に固定） */
    var training = !!(S && S.shift && S.shift.mode === 'training');
    var ps = $('persp-select');
    var want = '<option value="">広域管制</option>' + (S && S.stations || []).map(function (s) {
        return '<option value="' + s.id + '">' + esc(s.name) + '</option>';
    }).join('');
    if (ps.innerHTML !== want) ps.innerHTML = want;
    var eff = training ? '' : String(perspStation || '');
    if (document.activeElement !== ps) ps.value = eff;
    ps.disabled = training || !on;
    $('persp-note').hidden = !training;
}
$('btn-shift').addEventListener('click', function () {
    ensureAudio(); // 勤務開始の押下を起点に AudioContext を初期化する
    if (S && S.shift) {
        if (!confirm('勤務を終えますか')) return;
        api({ action: 'end_shift' }).then(function (r) {
            if (!r.ok) { alert(r.error || 'エラー'); refresh(); return; }
            if (r.summary) showSummary(r.summary);
            refresh();
        }).catch(function () { alert('通信エラーが発生しました（サーバー側の logs/ に記録されます）'); });
    }
    /* 勤務が無い間は開始オーバーレイが出ているため、ここでは何もしない */
});
/* 勤務開始オーバーレイ: モード（通常／訓練）を選んでから開始する */
document.querySelectorAll('input[name="shift-mode"]').forEach(function (r) {
    r.addEventListener('change', function () {
        $('training-speed-row').hidden = document.querySelector('input[name="shift-mode"]:checked').value !== 'training';
    });
});
$('btn-start-shift').addEventListener('click', function () {
    ensureAudio();
    var modeEl = document.querySelector('input[name="shift-mode"]:checked');
    var mode = modeEl ? modeEl.value : 'normal';
    var trainSpeed = mode === 'training' ? $('training-speed').value : '';
    api({ action: 'start_shift', mode: mode }).then(function (r) {
        if (!r.ok) { alert(r.error || 'エラー'); return; }
        allPropsAt = 0; // 開始直後に全物件を取り直す
        if (trainSpeed) {
            api({ action: 'set_speed', speed: trainSpeed }).then(function () { refresh(); });
        } else {
            refresh();
        }
    }).catch(function () { alert('通信エラーが発生しました（サーバー側の logs/ に記録されます）'); });
});
$('speed-select').addEventListener('change', function () { act({ action: 'set_speed', speed: this.value }); });
$('btn-pause').addEventListener('click', function () {
    var paused = S && S.world && S.world.paused;
    act({ action: 'set_pause', paused: paused ? 0 : 1 });
});
$('btn-speech').addEventListener('click', function () {
    speechOn = !speechOn;
    this.textContent = speechOn ? '読み上げ ON' : '読み上げ OFF';
    this.setAttribute('aria-pressed', speechOn ? 'true' : 'false');
    if (!speechOn) stopSpeech(); // OFFにすると読み上げ中の音声も止める（正本と同じ）
});
$('persp-select').addEventListener('change', function () {
    perspStation = parseInt(this.value || '0', 10) || 0;
    try { localStorage.setItem('s24php_persp', String(perspStation)); } catch (e) { /* 保存できない環境では保持しない */ }
    renderAlarms(); renderProps(); renderStations();
    if (detail) renderAction(true);
});
/* 勤務終了サマリのモーダル */
function showSummary(sm) {
    var kv = function (k, v) { return '<dt>' + esc(k) + '</dt><dd>' + v + '</dd>'; };
    var joinCounts = function (obj) {
        var ks = Object.keys(obj || {});
        return ks.length ? ks.map(function (k) { return esc(k) + ' ' + obj[k] + '件'; }).join(' ／ ') : '—';
    };
    $('summary-body').innerHTML =
        '<p>' + (sm.mode === 'training' ? '訓練モード' : '通常モード') + ' ／ ' + clockOf(sm.started_at) + ' 開始' + (sm.ended_at ? ' ― ' + clockOf(sm.ended_at) + ' 終了' : '') + '</p>' +
        '<dl class="summary-kv">' +
        kv('勤務時間', fmtDur(sm.duration_sec)) +
        kv('総件数', sm.total + '件') +
        kv('処理完了', sm.closed + '件') +
        kv('予防派遣', sm.patrol + '件') +
        kv('結果別（異常有無）', joinCounts(sm.by_result)) +
        kv('種別別', joinCounts(sm.by_type)) +
        kv('担当別', (sm.by_owner || []).length ? sm.by_owner.map(function (o) { return esc(o.name) + ' ' + o.count + '件'; }).join(' ／ ') : '—') +
        kv('平均処理時間', sm.avg_handling_sec != null ? fmtDur(sm.avg_handling_sec) + '（' + sm.avg_count + '件）' : '—') +
        kv('110番通報', sm.calls110 + '件') +
        kv('119番通報', sm.calls119 + '件') +
        kv('鍵の未返納', sm.key_loans_out + '件（貸出総数 ' + sm.key_loans_total + '件）') +
        kv('施解錠の申し送り', '未完了 ' + (sm.lock_undone || 0) + '件（開いたまま ' + (sm.lock_open || 0) + '件）') +
        '</dl>';
    $('summary-overlay').hidden = false;
}
$('btn-summary-close').addEventListener('click', function () { $('summary-overlay').hidden = true; });
$('btn-sound').addEventListener('click', function () {
    soundOn = !soundOn;
    this.textContent = soundOn ? '音声 ON' : '音声 OFF';
    this.setAttribute('aria-pressed', soundOn ? 'true' : 'false');
    if (soundOn) ensureAudio();
});
function syncThemeBtn() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    $('btn-theme').textContent = dark ? 'テーマ：ダーク' : 'テーマ：ライト';
    $('btn-theme').setAttribute('aria-pressed', dark ? 'true' : 'false');
}
$('btn-theme').addEventListener('click', function () {
    var next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', next);
    try { localStorage.setItem('s24c-theme', next); } catch (e) {}
    syncThemeBtn();
    applyMapTheme();
    if (map) setTimeout(function () { map.invalidateSize(); }, 50);
});
syncThemeBtn();

/* ================= 地震情報バー（P2P地震情報・実データ表示のみ） =================
   取得失敗時はバー自体を隠す。他機能には一切影響させない。 */
function fetchQuake() {
    fetch('https://api.p2pquake.net/v2/history?codes=551&limit=1').then(function (r) { return r.json(); }).then(function (list) {
        var q = list && list[0];
        if (!q || !q.earthquake) throw new Error('no data');
        var e = q.earthquake;
        var t = String(e.time || '').replace('T', ' ').slice(0, 16);
        var hypo = (e.hypocenter && e.hypocenter.name) || '震源不明';
        var mag = e.hypocenter && e.hypocenter.magnitude != null && e.hypocenter.magnitude >= 0 ? ' M' + e.hypocenter.magnitude : '';
        var depth = e.hypocenter && e.hypocenter.depth != null && e.hypocenter.depth >= 0 ? ' 深さ約' + e.hypocenter.depth + 'km' : '';
        var scaleMap = { 10: '1', 20: '2', 30: '3', 40: '4', 45: '5弱', 50: '5強', 55: '6弱', 60: '6強', 70: '7' };
        $('quake-text').textContent = t + ' ' + hypo + mag + ' 最大震度 ' + (scaleMap[e.maxScale] || '—') + depth;
        $('quake-bar').hidden = false;
    }).catch(function () { $('quake-bar').hidden = true; });
}
fetchQuake();
setInterval(fetchQuake, 5 * 60 * 1000);

setInterval(function () {
    var d = new Date(nowSrv() * 1000);
    $('clock').textContent = clockOf(nowSrv());
    var days = ['日', '月', '火', '水', '木', '金', '土'];
    $('dateline').textContent = d.getFullYear() + '年' + (d.getMonth() + 1) + '月' + d.getDate() + '日（' + days[d.getDay()] + '）';
    /* 検索経過（search_at 起点）を1秒時計で更新する */
    document.querySelectorAll('.search-elapsed-live').forEach(function (el) {
        var at = parseInt(el.getAttribute('data-search-at') || '0', 10);
        if (at) el.textContent = fmtDur(nowSrv() - at);
    });
}, 500);

/* ================= 表示切替 ================= */
var viewHints = {
    alarms: '対応中アラームを中心に表示しています',
    grid: '物件リストを表示しています',
    detail: '物件詳細を表示しています',
    map: '地図を表示しています',
    stations: '待機所・隊員を表示しています',
    ops: '管制員を表示しています',
    op: '管制員詳細を表示しています',
    locks: '施解錠リストを表示しています',
    keys: '鍵状況一覧を表示しています',
    station: '待機所詳細を表示しています',
    case: '案件詳細を表示しています（記録閲覧用）'
};
function setView(v) {
    view = v;
    $('console-main').setAttribute('data-view', view);
    document.querySelectorAll('.view-btn').forEach(function (x) { x.setAttribute('aria-pressed', x.id === 'view-' + view ? 'true' : 'false'); });
    $('view-hint').textContent = viewHints[view] || '';
    if (view === 'map') { ensureMap(); if (map) setTimeout(function () { map.invalidateSize(); renderMap(); zoomToSelection(); }, 60); }
}
document.querySelectorAll('.view-btn').forEach(function (b) {
    b.addEventListener('click', function () { setView(b.id.replace('view-', '')); });
});
document.querySelectorAll('[data-collapse]').forEach(function (b) {
    b.addEventListener('click', function () {
        var p = $(b.getAttribute('data-collapse'));
        var collapsed = p.classList.toggle('collapsed');
        b.textContent = collapsed ? '開く' : '閉じる';
        b.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    });
});
$('area-filter').addEventListener('change', function () { areaFilter = this.value; renderProps(); renderStations(); });
$('alarm-only-btn').addEventListener('click', function () {
    alarmOnly = !alarmOnly;
    this.setAttribute('aria-pressed', alarmOnly ? 'true' : 'false');
    renderProps();
    renderStations();
});

/* ================= アラームリスト ================= */
function stepsHtml(a) {
    var stepIdxMap = { 'new': 0, 'claimed': 1, 'dispatched': 2, 'arrived': 2, 'searching': 3, 'reported': 4, 'closed': 5 };
    var labels = ['確', '指', '着', '報', '処'];
    var idx = stepIdxMap[a.state] || 0;
    var out = '';
    for (var i = 0; i < labels.length; i++) {
        var cls = 'step';
        if (i < idx) cls += ' done';
        else if (i === idx) cls += ' now';
        out += '<span class="' + cls + '">' + labels[i] + '</span>';
        if (i < labels.length - 1) out += '<span class="arr">›</span>';
    }
    return out;
}
[['tab-new', 'new'], ['tab-handling', 'handling'], ['tab-done', 'done']].forEach(function (pair) {
    $(pair[0]).addEventListener('click', function () { tab = pair[1]; renderAlarms(); });
});
$('scope-own').addEventListener('click', function () { handlingAll = false; renderAlarms(); });
$('scope-all').addEventListener('click', function () { handlingAll = true; renderAlarms(); });

function renderAlarms() {
    if (!S) return;
    var cntNew = 0, cntOwn = 0, cntAll = 0, done = 0;
    (S.cases || []).forEach(function (c) {
        if (c.state === 'closed') { done++; return; }
        if (isNpc(c)) { cntAll++; return; }
        if (c.state === 'new') { cntNew++; }
        else { cntOwn++; cntAll++; }
    });
    $('cnt-new').textContent = cntNew;
    $('cnt-handling').textContent = handlingAll ? cntAll : cntOwn;
    $('cnt-done').textContent = done;
    $('scope-row').hidden = tab !== 'handling';
    $('tab-handling-sub').textContent = handlingAll ? '全体' : '自身の受け持ち';
    $('tab-handling').setAttribute('aria-label', handlingAll ? '対応中（全体）' : '対応中（自身の受け持ち）');
    $('scope-own').setAttribute('aria-pressed', handlingAll ? 'false' : 'true');
    $('scope-all').setAttribute('aria-pressed', handlingAll ? 'true' : 'false');
    [['tab-new', 'new'], ['tab-handling', 'handling'], ['tab-done', 'done']].forEach(function (pair) {
        $(pair[0]).setAttribute('aria-selected', tab === pair[1] ? 'true' : 'false');
    });
    var listEl = $('alarm-list');
    var keepScroll = listEl.scrollTop;
    if (!S.shift) {
        listEl.innerHTML = '<div class="empty-note">勤務が開始されていません。「勤務開始」を押してください。</div>';
        return;
    }
    var list = (S.cases || []).filter(function (c) {
        if (!inPersp(c)) return false; // 待機所視点では管轄（prop_station_id 一致）の案件だけ出す
        if (tab === 'new') return !isNpc(c) && c.state === 'new';
        if (tab === 'handling') {
            if (c.state === 'closed' || c.state === 'new') return false;
            if (isNpc(c)) return handlingAll;
            return true;
        }
        return c.state === 'closed';
    });
    if (!list.length) {
        listEl.innerHTML = '<div class="empty-note">' +
            (tab === 'done' ? 'まだ完了したアラームはありません（全体）。' :
             tab === 'handling' ? (handlingAll ? '現在、対応中（全体）のアラームはありません。' : '現在、対応中（自身の受け持ち）のアラームはありません。') :
             '現在、未対応のアラームはありません。') + '</div>';
        return;
    }
    listEl.innerHTML = list.map(function (c) {
        var elapsedMin = Math.max(0, Math.floor((nowSrv() - c.created_at) / 60));
        /* 他管制員の担当案件: 担当者名入りのチップ＋「音響停止済み」（自卓では鳴らない事実）。
           二重警報で自卓でも緊急音が鳴っている間だけ「鳴動中」を出す */
        var ownerHtml = '';
        if (isNpc(c)) {
            var foreignRinging = c.is_double && !c.silenced && foreignDoubleSince[c.id] && (nowSrv() - foreignDoubleSince[c.id] <= 30);
            ownerHtml = '<span class="owner-chip">他管制員担当：' + esc(c.owner_name || '') + '</span>' +
                (c.state !== 'closed' ? (foreignRinging ? '<span class="step ringing">鳴動中</span>' : '<span class="step silenced">音響停止済み</span>') : '');
        }
        var badge = '';
        if (c.state !== 'closed' && !isNpc(c)) {
            badge += c.silenced ? '<span class="step silenced">音響停止済み</span>' : '<span class="step ringing">鳴動中</span>';
        }
        if (c.has_notice && c.state !== 'closed') badge += '<span class="step notice">事前連絡あり</span>';
        if (c.state === 'searching') badge += '<span class="step searching">検索中</span>';
        if (c.is_double) badge += '<span class="step double">二重警報</span>';
        var zt = esc(c.zone_name || '') + '（' + esc(c.type_label) + (c.detail ? '：' + esc(c.detail) : '') + (c.is_double ? '／二重警報' : '') + '）';
        return '<button class="alarm' + (c.state === 'new' && !isNpc(c) ? ' unacked' : '') + (isNpc(c) ? ' other-op' : '') + (selCase === c.id ? ' sel' : '') + '" data-alarm="' + c.id + '">' +
            '<span class="r1"><span class="code mono">受付 ' + c.reception_no + '</span><span class="pname">' + esc(c.prop_name) + '</span>' +
            '<span class="etime mono">' + (c.state === 'closed' ? '完了' : '経過 ' + elapsedMin + '分') + '</span></span>' +
            '<span class="sig sig-' + esc(c.type) + '"><span>' + zt + '</span><span class="ztime mono">' + hmOf(c.created_at) + ' 発報</span></span>' +
            '<span class="steps">' + stepsHtml(c) + ownerHtml + badge + '</span>' +
            (c.unit_label ? '<span class="steps"><span class="step">' + esc(c.unit_label) + '</span></span>' : '') +
            '</button>';
    }).join('');
    listEl.querySelectorAll('[data-alarm]').forEach(function (el) {
        el.addEventListener('click', function () {
            clearPropSel();
            selCase = parseInt(el.getAttribute('data-alarm'), 10);
            var c = (S.cases || []).find(function (x) { return x.id === selCase; });
            if (c) logCaseId = c.id;
            renderAlarms(); loadDetail(selCase, false);
            $('view-detail').click(); // 事案を選んだら詳細画面へ飛ぶ（ブルーの指示）
        });
    });
    listEl.scrollTop = keepScroll;
}

/* ================= 物件グリッド／ゾーン詳細 ================= */
function propCases() {
    var byProp = {};
    (S.cases || []).forEach(function (c) {
        if (!byProp[c.prop_name]) byProp[c.prop_name] = [];
        byProp[c.prop_name].push(c);
    });
    return byProp;
}
function renderProps() {
    if (!S) return;
    var sel = $('area-filter');
    var areas = [];
    allProps.forEach(function (p) { if (areas.indexOf(p.area) < 0) areas.push(p.area); });
    if (!areas.length) (S.cases || []).forEach(function (c) { if (areas.indexOf(c.prop_area) < 0) areas.push(c.prop_area); });
    areas.sort();
    var cur = sel.value;
    var wantOpts = '<option value="">全エリア</option>' + areas.map(function (a) { return '<option value="' + esc(a) + '"' + (a === cur ? ' selected' : '') + '>' + esc(a) + '</option>'; }).join('');
    if (sel.innerHTML !== wantOpts) sel.innerHTML = wantOpts;
    var persp = effPersp();
    var shown = allProps.filter(function (p) {
        if (persp && p.station_id !== persp) return false;
        if (areaFilter && p.area !== areaFilter) return false;
        if (custFilter && String(p.cust_no || '').indexOf(custFilter) < 0) return false;
        if (alarmOnly && !p.active_case_id) return false;
        return true;
    });
    $('pf-count').textContent = S.shift ? '該当 ' + shown.length + '件' : '';
    $('sr-summary').textContent = S.shift ? '全物件（properties）を表示' + (persp ? ' ／ 拠点の待機所の管轄のみ' : '') : '—';
    $('prop-grid').innerHTML = shown.map(function (p) {
        var active = p.active_case_id ? (S.cases || []).find(function (c) { return c.id === p.active_case_id; }) : null;
        var otherOnly = !!(active && isNpc(active));
        var sr = p.active_case_id ? (otherOnly ? { cls: 'sr-other', label: '他管制員対応中' } : { cls: 'sr-alarm', label: '発報中' })
            : p.sr === 'part' ? { cls: 'sr-part', label: '一部警戒' }
            : p.sr === 'off' ? { cls: 'sr-off', label: '解除' }
            : { cls: 'sr-armed', label: '警戒中' };
        return '<button class="prop' + (otherOnly ? ' other-op' : '') + (selPropId === p.id ? ' sel' : '') + '" data-prop-id="' + p.id + '">' +
            '<span class="r1"><span class="pname">' + esc(p.name) + '</span><span class="sr ' + sr.cls + '">' + sr.label + '</span></span>' +
            '<span class="meta"><span>' + esc(p.area) + '</span><span class="mono">' + esc(p.cust_no) + '</span>' +
            (p.has_key ? '<span>鍵 ' + esc(p.key_label || '') + '</span>' : '<span>鍵なし</span>') +
            (p.lock_contract ? '<span>施解錠契約</span>' : '') +
            '<span>発報履歴 ' + p.alarm_count + '件</span>' +
            (p.active_case_id ? '<span>' + esc(p.active_type_label || '') + '（' + stateLabel(p.active_state) + '）</span>' : '') +
            (active && active.owner_name ? '<span class="owner-meta">担当：' + esc(active.owner_name) + '</span>' : '') +
            (active && active.unit_label ? '<span>隊員：' + esc(active.unit_label) + '</span>' : '') +
            '</span></button>';
    }).join('') || '<div class="empty-note">表示する物件はありません</div>';
    $('prop-grid').querySelectorAll('[data-prop-id]').forEach(function (el) {
        el.addEventListener('click', function () {
            selPropId = parseInt(el.getAttribute('data-prop-id'), 10);
            propDetail = null;
            renderProps(); renderZone();
            loadPropertyDetail(selPropId);
            $('view-detail').click(); // 物件一覧で選んだら詳細画面へ飛ぶ（ブルーの指示）
        });
    });
}
$('cust-filter').addEventListener('input', function () { custFilter = this.value.trim(); renderProps(); });
function clearPropSel() { selPropId = null; propDetail = null; }
function loadPropertyDetail(id) {
    api({ action: 'property_detail', property_id: id }).then(function (r) {
        if (!r.ok || selPropId !== id) return;
        propDetail = r;
        renderZone();
    }).catch(function () { /* 物件詳細の取得失敗は他機能に影響させない */ });
}
function renderZone() {
    var box = $('zone-detail');
    /* 物件詳細ビュー: property_detail のゾーン状態と発報履歴を出す */
    if (propDetail && propDetail.property) {
        var p = propDetail.property;
        $('zone-sub').textContent = p.name;
        var rows = (propDetail.zone_states || []).map(function (z, i) {
            var st = z.active ? '<span class="zstat alm">発報中</span>'
                : z.count > 0 ? '発報履歴あり（' + z.count + '件・最終 ' + (z.last_at ? hmOf(z.last_at) : '—') + '）'
                : '履歴なし';
            return '<tr><td class="mono">' + pad2(i + 1) + '</td><td>' + esc(z.name) + '</td><td>' + esc(z.sensor || '') + '</td><td>' + st + '</td></tr>';
        }).join('');
        box.innerHTML = '<div class="detail-title">' + esc(p.name) + '</div>' +
            '<div class="detail-sub">' + esc(p.area) + ' ' + esc(p.addr) + ' ／ 顧客番号 <span class="mono">' + esc(p.cust_no) + '</span> ／ 物件コード <span class="mono">' + esc(p.code) + '</span> ／ 号機 ' + esc(p.machine_no) + ' ／ 鍵 ' + (p.has_key ? esc(p.key_label) : 'なし') +
            ' ／ 警戒 ' + (p.sr === 'part' ? '一部警戒' : p.sr === 'off' ? '解除' : '警戒中') + (p.night_disarm ? '（一時解除）' : '') + '</div>' +
            '<div class="detail-sub">緊急連絡先：' + esc(p.ec_name || '') + (p.ec_phone ? ' ／ <span class="mono">' + esc(p.ec_phone) + '</span>' : '') + '</div>' +
            '<table class="ztable"><thead><tr><th>番号</th><th>ゾーン</th><th>センサー</th><th>状態</th></tr></thead><tbody>' + rows + '</tbody></table>' +
            '<div class="station-sec-head">鍵の貸出記録（この物件・新しい順）</div><div class="hist-list">' +
            ((propDetail.key_loans || []).map(function (kl) {
                return '<div class="hist-item"><span class="r1"><span class="rt mono">' + hmOf(kl.out_at) + '</span><span class="htitle">' + esc(kl.key_label) + '</span><span class="hstate">' + (kl.back_at ? '返納済み' : '貸出中') + '</span></span>' +
                    '<span class="hmeta">' + esc(kl.borrower || kl.unit_label || '') + (kl.back_at ? ' ／ 返納 ' + hmOf(kl.back_at) : '') + '</span></div>';
            }).join('') || '<p class="hint">この物件の鍵の貸出記録はまだありません</p>') + '</div>' +
            '<div class="station-sec-head">発報履歴（この物件・新しい順）</div><div class="hist-list">' +
            ((propDetail.history || []).map(function (x) {
                return '<button class="hist-item' + (isNpc(x) ? ' other-op' : '') + (recordCaseId === x.id ? ' sel' : '') + '" data-hist="' + x.id + '"><span class="r1"><span class="rt mono">' + hmOf(x.created_at) + '</span><span class="htitle">' + esc(x.type_label) + '</span><span class="hstate">' + stateLabel(x.state) + '</span></span>' +
                    '<span class="hmeta">' + esc(x.zone_name) + (x.record_result ? ' ／ 異常有無：' + esc(x.record_result) : '') + (isNpc(x) ? ' ／ 担当：' + esc(x.owner_name || '') : '') + '</span></button>';
            }).join('') || '<p class="hint">この物件の発報履歴はまだありません</p>') + '</div>';
        box.querySelectorAll('[data-hist]').forEach(function (el) {
            el.addEventListener('click', function () { openCaseRecord(parseInt(el.getAttribute('data-hist'), 10)); });
        });
        return;
    }
    if (selPropId) { $('zone-sub').textContent = '物件詳細を取得中'; box.innerHTML = '<p class="hint" style="margin:0">物件詳細を取得しています。</p>'; return; }
    if (!detail) { $('zone-sub').textContent = '物件を選択'; return; }
    $('zone-sub').textContent = detail.prop_name;
    var rows2 = (detail.zones || []).map(function (z, i) {
        var alm = z.name === detail.zone_name || z.name === detail.double_zone_name;
        /* 点検状況: 隊員が端末で点検した結果は報告の下書きに逐次保存されているので、
           検索中でもここでライブに読める（ブルーの確認への対応。従来は発報の有無だけだった） */
        var chk = detail.report && detail.report.zones ? detail.report.zones[i] : null;
        var chkTxt;
        if (!chk) chkTxt = (detail.state === 'arrived' || detail.state === 'searching') ? '未点検' : '―';
        else if (chk.result === '異常あり') chkTxt = '異常あり' + (chk.detail ? '（' + esc(chk.detail) + (chk.cause ? '／原因：' + esc(chk.cause) : '') + '）' : '');
        else if (chk.result === '誤報') chkTxt = '誤報' + (chk.cause ? '（原因：' + esc(chk.cause) + '）' : '');
        else chkTxt = esc(chk.result || '');
        return '<tr><td class="mono">' + pad2(i + 1) + '</td><td>' + esc(z.name) + '</td><td>' + esc(z.sensor || '') + '</td>' +
            '<td class="zstat ' + (alm && detail.state !== 'closed' ? 'alm' : '') + '">' + (alm ? '発報' : '—') + '</td>' +
            '<td>' + chkTxt + '</td></tr>';
    }).join('');
    box.innerHTML = '<table class="ztable"><thead><tr><th>番号</th><th>ゾーン</th><th>センサー</th><th>状態</th><th>点検状況</th></tr></thead><tbody>' + rows2 + '</tbody></table>';
}

/* ================= 待機所・隊員 ================= */
/* ================= 管制員一覧 ================= */
/* 待機所カードと同じ形式で出す（ブルーの指示）: 1人1カード、担当中の
   案件は待機所カードの隊員LEDと同じ並びで色ドットにする。担当の最大値
   （キャパ）は表示しない */
function renderOps() {
    var box = $('ops-list');
    if (!box) return;
    var list = (S && S.controllers) || [];
    $('ops-summary').textContent = list.length ? ('管制員 ' + list.length + '名') : '—';
    if (!list.length) { box.innerHTML = '<div class="empty-note">管制員がいません</div>'; return; }
    /* 常勤／応援は順序やグループで分けず、各カードにタグで付ける
       （ブルーの指示。NPC管制員=常勤、人間管制員=応援） */
    box.innerHTML = list.map(function (c) {
        var mine = S.me && c.label === S.me.label;
        var sel = selOp && selOp.kind === c.kind && selOp.label === c.label;
        var open = (S.cases || []).filter(function (a) { return a.state !== 'closed' && a.owner_kind === c.kind && a.owner_name === c.label; });
        return '<button type="button" class="station-card ops-card' + (sel ? ' sel' : '') + '" data-op-kind="' + c.kind + '" data-op-label="' + esc(c.label) + '">' +
            '<span class="r1"><span class="sname">' + esc(c.label) + '</span>' +
            '<span class="kind-chip ' + (c.kind === 'npc' ? 'jokin' : 'ouen') + '">' + (c.kind === 'npc' ? '常勤' : '応援') + '</span>' +
            (mine ? '<span class="hub-chip">自卓</span>' : '') + '</span>' +
            '<span class="meta">' +
            (c.open ? '<span class="lv-resp">担当中 ' + c.open + '件</span>' : '<span>担当中 0件</span>') +
            '<span>完了 ' + c.closed + '件</span></span>' +
            '<span class="oleds"><span class="olabel">案件</span>' + open.map(function (a) {
                return '<span class="zled ' + (a.state === 'claimed' ? 'alm-other' : 'trb') + '" title="' + esc('受付 ' + a.reception_no + ' ' + a.prop_name + '（' + a.type_label + '）') + '"></span>';
            }).join('') + '</span></button>';
    }).join('');
    box.querySelectorAll('[data-op-kind]').forEach(function (el) {
        el.addEventListener('click', function () {
            selOp = { kind: el.getAttribute('data-op-kind'), label: el.getAttribute('data-op-label') };
            renderOps(); renderOpDetail(); setView('op');
        });
    });
}

/* 管制員詳細（待機所詳細と同じ独立画面）: その管制員の対応中と完了履歴。
   履歴の項目を選ぶと案件詳細（記録閲覧）へ進む */
function renderOpDetail() {
    var box = $('op-detail');
    if (!box || !S || !selOp) return;
    var mine = S.me && selOp.label === S.me.label;
    $('op-detail-sub').textContent = selOp.label;
    var own = (S.cases || []).filter(function (a) { return a.owner_kind === selOp.kind && a.owner_name === selOp.label; });
    var open = own.filter(function (a) { return a.state !== 'closed'; });
    var done = own.filter(function (a) { return a.state === 'closed'; });
    /* 完了の総数はサーバー集計（管制員一覧の値）を正とする。手元の案件は
       完了分が直近300件までのため、履歴リストの母数とは別に扱う */
    var ctrl = (S.controllers || []).find(function (c) { return c.kind === selOp.kind && c.label === selOp.label; });
    var doneTotal = ctrl ? ctrl.closed : done.length;
    var item = function (c) {
        return '<button class="hist-item" data-hist="' + c.id + '"><span class="r1"><span class="rt mono">' + hmOf(c.created_at) + '</span><span class="htitle">' + esc(c.prop_name) + '</span><span class="hstate">' + stateLabel(c.state) + '</span></span>' +
            '<span class="hmeta">' + esc(c.type_label) + ' ／ 受付 ' + c.reception_no + '</span></button>';
    };
    box.innerHTML = '<div class="btnrow" style="margin-bottom:8px"><button class="btn" id="op-back">管制員一覧へ戻る</button></div>' +
        '<div class="detail-title">' + esc(selOp.label) + '</div>' +
        '<div class="detail-sub">' + (selOp.kind === 'npc' ? '常勤管制員' : '応援管制員') + (mine ? '（自卓）' : '') + ' ／ 担当中 ' + open.length + '件 ／ 完了 ' + doneTotal + '件</div>' +
        '<div class="station-sec-head">対応中</div><div class="hist-list">' +
        (open.map(item).join('') || '<p class="hint">対応中の案件はありません</p>') + '</div>' +
        '<div class="station-sec-head">完了履歴</div><div class="hist-list">' +
        (done.slice(0, 30).map(item).join('') || '<p class="hint">完了した案件はまだありません</p>') +
        (done.length > 30 ? '<p class="hint">直近30件のみ表示</p>' : '') + '</div>';
    box.querySelectorAll('[data-hist]').forEach(function (el) {
        el.addEventListener('click', function () { openCaseRecord(parseInt(el.getAttribute('data-hist'), 10)); });
    });
    var back = $('op-back');
    if (back) back.addEventListener('click', function () { setView('ops'); });
}

/* ================= 施解錠リスト（計画業務） ================= */
function renderLocks() {
    var box = $('locks-list');
    if (!box) return;
    var list = (S && S.lock_duties) || [];
    var open = 0, pending = 0;
    list.forEach(function (d) { if (d.state === 'unlocked') open++; if (d.state === 'pending') pending++; });
    $('locks-summary').textContent = list.length ? (list.length + '件（解錠済み ' + open + '件／未送付 ' + pending + '件）') : '—';
    var sendAll = $('locks-send-all');
    if (sendAll) sendAll.disabled = pending === 0;
    if (!list.length) { box.innerHTML = '<p class="hint" style="margin:0">本日の施解錠リストはありません。</p>'; return; }
    var stateNames = { pending: '未送付', sent: '送付済み', unlocked: '解錠済み', done: '施錠済み' };
    /* 解錠・施錠は実際に処理した時刻を添える（ブルーの指示 2026-12-26） */
    var stateText = function (d) {
        if (d.state === 'unlocked') return '解錠済み' + (d.unlock_done_at ? ' ' + hmOf(d.unlock_done_at) : '');
        if (d.state === 'done') return '施錠済み' + (d.lock_done_at ? ' ' + hmOf(d.lock_done_at) : '');
        return stateNames[d.state] || d.state;
    };
    /* リストは待機所単位で扱う（ブルーの指示 2026-12-25）: 待機所ごとにまとめて
       表示し、待機所単位の一括送付もできるようにする（全体の一括送付は従来どおり） */
    var groups = [], byStation = {};
    list.forEach(function (d) {
        var g = byStation[d.station_id];
        if (!g) { g = { sid: d.station_id, name: d.station_name || '―', items: [], pending: 0 }; byStation[d.station_id] = g; groups.push(g); }
        g.items.push(d);
        if (d.state === 'pending') g.pending++;
    });
    var h = '<table class="ztable"><tr><th>解錠</th><th>施錠</th><th>物件</th><th>場所</th><th>状態</th><th>送付</th><th>解錠担当</th><th>施錠担当</th><th></th></tr>';
    groups.forEach(function (g) {
        h += '<tr class="lock-grp"><td colspan="9">' + esc(g.name) + ' ― ' + g.items.length + '件' +
            (g.pending ? ' <button class="btn" data-send-station="' + g.sid + '">この待機所の未送付を送付（' + g.pending + '件）</button>' : '') + '</td></tr>';
        g.items.forEach(function (d) {
            h += '<tr><td>' + hmOf(d.unlock_at) + '</td><td>' + hmOf(d.lock_at) + '</td><td>' + esc(d.prop_name) + '</td><td>' + esc(d.place) + '</td>' +
                '<td>' + stateText(d) + '</td><td>' + esc(d.sent_by || '—') + '</td>' +
                '<td>' + esc(d.unlock_unit || '—') + '</td><td>' + esc(d.lock_unit || '—') + '</td>' +
                '<td>' + (d.state === 'pending' ? '<button class="btn" data-send="' + d.id + '">送付</button>' : '') + '</td></tr>';
        });
    });
    box.innerHTML = h + '</table>';
    box.querySelectorAll('[data-send]').forEach(function (el) {
        el.addEventListener('click', function () { act({ action: 'send_lock_duty', duty_id: el.getAttribute('data-send') }); });
    });
    box.querySelectorAll('[data-send-station]').forEach(function (el) {
        el.addEventListener('click', function () { act({ action: 'send_lock_station', station_id: el.getAttribute('data-send-station') }); });
    });
}
var locksSendAllBtn = $('locks-send-all');
if (locksSendAllBtn) locksSendAllBtn.addEventListener('click', function () { act({ action: 'send_lock_all' }); });

/* ================= 鍵状況一覧（別画面。ブルーの指示 2026-12-26） =================
   以前は対応パネルの中に出していた鍵の受領状況を、専用のビューへ移した */
function renderKeys() {
    var box = $('keys-list');
    if (!box) return;
    var loans = (S && S.key_loans) || [];
    var out = loans.filter(function (l) { return !l.back_at; });
    $('keys-summary').textContent = loans.length ? ('未返納 ' + out.length + '件／貸出総数 ' + loans.length + '件') : '—';
    if (!loans.length) { box.innerHTML = '<p class="hint" style="margin:0">鍵の貸出記録はありません。</p>'; return; }
    var row = function (l) {
        return '<div class="term-msg">' + (l.back_at ? '<span>返納済</span> ' : '<span class="tm-kind">貸出中</span> ') +
            esc(l.prop_name || '') + ' ／ 鍵 ' + esc(l.key_label || '') + '<br>' +
            esc(l.station_name || '') + ' ／ ' + esc(l.borrower || '') + '（記録：' + esc(l.unit_label || '') + '）<br>' +
            '貸出 ' + clockOf(l.out_at) + (l.back_at ? ' ／ 返納 ' + clockOf(l.back_at) : '') + '</div>';
    };
    var h = '';
    if (out.length) h += '<div class="station-sec-head">貸出中（未返納 ' + out.length + '件）</div>' + out.map(row).join('');
    var back = loans.filter(function (l) { return l.back_at; });
    if (back.length) h += '<div class="station-sec-head">返納済</div>' + back.map(row).join('');
    box.innerHTML = h;
}

function renderStations() {
    if (!S) return;
    var persp = effPersp();
    var sts = (S.stations || []).filter(function (s) { return !persp || s.id === persp; });
    /* 管轄内発報＝この待機所の管轄物件の未完了案件数／対応中＝この待機所の隊員が対応中の案件数。別々に数える */
    var jurisOf = function (s) { return (S.cases || []).filter(function (c) { return c.state !== 'closed' && c.prop_station_id === s.id; }).length; };
    /* 「発報中のみ」を押したら待機所一覧も、管轄内に発報がある待機所だけに絞る（ブルーの指示。物件リストと同じトグル） */
    if (alarmOnly) sts = sts.filter(function (s) { return jurisOf(s) > 0; });
    $('station-summary').textContent = S.shift ? sts.length + 'か所' : '—';
    $('station-grid').innerHTML = sts.map(function (s) {
        var units = (S.units || []).filter(function (u) { return u.station_id === s.id; });
        var resp = units.filter(function (u) { return u.case_id; }).length;
        var juris = jurisOf(s);
        return '<button class="station-card' + (selStation === s.id ? ' sel' : '') + '" data-station="' + s.id + '">' +
            '<span class="r1"><span class="sname">' + esc(s.name) + '</span></span>' +
            '<span class="meta"><span>' + esc(s.area) + '</span><span>物件 ' + s.prop_count + '件</span><span>隊員 ' + s.unit_count + '名（待機中 ' + s.standby_count + '）</span>' +
            '<span class="lv-juris">管轄内発報 ' + juris + '件</span>' +
            (resp ? '<span class="lv-resp">対応中 ' + resp + '件</span>' : '') + '</span>' +
            '<span class="oleds"><span class="olabel">隊員</span>' + units.map(function (u) {
                return '<span class="zled ' + (u.status === 'standby' ? 'ok' : u.status === 'offduty' ? 'offduty' : 'trb') + '" title="' + esc(u.label + '：' + unitStatusLabel(u.status)) + '"></span>';
            }).join('') + '</span></button>';
    }).join('') || '<div class="empty-note">' + (!S.shift ? '勤務が開始されていません' : (alarmOnly ? '発報中の待機所はありません' : '待機所がありません')) + '</div>';
    $('station-grid').querySelectorAll('[data-station]').forEach(function (el) {
        el.addEventListener('click', function () { selStation = parseInt(el.getAttribute('data-station'), 10); renderStations(); renderStationDetail(); setView('station'); });
    });
    renderStationDetail();
}
function renderStationDetail() {
    var box = $('station-detail');
    if (!S || !selStation) return;
    var s = (S.stations || []).find(function (x) { return x.id === selStation; });
    if (!s) return;
    $('station-detail-sub').textContent = s.name;
    var units = (S.units || []).filter(function (u) { return u.station_id === s.id; });
    var recent = (S.cases || []).filter(function (c) {
        return units.some(function (u) { return u.label === c.unit_label; });
    }).slice(0, 8);
    box.innerHTML = '<div class="btnrow" style="margin-bottom:8px"><button class="btn" id="station-back">待機所一覧へ戻る</button></div>' +
        '<div class="detail-title">' + esc(s.name) + '</div><div class="detail-sub">' + esc(s.area) + ' ／ 管轄物件 ' + s.prop_count + '件</div>' +
        '<div class="station-sec-head">隊員名簿</div>' +
        (units.map(function (u) {
            var cc = u.case_id ? (S.cases || []).find(function (x) { return x.id === u.case_id; }) : null;
            /* 交通事故の隊は「活動不可」として、復帰までの目安時間つきで表示する（正本と同じ） */
            var statHtml = u.status === 'accident'
                ? '<span class="ustat accident">活動不可（復帰まで約' + Math.max(0, Math.ceil(((u.busy_until || nowSrv()) - nowSrv()) * (S.world ? S.world.speed : 1) / 60)) + '分）</span>'
                : '<span class="ustat">' + unitStatusLabel(u.status) + '</span>';
            return '<div class="unit-card"><div class="r1"><span class="uname">' + esc(u.label) + '</span><span>' + (u.kind === 'human' ? '応援隊員' : '常勤隊員') + '</span>' + statHtml + '</div>' +
                (cc ? '<div>対応先: ' + esc(cc.prop_name) + ' ― ' + esc(cc.type_label) + '</div>' : '') + '</div>';
        }).join('') || '<p class="hint">隊員がいません</p>') +
        '<div class="station-sec-head">直近で対応した案件</div><div class="hist-list">' +
        (recent.map(function (c) {
            return '<button class="hist-item' + (isNpc(c) ? ' other-op' : '') + '" data-hist="' + c.id + '"><span class="r1"><span class="rt mono">' + hmOf(c.created_at) + '</span><span class="htitle">' + esc(c.prop_name) + '</span><span class="hstate">' + stateLabel(c.state) + '</span></span>' +
                '<span class="hmeta">' + esc(c.type_label) + (isNpc(c) ? ' ／ 担当：' + esc(c.owner_name || '') : '') + '</span></button>';
        }).join('') || '<p class="hint">この待機所の隊員が対応した案件はまだありません</p>') + '</div>';
    box.querySelectorAll('[data-hist]').forEach(function (el) {
        el.addEventListener('click', function () { openCaseRecord(parseInt(el.getAttribute('data-hist'), 10)); });
    });
    var back = $('station-back');
    if (back) back.addEventListener('click', function () { setView('stations'); });
}
