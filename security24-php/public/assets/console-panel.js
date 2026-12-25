'use strict';

/* ================= 案件詳細（記録閲覧用） =================
   物件・待機所の履歴から開く、読み取り専用の記録画面。
   対応中の選択（selCase）とは独立に保持し、記録を見ても対応操作の対象は変えない */
var recordCaseId = null;
var recordDetail = null;
function openCaseRecord(id) {
    recordCaseId = id;
    recordDetail = null;
    renderCaseRecord();
    setView('case');
    api({ action: 'case_detail', case_id: id }).then(function (r) {
        if (!r.ok || recordCaseId !== id) return;
        recordDetail = r.case;
        renderCaseRecord();
    }).catch(function () { /* 取得失敗時は取得中の表示のまま（他機能に影響させない） */ });
}
function renderCaseRecord() {
    var box = $('case-record');
    if (!recordCaseId) { $('case-sub').textContent = '記録閲覧用'; return; }
    if (!recordDetail) { $('case-sub').textContent = '取得中'; box.innerHTML = '<p class="hint" style="margin:0">案件の記録を取得しています。</p>'; return; }
    var d = recordDetail;
    $('case-sub').textContent = '受付 ' + d.reception_no + ' ／ ' + d.prop_name;
    var t = function (ts) { return ts ? clockOf(ts) : '―'; };
    var rep = d.report;
    box.innerHTML =
        '<div class="detail-title">' + esc(d.type_label) + (d.detail ? '：' + esc(d.detail) : '') + (d.is_double ? '（二重警報）' : '') + '</div>' +
        '<div class="detail-sub">' + esc(d.prop_name) + ' <span class="mono">' + esc(d.prop_code) + '</span> ／ ' + esc(stateLabel(d.state)) + '</div>' +
        '<dl class="kv">' +
        '<dt>受付番号</dt><dd class="mono">' + d.reception_no + '</dd>' +
        '<dt>住所</dt><dd>' + esc(d.prop_area) + ' ' + esc(d.prop_addr) + '</dd>' +
        '<dt>顧客番号</dt><dd class="mono">' + esc(d.cust_no) + ' ／ 号機 ' + esc(d.machine_no) + '</dd>' +
        '<dt>ゾーン</dt><dd>' + esc(d.zone_name) + (d.double_zone_name ? ' ／ ' + esc(d.double_zone_name) + '（追加発報）' : '') + '</dd>' +
        '<dt>発生</dt><dd class="mono">' + t(d.created_at) + '</dd>' +
        '<dt>受信確認</dt><dd class="mono">' + t(d.claimed_at) + '</dd>' +
        '<dt>出動指令</dt><dd class="mono">' + t(d.dispatched_at) + '</dd>' +
        '<dt>現着</dt><dd class="mono">' + t(d.arrived_at) + '</dd>' +
        '<dt>報告</dt><dd class="mono">' + t(rep && rep.at ? rep.at : null) + '</dd>' +
        '<dt>処理完了</dt><dd class="mono">' + t(d.closed_at) + '</dd>' +
        '<dt>担当管制員</dt><dd>' + (d.owner_name ? esc(d.owner_name) : '未確保') + '</dd>' +
        '<dt>出動隊</dt><dd>' + (d.unit ? esc(d.unit.label) : (d.unit_label ? esc(d.unit_label) : '―')) + '</dd>' +
        '<dt>異常有無</dt><dd>' + (d.record_result ? esc(d.record_result) + (d.record_summary ? ' ／ 概要：' + esc(d.record_summary) : '') : '未入力') + '</dd>' +
        '<dt>110番通報</dt><dd>' + (d.called110 ? '済 ― ' + esc(d.called110_by || '') : 'なし') + '</dd>' +
        '<dt>119番通報</dt><dd>' + (d.called119 ? '済 ― ' + esc(d.called119_by || '') : 'なし') + '</dd>' +
        '<dt>緊急連絡先</dt><dd>' + esc(d.ec_name || '') + (d.ec_phone ? ' ／ <span class="mono">' + esc(d.ec_phone) + '</span>' : '') + '</dd>' +
        '</dl>' +
        (d.notice ? '<div class="station-sec-head">事前連絡</div><div class="notice-box"><b>' + esc(d.notice.title) + '</b>（' + esc(d.notice.from) + '／' + esc(d.notice.window) + '）<br>' + esc(d.notice.body) + '</div>' : '') +
        (rep ? '<div class="station-sec-head">現場報告</div><dl class="kv">' +
            '<dt>結果</dt><dd>' + esc(rep.result || '') + (rep.detail ? '（' + esc(rep.detail) + '）' : '') + '</dd>' +
            (rep.cause ? '<dt>原因</dt><dd>' + esc(rep.cause) + '</dd>' : '') +
            '<dt>概要</dt><dd>' + esc(rep.summary || '') + '</dd>' +
            '<dt>報告者</dt><dd>' + esc(rep.by || '') + '</dd>' +
            (d.report_approved_at ? '<dt>承認</dt><dd>' + esc(d.report_approved_by || '') + '／' + esc(dateOf(d.report_approved_at) + ' ' + clockOf(d.report_approved_at)) + '</dd>' : '') + '</dl>' : '') +
        '<div class="station-sec-head">信号履歴</div><div class="rec-sig">' +
        ((d.signals || []).map(function (s) {
            return '<div><span class="lt mono">' + clockOf(s.at) + '</span>' + esc(s.actor ? s.actor + ' ― ' : '') + esc(s.text) + '</div>';
        }).join('') || '<p class="hint">信号履歴はありません</p>') + '</div>';
}

