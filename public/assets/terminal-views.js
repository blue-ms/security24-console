'use strict';

/* ================= 共通描画 ================= */
function showView(v) {
    view = v;
    ['menu', 'case', 'map', 'position', 'history'].forEach(function (x) {
        $('view-' + x).classList.toggle('hidden', x !== v);
    });
    $('btn-back').classList.toggle('hidden', v === 'menu');
    if (v !== 'map' && tmap) { tmap.remove(); tmap = null; mapMarkers = []; }
    if (v === 'history') loadHistory();
    render();
}
function loadHistory() {
    if (histLoading) return;
    histLoading = true; histData = null;
    if (view === 'history' && S) renderHistory();
    api({ action: 'my_history' }).then(function (r) {
        histLoading = false;
        if (r.ok) histData = r;
        if (view === 'history' && S) renderHistory();
    }).catch(function () { histLoading = false; if (view === 'history' && S) renderHistory(); });
}
function render() {
    if (!S) return;
    $('app').classList.remove('hidden');
    var u = S.unit, c = S.my_case;
    $('sb-unit').textContent = u ? u.label : '―';
    $('sb-officer').textContent = S.me ? S.me.name : '―';
    var st = u ? (STATE_LABEL[u.status] || u.status) : '―';
    $('sb-state').textContent = st;
    var led = $('sb-led');
    led.className = 'led' + (c && !c.msg_viewed ? ' alarm' : (u && u.status !== 'standby' ? ' busy' : ''));
    $('sb-gps').textContent = u ? (gpsMode === 'real' ? 'GPS 実測' : 'GPS シミュレーション') : 'GPS ―';
    var posSub = $('menu-pos-sub'); if (posSub) posSub.textContent = gpsMode === 'real' ? '実GPS' : 'シミュレーション';
    // メニューのバッジとバナー
    $('badge-case').classList.toggle('hidden', !(c && !c.msg_viewed));
    var kb = $('badge-keys'), koc = S.keys_out_count || 0;
    if (kb) { kb.textContent = koc; kb.classList.toggle('hidden', !(koc > 0)); }
    var banner = $('menu-case-banner');
    if (c) {
        banner.classList.remove('hidden');
        banner.innerHTML = '<span class="mcb-type">' + esc(c.type_label) + '</span>' +
            '<span class="mcb-name">' + esc(c.prop_name) + '</span>' +
            '<span class="mcb-sub">' + esc(c.prop_area || '') + ' ／ ' + esc(CASE_STATE_LABEL[c.state] || c.state) + '</span>';
    } else { banner.classList.add('hidden'); banner.innerHTML = ''; }
    var wait = $('menu-wait-note');
    if (!S.shift) { wait.textContent = '勤務が開始されていません。管制卓で勤務が開始されると端末が使えます。'; wait.classList.remove('hidden'); }
    else if (!u) { wait.textContent = '隊員登録が確認できません。再ログインしてください。'; wait.classList.remove('hidden'); }
    else { wait.classList.add('hidden'); wait.textContent = ''; }
    // 受信ダイアログ
    var dlg = $('msg-dialog');
    if (c && !c.msg_viewed && !dialogDone[c.id]) {
        $('msg-dialog-case').textContent = c.type_label + ' ― ' + c.prop_name;
        dlg.classList.remove('hidden');
    } else { dlg.classList.add('hidden'); }
    /* 入力欄にフォーカスがある間は、その画面の再描画を止める（ブルーの指摘:
       3秒ポーリングの再描画で入力欄が作り直され、モバイルのキーボードが引っ込んでしまうため。
       下書き自体は保持されるが、フォーカスとキーボードは守れないので描画ごと止める） */
    if (view === 'case') { if (!viewHasEditableFocus('view-case')) keepScroll('#view-case .siglog', renderCase); }
    if (view === 'map') { renderMap(); keepScroll('#units-list', renderUnits); }
    if (view === 'position') renderGps();
    if (view === 'history') keepScroll('#hist', renderHistory);
    // シート内の入力欄にフォーカスがある間は、ポーリング再描画で入力を消さない
    if (currentSheet && !sheetHasFocus()) renderSheet();
}
function viewHasEditableFocus(id) {
    var a = document.activeElement, v = $(id);
    return !!(a && v && v.contains(a) && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT'));
}
function sheetHasFocus() {
    var a = document.activeElement, ov = $('sheet-overlay');
    return !!(a && ov && ov.contains(a) && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT'));
}
setInterval(function () { $('sb-clock').textContent = hmOf(nowSrv()); }, 1000);

/* ================= 事案詳細テーブル（レガシー版 detailTable） ================= */
function detailTable(c) {
    var alarmed = zoneList(c).filter(function (z) { return z.alarmed; });
    var rows = [
        ['発報メッセージ', c.msg_viewed ? '<span class="conf">確認済み</span>' : '<span class="unconf">未確認</span>'],
        ['種別', esc(c.type_label)],
        ['略称名称', esc(c.prop_name)],
        ['所在地', esc((c.prop_area ? c.prop_area + ' ' : '') + (c.prop_addr || ''))],
        ['発生日時', esc(dateOf(c.created_at) + ' ' + hmOf(c.created_at))],
        ['警備情報', esc(c.type_label) + '／' + alarmed.map(function (z) { return esc(z.name) + '（' + esc(z.sensor) + '）'; }).join('、') + (c.detail ? ' ― ' + esc(c.detail) : '') + (c.ec_center ? '／防災センター常駐' : '')],
        ['号機番号', esc(c.machine_no || '')],
        ['受付番号', esc(c.reception_no)],
        ['出動区分', c.type === 'patrol' ? '予防派遣' : '緊急出動'],
        ['現在状況', esc(CASE_STATE_LABEL[c.state] || c.state)],
        ['担当管制員', esc(c.owner_name || '―')]
    ];
    return '<div class="dtable">' + rows.map(function (r) {
        return '<div class="drow"><div class="dk">' + r[0] + '</div><div class="dv">' + r[1] + '</div></div>';
    }).join('') + '</div>';
}
function stepsHtml(activeIdx, isPatrol) {
    var steps = isPatrol ? ['予防派遣', '移動中', '現着', '点検中', '帰投'] : ['指令', '出動', '現着', '検索', '報告・帰投'];
    return '<div class="steps">' + steps.map(function (s, i) {
        return '<div class="st' + (i < activeIdx ? ' done' : (i === activeIdx ? ' now' : '')) + '">' + s + '</div>';
    }).join('') + '</div>';
}
function zoneList(c) {
    var zs = (c.zones || []).map(function (z) {
        return { name: z.name, sensor: z.sensor, alarmed: z.name === c.zone_name };
    });
    if (c.is_double && c.double_zone_name) zs.push({ name: c.double_zone_name, sensor: '追加発報', alarmed: true });
    return zs;
}
function checkedZones(c) { return (c.report && c.report.zones) || {}; }
function detailPool(c) {
    if (c.type === 'patrol') return window.S24_POOLS.patrolDetail;
    return window.S24_POOLS.detail[c.type_label] || window.S24_POOLS.detail['侵入警報'];
}
function causePool(result) { return result === '誤報' ? window.S24_POOLS.falseCause : window.S24_POOLS.cause; }

/* ゾーン点検（レガシー版 zonesHtml）: 確定済みは事実表示、未点検は「点検」ボタン。
   点検パネル内の異常有無・内容・原因は全て未選択から隊員が選ぶ。 */
function zonesHtml(c) {
    var pool = detailPool(c), checked = checkedZones(c);
    return zoneList(c).map(function (z, i) {
        var sel = checked[String(i)], done = !!(sel && sel.result);
        var factCls = !done ? '' : (sel.result === '異常なし' ? 'ok' : (sel.result === '誤報' ? 'false' : 'bad'));
        var factTxt = !done ? '' : (sel.result === '異常あり' ? '異常あり：' + esc(sel.detail || '') + (sel.cause ? '（原因：' + esc(sel.cause) + '）' : '')
            : (sel.result === '誤報' ? '誤報（原因：' + esc(sel.cause || '') + '）' : '異常なし'));
        /* 確定済みのゾーンにも「修正」ボタンを置く（報告を送るまで直せる。ブルーの指示） */
        var right = inspecting === i ? '<span class="zfact" style="color:var(--ink-dim)">選択中</span>'
            : done ? '<span class="zfact ' + factCls + '">' + factTxt + '</span> <button type="button" data-zone-edit="' + i + '">修正</button>'
                : '<button type="button" data-zone="' + i + '">点検</button>';
        var row = '<div class="zone-item' + (z.alarmed ? ' alarmed' : '') + '"><div><div class="zname">' + esc(z.name) +
            (z.alarmed ? '（発報）' : '') + '</div><div class="zsensor">' + esc(z.sensor) + '</div></div>' + right + '</div>';
        if (inspecting !== i) return row;
        var pr = pending.result, detail = '';
        var segBtn = function (v, cls) { return '<button type="button" data-inspect-result="' + v + '"' + (pr === v ? ' class="' + cls + '"' : '') + '>' + v + '</button>'; };
        if (pr === '異常あり') {
            detail = '<label class="flabel" for="zone-detail">異常の内容（必須）</label>' +
                '<select id="zone-detail"><option value="">（未選択）</option>' +
                pool.map(function (d) { return '<option value="' + esc(d) + '"' + (pending.detail === d ? ' selected' : '') + '>' + esc(d) + '</option>'; }).join('') + '</select>';
        }
        if (pr === '異常あり' || pr === '誤報') {
            detail += '<label class="flabel" for="zone-cause">原因（必須）</label>' +
                '<select id="zone-cause"><option value="">（未選択）</option>' +
                causePool(pr).map(function (d) { return '<option value="' + esc(d) + '"' + (pending.cause === d ? ' selected' : '') + '>' + esc(d) + '</option>'; }).join('') + '</select>';
        }
        var canConfirm = !!pr && (pr === '異常なし' || ((pr !== '異常あり' || !!pending.detail) && !!pending.cause));
        var needTxt = pr === '異常あり' ? '異常有無と異常の内容・原因' : (pr === '誤報' ? '異常有無と原因' : '異常有無');
        var panel = '<div class="zone-inspect"><div class="zi-title">異常有無（必須）</div>' +
            '<div class="seg" role="group" aria-label="異常有無">' + segBtn('異常なし', 'on-ok') + segBtn('異常あり', 'on-bad') + segBtn('誤報', 'on-false') + '</div>' +
            detail +
            '<div class="btn-row"><button class="btn primary" id="btn-inspect-confirm" type="button"' + (canConfirm ? '' : ' disabled') + '>' + (done ? '修正を確定' : '点検を確定') + '</button>' +
            '<button class="btn ghost" id="btn-inspect-cancel" type="button">やめる</button></div>' +
            (canConfirm ? '' : '<p class="note">' + needTxt + 'を選ぶと確定できます。</p>') + '</div>';
        return row + panel;
    }).join('');
}
/* 現場報告の選択が揃っているか（異常有無は必須。異常ありは内容・原因、
   誤報は原因が必須。異常なしは追加選択なし） */
function reportSelValid(sel) {
    if (!sel || !sel.result) return false;
    if (sel.result === '異常あり') return !!sel.detail && !!sel.cause;
    if (sel.result === '誤報') return !!sel.cause;
    return sel.result === '異常なし';
}
function reportReady(c, summaryVal) {
    var checked = checkedZones(c);
    var all = zoneList(c).every(function (z, i) { var s = checked[String(i)]; return s && s.result; });
    return all && !!String(summaryVal || '').trim() && reportSelValid(reportSel[c.id]);
}
/* 現場報告: 概要に加え、異常有無・内容・原因を隊員本人が選ぶ（常に未選択から） */
function reportHtml(c) {
    var checked = checkedZones(c), zs = zoneList(c);
    var all = zs.every(function (z, i) { var s = checked[String(i)]; return s && s.result; });
    var summary = summaryMemo[c.id] != null ? summaryMemo[c.id] : '';
    if (!reportSel[c.id]) reportSel[c.id] = { result: '', detail: '', cause: '' };
    var sel = reportSel[c.id];
    var ready = all && !!summary.trim() && reportSelValid(sel);
    var note = !all ? '<p class="note">全ゾーンの点検が終わると報告できます。</p>'
        : (!summary.trim() ? '<p class="note">概要を入力すると報告できます。</p>'
            : (!reportSelValid(sel) ? '<p class="note">異常有無（異常ありの場合は内容・原因、誤報の場合は原因）を選ぶと報告できます。</p>' : ''));
    var opt = function (v, cur) { return '<option value="' + esc(v) + '"' + (cur === v ? ' selected' : '') + '>' + esc(v) + '</option>'; };
    var html = '<label class="flabel" for="rep-summary">概要（必須）</label>' +
        '<textarea id="rep-summary">' + esc(summary) + '</textarea>' +
        '<label class="flabel" for="rep-result">異常有無（必須）</label>' +
        '<select id="rep-result"><option value="">（未選択）</option>' +
        ['異常あり', '異常なし', '誤報'].map(function (v) { return opt(v, sel.result); }).join('') + '</select>';
    if (sel.result === '異常あり') {
        html += '<label class="flabel" for="rep-detail">異常の内容（必須）</label>' +
            '<select id="rep-detail"><option value="">（未選択）</option>' +
            detailPool(c).map(function (v) { return opt(v, sel.detail); }).join('') + '</select>' +
            '<label class="flabel" for="rep-cause">原因（必須）</label>' +
            '<select id="rep-cause"><option value="">（未選択）</option>' +
            (window.S24_POOLS.cause || []).map(function (v) { return opt(v, sel.cause); }).join('') + '</select>';
    } else if (sel.result === '誤報') {
        html += '<label class="flabel" for="rep-cause">原因（必須）</label>' +
            '<select id="rep-cause"><option value="">（未選択）</option>' +
            (window.S24_POOLS.falseCause || []).map(function (v) { return opt(v, sel.cause); }).join('') + '</select>';
    }
    html += '<button class="btn primary" id="btn-report" type="button"' + (ready ? '' : ' disabled') + '>現場報告を送信</button>' + note;
    return html;
}
function siglogHtml(c) {
    if (!c.signals || !c.signals.length) return '';
    return '<h2 style="margin-top:12px">信号履歴</h2><div class="siglog">' + c.signals.map(function (s) {
        return '<div class="s-row"><span class="at mono">' + clockOf(s.at) + '</span><span>' + esc(s.text) + '</span></div>';
    }).join('') + '</div>';
}

/* 帰投中: 進捗と「帰所完了」ボタン（現着と同じ85%／実GPSルール。ブルーの指示で新設） */
function returningHtml(u) {
    var p = Math.floor(unitProgress(u) * 100);
    var canDone = gpsMode === 'real' || p >= 85;
    return '<div class="progress"><div style="width:' + p + '%"></div></div>' +
        '<div class="kv"><span class="k">待機所まで</span><span class="v">' + (u.to_lat != null ? fmtDist(havKm(u.lat, u.lng, u.to_lat, u.to_lng)) : '―') + '／移動 ' + p + '%</span></div>' +
        (S.next_case ? '<div class="kv"><span class="k">帰所後の転戦</span><span class="v">' + esc(S.next_case.prop_name) + '（' + esc(S.next_case.type_label) + '）</span></div>' : '') +
        '<button class="btn primary" id="btn-arrive-home" type="button"' + (canDone ? '' : ' disabled') + '>帰所完了' + (canDone ? '' : '（移動中）') + '</button>' +
        '<p class="note">待機所までの移動が85%以上進むと帰所完了できます（実GPSの場合はいつでも帰所完了できます）。</p>';
}
function bindArriveHome() {
    var b = $('btn-arrive-home');
    if (b) b.addEventListener('click', function () { act({ action: 'arrive_home', gps_mode: gpsMode }); });
}

/* ================= 施解錠（計画業務） =================
   リストはコンソールから送付され、出向・現着・作業完了・帰所完了は
   案件と同じ手動フローで隊員が進める（ブルーの指示 2026-12-25） */
function renderDuty(area) {
    var u = S.unit;
    var d = (S.lock_duties || []).filter(function (x) { return x.id === u.duty_id; })[0];
    var phaseLabel = u.duty_phase === 'lock' ? '施錠' : '解錠';
    var html = '<section class="card"><h2>施解錠 ― ' + phaseLabel + '</h2>';
    if (d) {
        html += '<div class="prop-name">' + esc(d.prop_name) + '</div>' +
            '<div class="kv"><span class="k">場所</span><span class="v">' + esc(d.place || '') + '</span></div>' +
            '<div class="kv"><span class="k">所在地</span><span class="v">' + esc(d.prop_addr || '') + '</span></div>' +
            '<div class="kv"><span class="k">解錠</span><span class="v">' + hmOf(d.unlock_at) + '</span></div>' +
            '<div class="kv"><span class="k">施錠</span><span class="v">' + hmOf(d.lock_at) + '</span></div>' +
            '<div class="kv"><span class="k">鍵</span><span class="v">' + (d.has_key === 0 ? 'なし' : 'あり（出向時に持出）') + '</span></div>';
    }
    if (u.status === 'dutyout') {
        var p = Math.floor(unitProgress(u) * 100);
        var canArr = gpsMode === 'real' || p >= 85;
        html += '<div class="progress"><div style="width:' + p + '%"></div></div>' +
            '<div class="kv"><span class="k">現在地から</span><span class="v">' + (u.to_lat != null ? fmtDist(havKm(u.lat, u.lng, u.to_lat, u.to_lng)) : '―') + '／移動 ' + p + '%</span></div>' +
            '<button class="btn primary" id="btn-duty-arrive" type="button"' + (canArr ? '' : ' disabled') + '>現着' + (canArr ? '' : '（移動中）') + '</button>' +
            '<p class="note">物件までの移動が85%以上進むと現着できます（実GPSの場合はいつでも現着できます）。</p>';
    } else if (u.status === 'onscene') {
        html += '<button class="btn primary" id="btn-duty-done" type="button">' + phaseLabel + '完了</button>';
    } else if (u.status === 'returning') {
        html += returningHtml(u);
    }
    html += '</section>';
    area.innerHTML = html;
    var ba = $('btn-duty-arrive');
    if (ba) ba.addEventListener('click', function () { act({ action: 'duty_arrive', gps_mode: gpsMode }); });
    var bd = $('btn-duty-done');
    if (bd) bd.addEventListener('click', function () { act({ action: 'duty_done' }); });
    bindArriveHome();
}

/* ================= 事案処置 ================= */
function renderCase() {
    var area = $('case-area'); if (!area) return;
    var c = S.my_case;
    $('case-detail-head').classList.toggle('hidden', caseSel === null);
    if (caseSel !== null) return renderCaseOverview(area);
    if (!S.shift || !S.unit) { area.innerHTML = '<section class="card"><h2>発報一覧</h2><p class="empty">勤務が開始されていません。</p></section>'; return; }
    if (!c && S.unit.duty_id) return renderDuty(area);
    if (!c) return renderCaseIdle(area);
    var u = S.unit, isPatrol = c.type === 'patrol';
    // 未確認: 発報メッセージ受信バナー
    if (!c.msg_viewed) {
        area.innerHTML = '<div class="alarm-banner"><div class="ab-head"><span class="ab-type">発報メッセージ</span>' +
            '<span class="ab-time mono">' + hmOf(c.created_at) + ' 受信</span></div>' +
            '<div class="prop-name">' + esc(c.prop_name) + '</div>' +
            '<p style="margin:8px 0 0">未確認の発報メッセージがあります。</p>' +
            '<button class="btn danger" id="btn-show-msg" type="button">発報メッセージを表示</button>' +
            '<button class="btn ghost" id="btn-silence" type="button">音響停止</button></div>';
        $('btn-show-msg').addEventListener('click', function () { ac(); act({ action: 'view_case' }); });
        $('btn-silence').addEventListener('click', function () { silenced[c.id] = true; stopAlarmSound(); });
        return;
    }
    var stepIdx = { dispatched: 1, arrived: 2, searching: 3, reported: 4 }[c.state] || 1;
    if (u.status === 'returning') stepIdx = 4;
    var html = '<section class="card"><h2>' + (isPatrol ? '予防派遣' : '対応中：' + esc(c.type_label)) + '</h2>' +
        stepsHtml(stepIdx, isPatrol) + detailTable(c) +
        /* 受令した案件の詳細からも物件情報（発報履歴）へ行けるようにする（ブルーの確認） */
        (c.property_id ? '<div class="btn-row"><button class="btn" type="button" id="btn-open-prop-own">この物件の詳細を見る</button></div>' : '');
    if (c.is_double && c.double_zone_name) {
        html += '<div class="dbl-panel"><div class="dbl-title">二重警報（追加発報）</div><div>' +
            esc(c.double_zone_name) + 'が追加発報しました。追加ゾーンも通常のゾーンと同じく点検でき、結果は現場報告に含まれます。</div></div>';
    }
    if (c.notice) {
        html += '<div class="dbl-panel" style="border-color:var(--amber);background:var(--amber-bg)"><div class="dbl-title" style="color:var(--amber)">事前連絡</div><div>' +
            esc(c.notice.title || '') + ' ― ' + esc(c.notice.from || '') + '<br>' + esc(c.notice.body || '') + '</div></div>';
    }
    if (u.status === 'keyout') {
        /* 鍵の出納中（ブルーの指示）: 出納が終わるまで出発しない。鍵のない物件はその旨を出す。
           状態名と重なる説明文は置かない */
        html += (c.prop_has_key === 0
                ? '<div class="kv"><span class="k">鍵</span><span class="v">なし</span></div>'
                : (c.prop_code ? '<div class="kv"><span class="k">鍵</span><span class="v">K-' + esc(String(c.prop_code).slice(-4)) + '</span></div>' : ''));
    } else if (u.status === 'enroute') {
        var p = Math.floor(unitProgress(u) * 100);
        /* 正本 mobile.html と同じ: 実GPSの場合は進行度に関係なくいつでも現着できる。
           シミュレーション位置では移動が85%以上進んでから */
        var canArr = gpsMode === 'real' || p >= 85;
        html += '<div class="progress"><div style="width:' + p + '%"></div></div>' +
            '<div class="kv"><span class="k">現在地から</span><span class="v">' + (u.from_lat != null ? fmtDist(havKm(u.lat, u.lng, c.prop_lat, c.prop_lng)) : '―') + '／移動 ' + p + '%</span></div>' +
            '<button class="btn primary" id="btn-arrive" type="button"' + (canArr ? '' : ' disabled') + '>現着' + (canArr ? '' : '（移動中）') + '</button>' +
            '<p class="note">物件までの移動が85%以上進むと現着できます（実GPSの場合はいつでも現着できます）。</p>';
    } else if (c.state === 'arrived' && !searchStarted[c.id]) {
        html += '<button class="btn primary" id="btn-search" type="button">' + (isPatrol ? '点検開始' : '検索開始') + '</button>';
    } else if (c.state === 'arrived' || c.state === 'searching') {
        html += '<h2 style="margin-top:12px">' + (isPatrol ? '点検ゾーン' : '検索ゾーン') + '</h2>' + zonesHtml(c) + reportHtml(c);
    } else if (c.state === 'reported') {
        if (c.report) {
            html += '<div class="report-box" style="margin-top:10px"><b>現場報告</b> ― ' + esc(c.report.result || '') +
                (c.report.detail ? '（' + esc(c.report.detail) + '）' : '') + (c.report.cause ? '／原因：' + esc(c.report.cause) : '') +
                '<br>' + esc(c.report.summary || '') + '</div>';
        }
        if (isPatrol) {
            html += '<p class="note" style="color:var(--green);font-weight:700">現場報告を送信しました。</p>' +
                '<button class="btn primary" id="btn-return" type="button">帰投する</button>';
        } else if (u.status === 'returning') {
            html += returningHtml(u);
        } else if (c.report_approved_at) {
            /* 承認されたら端末から帰投できる（ブルーの指示: 承認されないと帰投できない） */
            html += '<p class="note" style="color:var(--green);font-weight:700">現場報告が承認されました（' + esc(c.report_approved_by || '') + '）。</p>' +
                '<button class="btn primary" id="btn-return-self" type="button">帰投する</button>';
        } else {
            html += '<p class="note">現場報告を送信しました。管制員の承認を待っています（承認されるまで帰投できません）。</p>';
        }
    } else if (u.status === 'returning') {
        html += returningHtml(u);
    }
    if (c.called110) html += '<div class="called">110通報済み' + (c.called110_by ? '（' + esc(c.called110_by) + '）' : '') + '</div>';
    else html += '<button class="btn btn-110" id="btn-call110" type="button">110番通報</button>';
    if (c.called119) html += '<div class="called">119通報済み' + (c.called119_by ? '（' + esc(c.called119_by) + '）' : '') + '</div>';
    else html += '<button class="btn btn-119" id="btn-call119" type="button">119番通報</button>';
    html += siglogHtml(c) + '</section>';
    area.innerHTML = html;
    bindCaseButtons(c);
}
function bindCaseButtons(c) {
    var bind = function (id, fn) { var el = $(id); if (el) el.addEventListener('click', fn); };
    bind('btn-open-prop-own', function () { propSel = c.property_id; propDetail = null; openSheet('property'); loadPropDetail(propSel); });
    bind('btn-arrive', function () { act({ action: 'arrive', gps_mode: gpsMode }); });
    bind('btn-search', function () { searchStarted[c.id] = true; render(); });
    bind('btn-return', function () { act({ action: 'return_home' }).then(function () { caseSel = null; }); });
    bind('btn-return-self', function () { act({ action: 'return_self' }); });
    bind('btn-arrive-home', function () { act({ action: 'arrive_home', gps_mode: gpsMode }); });
    bind('btn-call110', function () { act({ action: 'call110' }); });
    bind('btn-call119', function () { act({ action: 'call119' }); });
    bind('btn-report', function () {
        var ta = $('rep-summary'); if (ta) summaryMemo[c.id] = ta.value;
        var sel = reportSel[c.id] || { result: '', detail: '', cause: '' };
        if (!sel.result) { alert('現場報告の異常有無を選んでください'); return; }
        if (sel.result === '異常あり' && (!sel.detail || !sel.cause)) { alert('異常の内容と原因を選んでください'); return; }
        if (sel.result === '誤報' && !sel.cause) { alert('誤報の原因を選んでください'); return; }
        api({
            action: 'submit_report', summary: (summaryMemo[c.id] || '').trim(),
            sel_result: sel.result,
            sel_detail: sel.result === '異常あり' ? (sel.detail || '') : '',
            sel_cause: (sel.result === '異常あり' || sel.result === '誤報') ? (sel.cause || '') : ''
        }).then(function (r) {
            if (!r.ok) { alert(r.error || 'エラー'); return; }
            playReportCall(S.unit ? S.unit.label : '');
            refresh();
        }).catch(function () { alert('通信エラーが発生しました（サーバー側の logs/ に記録されます）'); });
    });
    var saveSummary = function () { var t = $('rep-summary'); if (t) summaryMemo[c.id] = t.value; };
    var rr = $('rep-result');
    if (rr) rr.addEventListener('change', function () { saveSummary(); reportSel[c.id] = { result: this.value, detail: '', cause: '' }; render(); });
    var rd = $('rep-detail');
    if (rd) rd.addEventListener('change', function () { saveSummary(); if (!reportSel[c.id]) reportSel[c.id] = { result: '', detail: '', cause: '' }; reportSel[c.id].detail = this.value; render(); });
    var rc = $('rep-cause');
    if (rc) rc.addEventListener('change', function () { saveSummary(); if (!reportSel[c.id]) reportSel[c.id] = { result: '', detail: '', cause: '' }; reportSel[c.id].cause = this.value; render(); });
    var ta = $('rep-summary');
    if (ta) ta.addEventListener('input', function () { summaryMemo[c.id] = this.value; var b = $('btn-report'); if (b) b.disabled = !reportReady(c, this.value); });
    document.querySelectorAll('[data-zone]').forEach(function (b) {
        b.addEventListener('click', function () { inspecting = parseInt(b.getAttribute('data-zone'), 10); pending = { result: '', detail: '', cause: '' }; render(); });
    });
    /* 修正: 確定済みの内容を初期値にして点検パネルを開き直す（確定で上書き保存される） */
    document.querySelectorAll('[data-zone-edit]').forEach(function (b) {
        b.addEventListener('click', function () {
            var idx = parseInt(b.getAttribute('data-zone-edit'), 10);
            var cur = checkedZones(c)[String(idx)] || {};
            inspecting = idx;
            pending = { result: cur.result || '', detail: cur.detail || '', cause: cur.cause || '' };
            render();
        });
    });
    document.querySelectorAll('[data-inspect-result]').forEach(function (b) {
        b.addEventListener('click', function () { pending.result = b.getAttribute('data-inspect-result'); pending.detail = ''; pending.cause = ''; render(); });
    });
    var zd = $('zone-detail'); if (zd) zd.addEventListener('change', function () { pending.detail = this.value; render(); });
    var zc = $('zone-cause'); if (zc) zc.addEventListener('change', function () { pending.cause = this.value; render(); });
    bind('btn-inspect-cancel', function () { inspecting = -1; pending = { result: '', detail: '', cause: '' }; render(); });
    bind('btn-inspect-confirm', function () {
        var idx = inspecting, cur = { result: pending.result, detail: pending.detail, cause: pending.cause };
        inspecting = -1; pending = { result: '', detail: '', cause: '' };
        act({ action: 'check_zone', zone_idx: idx, result: cur.result || '', detail: cur.detail || '', cause: cur.cause || '' });
    });
}
/* 待機中（自分の事案なし）: 予防派遣の行き先選択＋管轄内の事案一覧 */
function renderCaseIdle(area) {
    /* 案件が閉じた後も帰投中なら、帰所完了ボタンをここに出す。
       帰投中からも予防派遣に出られる（ブルーの指示）ため、巡回点検のボタンも併せて出す */
    if (S.unit && S.unit.status === 'returning' && !patrolPick) {
        area.innerHTML = '<section class="card"><h2>帰投中</h2>' + returningHtml(S.unit) +
            '<button class="btn" id="btn-patrol" type="button">予防派遣（巡回点検）</button></section>';
        bindArriveHome();
        $('btn-patrol').addEventListener('click', function () { patrolPick = true; patrolDest = ''; render(); });
        return;
    }
    if (patrolPick) {
        var sel = (S.area_properties || []).filter(function (p) { return String(p.id) === String(patrolDest); })[0] || null;
        var html = '<section class="card"><h2>予防派遣 ― 行き先の選択</h2>' +
            '<p style="margin:0">巡回点検の行き先は自分で選択してください。未選択では出動できません。</p>' +
            '<label class="flabel" for="patrol-dest">行き先（物件）</label>' +
            '<select id="patrol-dest"><option value="" disabled' + (sel ? '' : ' selected') + '>選択してください</option>' +
            (S.area_properties || []).map(function (p) {
                return '<option value="' + p.id + '"' + (sel && sel.id === p.id ? ' selected' : '') + '>' + esc(p.name) + ' ― ' + esc(p.addr) + '</option>';
            }).join('') + '</select>';
        if (sel) html += '<div class="kv" style="margin-top:8px"><span class="k">所在地</span><span class="v">' + esc(sel.addr) + '</span></div>';
        html += '<button class="btn primary" id="btn-patrol-go" type="button"' + (sel ? '' : ' disabled') + '>この物件へ予防派遣で出動</button>' +
            '<button class="btn ghost" id="btn-patrol-cancel" type="button">キャンセル</button></section>';
        area.innerHTML = html;
        $('patrol-dest').addEventListener('change', function () { patrolDest = this.value; render(); });
        $('btn-patrol-go').addEventListener('click', function () { ac(); act({ action: 'preventive', property_id: patrolDest }).then(function () { patrolDest = ''; patrolPick = false; }); });
        $('btn-patrol-cancel').addEventListener('click', function () { patrolPick = false; patrolDest = ''; render(); });
        return;
    }
    var html = '<section class="card"><h2>待機中</h2>' +
        '<p style="margin:0">管制からの指令を待っています。担当エリア：' + esc(S.station_name || '') + '（' + (S.area_properties || []).length + '物件）</p>' +
        '<button class="btn" id="btn-patrol" type="button">予防派遣（巡回点検）</button></section>';
    /* 発報一覧は「管内／全体」の切り替え式（デフォルトは管内。ブルーの指示） */
    html += '<section class="card"><h2>発報一覧</h2>' +
        '<div class="seg" role="group" aria-label="発報一覧の範囲" style="margin-bottom:8px">' +
        '<button type="button" id="scope-area"' + (caseListScope === 'area' ? ' class="on"' : '') + '>管内</button>' +
        '<button type="button" id="scope-all"' + (caseListScope === 'all' ? ' class="on"' : '') + '>全体</button></div>' +
        caseListHtml(caseListScope === 'all' ? (S.all_cases || []) : (S.area_cases || []), caseListScope === 'all') + '</section>';
    area.innerHTML = html;
    $('btn-patrol').addEventListener('click', function () { patrolPick = true; patrolDest = ''; render(); });
    $('scope-area').addEventListener('click', function () { caseListScope = 'area'; render(); });
    $('scope-all').addEventListener('click', function () { caseListScope = 'all'; render(); });
    bindCaseList(area);
}
function caseListHtml(list, markJurisdiction) {
    if (!list.length) return '<p class="empty">発報はありません。</p>';
    var myStation = S.unit ? S.unit.station_id : null;
    return list.map(function (x) {
        var juris = markJurisdiction && x.prop_station_id != null && myStation != null
            ? (x.prop_station_id === myStation ? ' ／ 管轄内' : ' ／ 管轄外') : '';
        return '<button type="button" class="case-item" data-open-case="' + x.id + '"><span class="ci-top"><span class="ci-type">' + esc(x.type_label) + '</span>' +
            (x.is_double ? '<span class="ci-dbl">二重警報</span>' : '') + '</span>' +
            '<span class="ci-name">' + esc(x.prop_name) + '</span>' +
            '<span class="ci-sub">' + esc(dateOf(x.created_at) + ' ' + hmOf(x.created_at)) + ' ／ ' + esc(CASE_STATE_LABEL[x.state] || x.state) +
            (x.owner_name ? ' ／ ' + esc(x.owner_name) : '') + (x.unit_label ? ' ／ ' + esc(x.unit_label) : '') + ' ／ 受付番号 ' + x.reception_no + juris + '</span></button>';
    }).join('');
}
function bindCaseList(scope) {
    scope.querySelectorAll('[data-open-case]').forEach(function (b) {
        b.addEventListener('click', function () { caseSel = parseInt(b.getAttribute('data-open-case'), 10); showView('case'); });
    });
}
/* 事案の閲覧のみ詳細（自分の担当ではない／一覧から開いた事案。管轄外も含む） */
function renderCaseOverview(area) {
    var x = (S.area_cases || []).concat(S.all_cases || []).concat(Object.values(histCaseMap)).filter(function (v) { return v.id === caseSel; })[0];
    if (!x) { caseSel = null; renderCase(); return; }
    var rows = [
        ['種別', esc(x.type_label)], ['略称名称', esc(x.prop_name)],
        ['所在地', esc(x.prop_area || '')], ['発生日時', esc(dateOf(x.created_at) + ' ' + hmOf(x.created_at))],
        ['警備情報', esc(x.type_label) + (x.detail ? ' ― ' + esc(x.detail) : '') + '／' + esc(x.zone_name || '')],
        ['受付番号', esc(x.reception_no)], ['出動区分', x.type === 'patrol' ? '予防派遣' : '緊急出動'],
        ['現在状況', esc(CASE_STATE_LABEL[x.state] || x.state)],
        ['管轄', (S.unit && x.prop_station_id != null) ? (x.prop_station_id === S.unit.station_id ? '自待機所' : '他待機所') : '―'],
        ['担当管制員', esc(x.owner_name || '―')], ['担当隊員', esc(x.unit_label || '―')]
    ];
    /* 信号履歴も事案詳細から見られるようにする（ブルーの指示）。
       一覧の要約には信号が含まれないため、開いたときにサーバーから取得する */
    var sigHtml;
    var cached = caseSignals[x.id];
    var sigs = cached && cached.state === x.state ? cached.list : null; // 状態が進んだら取り直す
    if (sigs) {
        sigHtml = sigs.length
            ? '<h2 style="margin-top:12px">信号履歴</h2><div class="siglog">' + sigs.map(function (s) {
                return '<div class="s-row"><span class="at mono">' + clockOf(s.at) + '</span><span>' + esc(s.actor ? s.actor + ' ― ' : '') + esc(s.text) + '</span></div>';
            }).join('') + '</div>'
            : '<h2 style="margin-top:12px">信号履歴</h2><p class="empty">信号履歴はありません。</p>';
    } else {
        sigHtml = '<h2 style="margin-top:12px">信号履歴</h2><p class="empty">取得中です。</p>';
        if (!caseSignalsLoading[x.id]) {
            caseSignalsLoading[x.id] = true;
            var wantId = x.id, wantState = x.state;
            api({ action: 'case_signals', case_id: wantId }).then(function (r) {
                caseSignalsLoading[wantId] = false;
                if (r.ok) { caseSignals[wantId] = { state: wantState, list: r.signals || [] }; if (caseSel === wantId && view === 'case') render(); }
            }).catch(function () { caseSignalsLoading[wantId] = false; });
        }
    }
    area.innerHTML = '<section class="card"><h2>発報詳細</h2>' +
        '<p class="note" style="margin-top:0">自分の担当ではない発報のため、閲覧のみの表示です。</p>' +
        '<div class="dtable">' + rows.map(function (r) { return '<div class="drow"><div class="dk">' + r[0] + '</div><div class="dv">' + r[1] + '</div></div>'; }).join('') + '</div>' +
        (x.property_id ? '<div class="btn-row"><button class="btn" type="button" id="btn-open-prop">この物件の詳細を見る</button></div>' : '') +
        sigHtml + '</section>';
    var bp = $('btn-open-prop');
    if (bp) bp.addEventListener('click', function () { propSel = x.property_id; propDetail = null; openSheet('property'); loadPropDetail(propSel); });
}