/* ================= 対応パネル ================= */
function stepsText(a) { return stateLabel(a.state); }
function opRecordBoxHtml(c, mine) {
    var memo = formMemo[c.id] || {};
    var sel = memo.result != null ? memo.result : (c.record_result || '');
    var sum = memo.summary != null ? memo.summary : (c.record_summary || '');
    return '<div class="resolve-box">' +
        '<label for="op-result" style="display:block;font-size:12px;font-weight:700;color:var(--ink-dim);margin-top:8px">異常有無</label>' +
        '<select class="op-select" id="op-result" ' + (mine ? '' : 'disabled') + '>' +
        '<option value=""' + (sel === '' ? ' selected' : '') + '>（未入力）</option>' +
        ['異常あり', '異常なし', '誤報'].map(function (v) { return '<option value="' + v + '"' + (sel === v ? ' selected' : '') + '>' + v + '</option>'; }).join('') +
        '</select>' +
        '<label for="op-summary" style="display:block;font-size:12px;font-weight:700;color:var(--ink-dim);margin-top:8px">概要</label>' +
        '<textarea class="reason-input" id="op-summary" ' + (mine ? '' : 'disabled') + '>' + esc(sum) + '</textarea>' +
        '<div class="btnrow"><button class="btn" id="act-save-record" ' + (mine ? '' : 'disabled') + '>記録を保存</button></div></div>';
}
function propDetailHtml(c) {
    var hist = (S.cases || []).filter(function (x) { return x.prop_name === c.prop_name; });
    return '<div class="station-sec-head">物件詳細</div>' +
        '<dl class="kv">' +
        '<dt>顧客番号</dt><dd class="mono">' + esc(c.cust_no) + '</dd>' +
        '<dt>物件コード</dt><dd class="mono">' + esc(c.prop_code) + ' ／ 号機 ' + esc(c.machine_no) + '</dd>' +
        '<dt>住所</dt><dd>' + esc(c.prop_area) + ' ' + esc(c.prop_addr) + '</dd>' +
        '<dt>緊急連絡先</dt><dd>' + esc(c.ec_name || (c.ec_center ? '防災センター（24時間常駐）' : '')) + (c.ec_phone ? ' ／ <span class="mono">' + esc(c.ec_phone) + '</span>' : '') + '</dd>' +
        (c.called110 ? '<dt>110番通報</dt><dd>済 ― ' + esc(c.called110_by || '') + '</dd>' : '') +
        (c.called119 ? '<dt>119番通報</dt><dd>済 ― ' + esc(c.called119_by || '') + '</dd>' : '') +
        '</dl>' +
        '<div class="btnrow">' +
        '<button class="btn" id="act-call-ec">緊急連絡先へ電話</button>' +
        ((c.call_state === 'calling' || c.call_state === 'talking') ? '<button class="btn" id="act-hangup-ec">切る</button>' : '') +
        '<button class="btn" id="act-call110">110番通報</button>' +
        '<button class="btn" id="act-call119">119番通報</button></div>' +
        (c.call_state === 'calling' ? '<p class="hint">呼び出し中…（1分以内に応答がなければ自動で切断）</p>' : '') +
        (c.call_state === 'talking' ? '<p class="hint">通話中…。内容と結論は、会話が進んでから反映されます。</p>' : '') +
        '<div class="station-sec-head">発報履歴（この勤務分・新しい順）</div><div class="hist-list">' +
        hist.map(function (x) {
            return '<button class="hist-item' + (isNpc(x) ? ' other-op' : '') + (recordCaseId === x.id ? ' sel' : '') + '" data-hist="' + x.id + '"><span class="r1"><span class="rt mono">' + hmOf(x.created_at) + '</span><span class="htitle">' + esc(x.type_label) + '</span><span class="hstate">' + stateLabel(x.state) + '</span></span>' +
                '<span class="hmeta">' + esc(x.zone_name) + (isNpc(x) ? ' ／ 担当：' + esc(x.owner_name || '') : '') + '</span></button>';
        }).join('') + '</div>';
}
function renderAction(keepForm) {
    var el = $('action-panel');
    if (!detail) {
        el.innerHTML = '<p class="hint" style="margin:0">アラームか物件を選ぶと、ここに対応手順が出ます。</p>';
        return;
    }
    var c = detail;
    var mine = isMine(c) && c.state !== 'closed';
    var html = '';
    if (c.is_double) {
        html += '<div class="double-box"><div class="rz-head">二重警報 — 追加ゾーン発報</div>' +
            '<p>この案件の表示後に、追加で <b>' + esc(c.double_zone_name || '') + '</b> が発報し、既存の案件にゾーンを追加しました（新規アラームではありません）。' +
            (isNpc(c) ? '二重警報のため、自卓でも緊急音が鳴動中です。音響停止は担当の ' + esc(c.owner_name || '') + ' が行います（自卓では止められません）。'
                      : '二重警報の間は警報音が通常より高く・速く・大きく鳴ります（音響停止で止められます）。') + '</p></div>';
    }
    if (c.accident) {
        /* 交通事故の案内（正本 accidentBoxHtml と同じ文面）: 事故が起きた案件では、
           隊が現地へ行けなかったことと再指令が必要なことを示す */
        html += '<div class="accident-box"><div class="ab-head">交通事故 — 出動中の隊が事故を起こしました</div>' +
            '<p>出動中の隊員が移動中に交通事故を起こしたため、その隊は現地へ向かえませんでした。案件は「受信確認済み」に戻してあります。別の待機中の隊へ再指令してください。事故を起こした隊は、事故発生から30分を目安に待機所へ復帰します（待機所パネル・信号履歴で経過を確認できます）。</p></div>';
    }
    html += '<div class="detail-title">' + esc(c.type_label) + (c.detail ? '：' + esc(c.detail) : '') + (c.is_double ? '（二重警報）' : '') + '</div>' +
        '<div class="detail-sub">' + esc(c.prop_name) + ' <span class="mono">' + esc(c.prop_code) + '</span> ／ ' + esc(c.prop_area) + '</div>' +
        '<dl class="kv"><dt>発生</dt><dd class="mono">' + clockOf(c.created_at) + '（経過 ' + Math.max(0, Math.floor((nowSrv() - c.created_at) / 60)) + '分）</dd>' +
        '<dt>ゾーン</dt><dd>' + esc(c.zone_name) + (c.double_zone_name ? ' ／ ' + esc(c.double_zone_name) + '（追加発報）' : '') + '</dd>' +
        '<dt>進行</dt><dd>' + stepsText(c) + '</dd>' +
        '<dt>担当</dt><dd>' + (c.owner_name ? esc(c.owner_name) : '未確保') + '</dd>' +
        (c.unit ? '<dt>出動隊</dt><dd>' + esc(c.unit.label) + '（' + unitStatusLabel(c.unit.status) + '）</dd>' : '') +
        (c.type === 'facility' ? '<dt>事前連絡</dt><dd>' + (c.notice ? 'あり（時間帯 ' + esc(c.notice.window || '') + '・下記参照）' : 'なし') + '</dd>' : '') +
        (c.record_result ? '<dt>異常有無</dt><dd>' + esc(c.record_result) + (c.record_summary ? ' ／ 概要：' + esc(c.record_summary) : '') + '</dd>' : '') +
        '</dl>';
    if (c.notice) {
        html += '<div class="notice-box"><b>事前連絡</b> ― ' + esc(c.notice.title) + '（' + esc(c.notice.from) + '／' + esc(c.notice.window) + '）<br>' + esc(c.notice.body) + '</div>';
    }
    if (isNpc(c)) {
        /* 他の管制員の担当案件は読み取り専用: 進行はその管制員が行い、自分の操作対象にはしない */
        html += c.state === 'closed'
            ? '<p class="hint">このアラームは ' + esc(c.owner_name || '') + ' が処理完了しています。</p>'
            : '<div class="resolve-box"><div class="rz-head">他の管制員が対応中</div>' +
              '<p>この案件は ' + esc(c.owner_name || '') + ' が担当しています。自分の卓では発報音は鳴りません（音響停止扱い）。進行はアラームリストと信号履歴で確認できます。</p></div>';
        html += propDetailHtml(c);
        el.innerHTML = html;
        wirePropButtons(c, false);
        return;
    }
    if (effPersp() && c.prop_station_id !== effPersp()) {
        /* 待機所視点で管轄外の案件は表示のみ（操作ボタンを出さない） */
        html += '<div class="resolve-box"><div class="rz-head">管轄外（表示のみ）</div>' +
            '<p>この案件は、拠点に選んだ待機所の管轄外です。進行は広域管制または管轄の卓で行います。</p></div>';
        html += propDetailHtml(c);
        el.innerHTML = html;
        wirePropButtons(c, false);
        return;
    }
    if (c.state !== 'closed' && !c.silenced) {
        html += '<div class="btnrow"><button class="btn danger" id="act-silence">音響停止（この警報）</button></div>';
    } else if (c.state !== 'closed') {
        html += '<p class="hint">音響停止済み</p>';
    }
    if (c.state === 'closed') {
        html += '<p class="hint">このアラームは処理完了しています。</p>';
    } else if (c.state === 'new') {
        html += '<div class="btnrow"><button class="btn danger" id="act-ack">受信確認する</button></div>' +
            (c.has_notice ? '<p class="hint"><b>事前連絡</b>あり。受信確認後、異常有無で「誤報」を選び、概要を記録して処理完了すれば、出動なしで<b>誤報</b>として処理できます。</p>' : '');
    } else if (c.state === 'claimed') {
        if (c.type === 'set') {
            /* 未セット案件は原則出動の対象ではないが、緊急連絡先への電話が
               不通だった場合と、「退館済みでセットできない」と回答があった
               場合は出動できる（ブルーの指示 2026-12-24。NPCと同じ）。
               それ以外は警戒開始されれば自動で解消する */
            if (c.call_state === 'done' && (String(c.call_outcome || '').indexOf('電話不通') === 0 || String(c.call_outcome || '').indexOf('セットできないとの回答') >= 0)) {
                html += '<p class="hint" style="margin-bottom:2px"><b>出動指令</b> — 周辺の待機所を近い順に表示。</p>' +
                    stationDispatchHtml(c, mine);
            } else {
                html += '<p class="hint">警戒開始されれば自動で解消します。</p>';
            }
        } else {
            html += '<p class="hint" style="margin-bottom:2px"><b>出動指令</b> — 周辺の待機所を近い順に表示。</p>' +
                stationDispatchHtml(c, mine);
        }
    } else if (c.state === 'dispatched' || c.state === 'arrived') {
        html += '<p class="hint">' + esc(c.unit ? c.unit.label : '') + (c.state === 'arrived' ? ' が現着。検索に入ります。' : ' が出動中。現着の入電待ちです。') + '</p>' +
            '<div class="resolve-box"><div class="rz-head">隊員の退却</div>' +
            '<p>理由を問わず、いつでも引き返し・帰投させることができます。退却させると案件は「受信確認済み」に戻り、別の隊への再指令もできます。退却の経過は信号履歴と勤務記録に残ります。</p>' +
            '<div class="btnrow"><button class="btn" id="act-recall">退却（' + (c.state === 'arrived' ? '現地から帰投' : '引き返して帰投') + '）</button></div></div>';
    } else if (c.state === 'searching') {
        html += '<div class="search-status"><div class="ss-head"><span class="ss-label">検索中</span>' +
            (c.search_at ? '<span class="ss-elapsed">検索開始から <span class="mono search-elapsed-live" data-search-at="' + c.search_at + '">' + fmtDur(nowSrv() - c.search_at) + '</span></span>' : '') + '</div>' +
            '<p><b>' + esc(c.zone_name) + '確認中</b>。</p>' +
            '<p>' + esc(c.unit ? c.unit.label : '') + ' が検索中。終わるまで管制側から閉じる・結果を確定することはできません。</p></div>';
    } else if (c.state === 'reported') {
        /* 隊員の報告文面は対応パネルには載せない。文面は隊員報告ボックスと信号履歴で確認する */
        html += '<div class="report-box"><div class="rz-head">隊員報告を受信 — ' + esc(c.unit ? c.unit.label : '') + '</div>' +
            '<p>報告の内容は、左列の「隊員報告」ボックスと信号履歴で確認してください。</p></div>' +
            /* 現場報告の承認（ブルーの指示）: 承認するまで隊員は帰投できず、処理完了もできない */
            (c.report_approved_at
                ? '<p class="hint" style="color:var(--green);font-weight:700">現場報告は承認済みです（' + esc(c.report_approved_by || '') + '／' + clockOf(c.report_approved_at) + '）。</p>'
                : '<div class="btnrow"><button class="btn primary" id="act-approve" ' + (mine ? '' : 'disabled') + '>現場報告を承認</button></div>');
            /* 「帰投指示」ボタンは廃止（ブルーの指示）。帰投は隊員が自主的に行うものとし、
               承認後に端末の「帰投する」から隊員自身が帰投する */
    }
    /* 異常有無の入力は発報履歴の下に置く（ブルーの指示）。
       鍵の受領状況はその異常有無の上に、対応パネル内へ入れる（ブルーの指示）。
       処理完了ボタンも入力の下に続ける */
    html += propDetailHtml(c);
    html += keysBoxHtml();
    if (c.state === 'claimed' || c.state === 'dispatched' || c.state === 'arrived' || c.state === 'searching' || c.state === 'reported') {
        html += opRecordBoxHtml(c, mine);
    }
    if (c.state === 'reported' || (c.state === 'claimed' && c.type === 'set')) {
        html += '<div class="btnrow"><button class="btn primary" id="act-close">処理完了</button></div>';
    }
    el.innerHTML = html;
    wireAction(c, mine);
    wirePropButtons(c, mine);
}
function candidateUnits(c) {
    var us = (S.units || []).slice();
    us.sort(function (a, b) { return havKm(a.lat, a.lng, c.prop_lat, c.prop_lng) - havKm(b.lat, b.lng, c.prop_lat, c.prop_lng); });
    return us.slice(0, 10);
}
/* 待機所単位の出動指令ボタン「出動指令（○○待機所）」を近い順に上位3待機所ぶん並べる。
   出動指令はこのボタンだけで行う（ブルーの明示指示により、正本の隊ボタン（unit-pick）
   による個別指令は外した）。候補隊員を待機所単位に畳む考え方は正本 admin.html の
   candidateStations（周辺待機所の上位3件表示）と同じ。押すと、その待機所の最も近い
   待機中の隊へ出動指令する。待機中の隊がいない待機所はボタンを無効化する */
function stationDispatchHtml(c, mine) {
    var order = [], byStation = {};
    candidateUnits(c).forEach(function (u) {
        if (!byStation[u.station_id]) { byStation[u.station_id] = { name: u.station_name, units: [] }; order.push(u.station_id); }
        byStation[u.station_id].units.push(u);
    });
    if (!order.length) return '';
    var btns = order.slice(0, 3).map(function (sid) {
        var g = byStation[sid];
        var rep = null;
        g.units.forEach(function (u) { if (!rep && u.status === 'standby') rep = u; });
        // 待機中がいなければ帰投中の隊を転戦させる（帰投中でも別現場へ呼べる）
        if (!rep) g.units.forEach(function (u) { if (!rep && u.status === 'returning') rep = u; });
        return '<button class="btn primary" data-dispatch-station="' + (rep ? rep.id : '') + '"' + (rep && mine ? '' : ' disabled') + '>出動指令（' + esc(g.name) + '）</button>';
    }).join('');
    return '<div class="btnrow">' + btns + '</div>';
}
function wirePropButtons(c, mine) {
    var bind = function (id, fn) { var e = $(id); if (e) e.addEventListener('click', fn); };
    bind('act-call-ec', function () { act({ action: 'call_ec', case_id: c.id }); });
    bind('act-hangup-ec', function () { stopSpeech(); act({ action: 'hangup_ec', case_id: c.id }); });
    bind('act-call110', function () { act({ action: 'call110', case_id: c.id }); });
    bind('act-call119', function () { act({ action: 'call119', case_id: c.id }); });
    ['act-call-ec', 'act-call110', 'act-call119'].forEach(function (id) {
        var e = $(id);
        if (e && (!mine || c.state === 'closed')) e.disabled = true;
    });
    if ($('act-call110') && c.called110) $('act-call110').disabled = true;
    if ($('act-call119') && c.called119) $('act-call119').disabled = true;
    if ($('act-call-ec') && (c.call_state === 'calling' || c.call_state === 'talking')) $('act-call-ec').disabled = true;
    document.querySelectorAll('#action-panel [data-hist]').forEach(function (el) {
        el.addEventListener('click', function () { openCaseRecord(parseInt(el.getAttribute('data-hist'), 10)); });
    });
}
function wireAction(c, mine) {
    var bind = function (id, fn) { var e = $(id); if (e) e.addEventListener('click', fn); };
    bind('act-ack', function () {
        /* 受信確認が成功したら詳細画面へ飛ぶ（ブルーの指示） */
        ensureAudio();
        api({ action: 'claim', case_id: c.id }).then(function (r) {
            if (!r.ok) { alert(r.error || 'エラー'); refresh(); return; }
            $('view-detail').click();
            refresh();
        }).catch(function () { alert('通信エラーが発生しました（サーバー側の logs/ に記録されます）'); });
    });
    bind('act-silence', function () { act({ action: 'silence', case_id: c.id }); });
    bind('act-recall', function () { act({ action: 'recall', case_id: c.id }); });

    bind('act-approve', function () { act({ action: 'approve_report', case_id: c.id }); });
    bind('act-save-record', function () {
        var sel = $('op-result');
        act({ action: 'save_record', case_id: c.id, record_result: sel ? sel.value : '', record_summary: $('op-summary') ? $('op-summary').value : '' });
    });
    bind('act-close', function () {
        if (!confirm('処理完了しますか')) return;
        var sel = $('op-result');
        var draft = sel ? sel.value : '';
        var saved = c.record_result || '';
        if (draft && draft !== saved) {
            /* 管制員が自分で選んだ下書きを先に保存してから閉じる（自動で値は選ばない） */
            api({ action: 'save_record', case_id: c.id, record_result: draft, record_summary: $('op-summary') ? $('op-summary').value : '' }).then(function (r) {
                if (!r.ok) { alert(r.error || 'エラー'); refresh(); return; }
                act({ action: 'close_case', case_id: c.id });
            });
        } else {
            act({ action: 'close_case', case_id: c.id });
        }
    });
    document.querySelectorAll('#action-panel [data-dispatch-station]').forEach(function (b) {
        b.addEventListener('click', function () {
            var uid = b.getAttribute('data-dispatch-station');
            if (uid) act({ action: 'dispatch', case_id: c.id, unit_id: uid });
        });
    });
    var opRes = $('op-result'), opSum = $('op-summary');
    if (opRes) opRes.addEventListener('change', function () {
        formMemo[c.id] = formMemo[c.id] || {};
        formMemo[c.id].result = this.value;
    });
    if (opSum) opSum.addEventListener('input', function () {
        formMemo[c.id] = formMemo[c.id] || {};
        formMemo[c.id].summary = this.value;
    });
}

/* ================= 隊員報告 ================= */
[['report-scope-all', 'all'], ['report-scope-own', 'own'], ['report-scope-other', 'other']].forEach(function (pair) {
    $(pair[0]).addEventListener('click', function () { reportScope = pair[1]; renderReports(); });
});
function renderReports() {
    if (!S) return;
    /* 隊員報告は state.feed_reports（サーバー全体フィード）を使う。自／他は owner_name と自分の表示名の一致で振り分ける */
    var reps = (S.feed_reports || []).slice();
    reps.sort(function (a, b) { return ((b.report && b.report.at) || 0) - ((a.report && a.report.at) || 0); });
    var cnt = { all: reps.length, own: 0, other: 0 };
    reps.forEach(function (d) { if (d.owner_name === (S.me && S.me.label)) cnt.own++; else cnt.other++; });
    $('report-cnt-all').textContent = cnt.all; $('report-cnt-own').textContent = cnt.own; $('report-cnt-other').textContent = cnt.other;
    $('reports-sub').textContent = reportScope === 'all' ? '全体' : reportScope === 'own' ? '自（自分の案件）' : '他（他管制員の案件）';
    [['report-scope-all', 'all'], ['report-scope-own', 'own'], ['report-scope-other', 'other']].forEach(function (pair) {
        $(pair[0]).setAttribute('aria-pressed', reportScope === pair[1] ? 'true' : 'false');
    });
    var list = reps.filter(function (d) {
        if (reportScope === 'own') return d.owner_name === (S.me && S.me.label);
        if (reportScope === 'other') return d.owner_name !== (S.me && S.me.label);
        return true;
    });
    var html = list.slice(0, 20).map(function (d) {
        var r = d.report || {};
        var mine = d.owner_name === (S.me && S.me.label);
        return '<button class="report-item' + (mine ? '' : ' other-op') + '" data-rep="' + d.id + '"><span class="r1"><span class="mono">' + (r.at ? hmOf(r.at) : '') + '</span><b>' + esc(r.result || '報告受信') + '</b><span>' + esc(d.unit_label || r.by || '') + '</span><span>' + esc(d.prop_name) + '</span>' +
            (!mine ? '<span class="owner-chip">担当：' + esc(d.owner_name || '') + '</span>' : '') + '</span>' +
            '<span>' + esc(r.summary || '') + (r.detail ? '（' + esc(r.detail) + '）' : '') + (r.cause ? ' ／ 原因：' + esc(r.cause) : '') + (d.record_result ? ' ／ 異常有無：' + esc(d.record_result) : '') + '</span></button>';
    }).join('');
    $('report-feed').innerHTML = html || '<div class="empty-note">まだ隊員報告はありません</div>';
    $('report-feed').querySelectorAll('[data-rep]').forEach(function (el) {
        el.addEventListener('click', function () { clearPropSel(); selCase = parseInt(el.getAttribute('data-rep'), 10); renderAlarms(); loadDetail(selCase, false); });
    });
}

/* ================= 信号履歴 ================= */
$('log-mode-all').addEventListener('click', function () { logMode = 'all'; renderLog(); });
$('log-mode-case').addEventListener('click', function () { logMode = 'case'; renderLog(); });
$('log-case-select').addEventListener('change', function () { logCaseId = parseInt(this.value, 10); renderLog(); });
function renderLog() {
    if (!S) return;
    $('log-mode-all').setAttribute('aria-pressed', logMode === 'all' ? 'true' : 'false');
    $('log-mode-case').setAttribute('aria-pressed', logMode === 'case' ? 'true' : 'false');
    $('log-case-row').hidden = logMode !== 'case';
    $('log-sub').textContent = logMode === 'case' ? '案件別' : '全体・受信順';
    var sel = $('log-case-select');
    var cur = logCaseId || selCase;
    sel.innerHTML = (S.cases || []).map(function (c) {
        return '<option value="' + c.id + '"' + (cur === c.id ? ' selected' : '') + '>受付 ' + c.reception_no + ' — ' + esc(c.prop_name) + '（' + stateLabel(c.state) + (isNpc(c) ? '／' + esc(c.owner_name || '') : '／自分') + '）</option>';
    }).join('');
    var lines = [];
    if (logMode === 'case') {
        var d = cur ? detailCache[cur] : null;
        if (d && d.signals) lines = d.signals.map(function (s) { return { at: s.at, text: s.text, caseId: d.id }; });
        /* 案件別は端末と同じく古い順（下にどんどん追記される並び）。全体表示は新しい順のまま */
        lines.sort(function (a, b) { return a.at - b.at; });
    } else {
        /* 全体表示は state.feed_signals（最新200件・新しい順）を使う */
        lines = (S.feed_signals || []).map(function (s) {
            return { at: s.at, text: s.text, prop: s.prop_name, meta: '受付 ' + s.reception_no + ' ' + (s.type_label || '') };
        });
    }
    $('log').innerHTML = lines.map(function (l) {
        var phone = /電話|通報/.test(l.text) ? '<span class="log-phone-tag">電話</span>' : '';
        return '<div><span class="lt mono">' + clockOf(l.at) + '</span>' + phone + esc(l.text) + (logMode === 'all' && l.prop ? ' <span class="lt">― ' + esc(l.prop) + (l.meta ? '（' + esc(l.meta) + '）' : '') + '</span>' : '') + '</div>';
    }).join('') || '<div class="log-empty">' + (logMode === 'case' ? '案件を選ぶと、その案件の信号履歴が表示されます。' : 'まだ信号履歴はありません。') + '</div>';
}

/* ================= 入電パネル =================
   着信中は本文・報告内容を一切出さない（誰から・どの物件かだけ。種別ラベルも出さない）。
   入電は開いたら（応答したら）パネルから消える。開いた後の表示は置かない
   （ブルーの指示）。内容は信号履歴に記録される。 */
/* ================= 鍵の受領状況（対応パネル内・異常有無の上に置く） ================= */
function keysBoxHtml() {
    var loans = (S && S.key_loans) || [];
    var out = loans.filter(function (l) { return !l.back_at; });
    var row = function (l) {
        return '<div class="term-msg">' + (l.back_at ? '<span>返納済</span> ' : '<span class="tm-kind">貸出中</span> ') +
            esc(l.prop_name || '') + ' ／ 鍵 ' + esc(l.key_label || '') + '<br>' +
            esc(l.station_name || '') + ' ／ ' + esc(l.borrower || '') + '（記録：' + esc(l.unit_label || '') + '）<br>' +
            '貸出 ' + clockOf(l.out_at) + (l.back_at ? ' ／ 返納 ' + clockOf(l.back_at) : '') + '</div>';
    };
    var html = '<div class="station-sec-head">鍵の受領状況（未返納 ' + out.length + '件）</div>';
    if (!loans.length) return html + '<p class="hint">鍵の貸出記録はありません</p>';
    if (out.length) html += out.map(row).join('');
    var back = loans.filter(function (l) { return l.back_at; }).slice(0, 10);
    if (back.length) html += '<div class="station-sec-head">返納済（直近）</div>' + back.map(row).join('');
    return html;
}

function renderCalls() {
    var panel = $('incoming-panel');
    if (!S) { panel.hidden = true; return; }
    /* 入電は開いたらパネルから消える（ブルーの指示: 開いた後の「閉じる」ボタン付きの
       表示は要らない）。内容は信号履歴に記録される */
    var calls = (S.calls || []).filter(function (cl) { return cl.state === 'ringing'; });
    if (!calls.length) { panel.hidden = true; return; }
    panel.hidden = false;
    $('incoming-count').textContent = calls.length;
    var sub = $('incoming-sub');
    if (sub) sub.textContent = '未応答 ' + calls.length + ' 件 — 内容は応答するまで表示されません';
    $('incoming-body').innerHTML = calls.map(function (cl) {
        var head = '<div class="ic-head"><span class="ic-badge">入電</span><span>' + esc(cl.from_label) + ' → ' + esc(cl.prop_name) + '</span>' +
            '<span class="mono" style="margin-left:auto;font-size:11px;color:var(--ink-dim);font-weight:400">' + clockOf(cl.created_at) + '</span></div>';
        return '<div class="incoming-box">' + head +
            '<p class="hint" style="margin-top:6px">着信中です。電話の内容は、応答するまで表示されません。</p>' +
            '<div class="btnrow"><button class="btn primary" data-call-voice="' + cl.id + '">応答する（音声で聞く）</button>' +
            '<button class="btn ghost" data-call-text="' + cl.id + '">テキストで確認</button></div>' +
            '<p class="hint" style="margin-top:6px">応答すると対象案件が選択され、この着信は消えます。内容は信号履歴に記録されます。</p></div>';
    }).join('');
    panel.querySelectorAll('[data-call-voice]').forEach(function (b) {
        b.addEventListener('click', function () { answerCall(parseInt(b.getAttribute('data-call-voice'), 10), 'voice'); });
    });
    panel.querySelectorAll('[data-call-text]').forEach(function (b) {
        b.addEventListener('click', function () { answerCall(parseInt(b.getAttribute('data-call-text'), 10), 'text'); });
    });
}
function answerCall(id, method) {
    ensureAudio();
    api({ action: 'answer_call', call_id: id, method: method }).then(function (r) {
        if (!r.ok) { alert(r.error || 'エラー'); refresh(); return; }
        if (method === 'voice' && r.content) {
            /* 音声応答は正本と同じく、まず読み上げキューを空にしてから、その入電の
               発信者の声だけで全文を読む（隊員＝speakUnit／顧客側・折り返し＝speakPhone）。
               内容はパネルには出さない */
            stopSpeech();
            if (r.kind === 'unit' || r.kind === 'accident') speakUnit(r.content); else speakPhone(r.content);
        }
        /* 応答すると対象案件が選択される（正本 confirmIncomingCall と同じ） */
        if (r.case_id) { selCase = r.case_id; loadDetail(r.case_id, false); }
        refresh();
    }).catch(function () { alert('通信エラーが発生しました（サーバー側の logs/ に記録されます）'); });
}

/* ================= 予防派遣（管制員） =================
   隊員・物件の初期値は常に未選択。成功したら、その案件を選択状態にする（操作の結果として可）。 */
function editableFocusWithin(el) {
    var a = document.activeElement;
    return !!(a && el && el.contains(a) && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT'));
}
function renderDispatchForm() {
    var uSel = $('dispatch-unit'), pSel = $('dispatch-prop');
    if (!uSel || !pSel) return;
    /* 指令先のプルダウンを操作している間は作り直さない（ポーリング再描画で選択が閉じてしまうため） */
    var ae = document.activeElement;
    if (ae && (ae.id === 'dispatch-unit' || ae.id === 'dispatch-prop')) return;
    var standby = (S && S.units || []).filter(function (u) { return u.status === 'standby' || u.status === 'returning'; });
    var wantU = '<option value="">（未選択）</option>' + standby.map(function (u) {
        return '<option value="' + u.id + '">' + esc(u.label) + '（' + esc(u.station_name) + (u.status === 'returning' ? '・帰投中' : '') + '）</option>';
    }).join('');
    if (uSel.innerHTML !== wantU) { var uv = uSel.value; uSel.innerHTML = wantU; uSel.value = uv; }
    var wantP = '<option value="">（未選択）</option>' + allProps.map(function (p) {
        return '<option value="' + p.id + '">' + esc(p.name) + '（' + esc(p.area) + '）</option>';
    }).join('');
    if (pSel.innerHTML !== wantP) { var pv = pSel.value; pSel.innerHTML = wantP; pSel.value = pv; }
}
$('btn-dispatch').addEventListener('click', function () {
    var uid = $('dispatch-unit').value, pid = $('dispatch-prop').value;
    var msg = $('dispatch-msg');
    if (!uid || !pid) { msg.textContent = '隊員と行き先の物件を選んでください。'; return; }
    api({ action: 'preventive', unit_id: uid, property_id: pid }).then(function (r) {
        if (!r.ok) { msg.textContent = r.error || 'エラー'; refresh(); return; }
        msg.textContent = '';
        $('dispatch-unit').value = ''; $('dispatch-prop').value = '';
        if (r.case_id) { selCase = r.case_id; logCaseId = r.case_id; loadDetail(r.case_id, false); }
        refresh();
    }).catch(function () { msg.textContent = '通信エラーが発生しました'; });
});
