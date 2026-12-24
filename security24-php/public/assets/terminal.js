'use strict';
/* SECURITY24 隊員端末 (PHP版)
   画面構成・レイアウト・文言はレガシー版「SECURITY24 隊員端末」に合わせ、
   データ取得と操作だけを api.php の隊員アクションに差し替えたもの。
   設計法: 表示は事実のみ／点検・報告は全て未選択から隊員が自分で選ぶ（事前選択なし）
   ／行き先は隊員が選ぶまで出動しない。
   隊員⇔管制間の通話機能は設けない。 */
var S = null;
var view = 'menu';          // menu | case | map | position | history
var serverOffset = 0;
var currentSheet = null;    // officer | property | keys | keys-out
var caseSel = null;         // null=自分の発報フロー / 数値=発報の閲覧
var caseListScope = 'area'; // 発報一覧の範囲: area=管内（デフォルト） / all=全体
var caseSignals = {};       // case_id -> 信号履歴（事案詳細で閲覧用に取得したもの）
var histCaseMap = {};       // case_id -> 物件情報の発報履歴に出てきた案件の要約（履歴から発報詳細を開くため）
var propSel = null;         // 物件情報シートで詳細表示中の物件ID
var propDetail = null, propLoading = false;
function loadPropDetail(id) {
    if (propLoading) return;
    propLoading = true;
    api({ action: 'property_detail', property_id: id }).then(function (r) {
        propLoading = false;
        if (r && r.ok) { propDetail = r; if (currentSheet === 'property') renderSheet(); }
    }).catch(function () { propLoading = false; if (currentSheet === 'property') renderSheet(); });
}
var caseSignalsLoading = {}; // case_id -> 取得中フラグ（再描画での二重取得防止）
var patrolPick = false;
var patrolDest = '';        // 予防派遣の行き先（隊員が選ぶ。初期状態は未選択）
var inspecting = -1;        // 点検パネルを開いているゾーン番号（-1=なし）
var pending = { result: '', detail: '', cause: '' }; // 点検パネルの未確定選択（初期は全て未選択）
var searchStarted = {};     // 案件ID -> 検索開始ボタンを押したか（PHP側は arrived でも check_zone 可）
var summaryMemo = {};       // 案件ID -> 概要の下書き
var silenced = {};          // 案件ID -> 音響停止（端末側で音だけ止める）
var dialogDone = {};        // 案件ID -> 受信ダイアログを「いいえ」で閉じたか
var SND = true;
var AC = null, alarmTimer = null;
var tmap = null, mapMarkers = [], followMe = true;
/* 実GPS（端末の実測を使うときだけ watch し、サーバーへ送る） */
/* GPS設定は端末に保持する（ブルーの指示）。基本は実GPSを優先し、
   切り替えたらその設定を localStorage に残して次回も引き継ぐ */
var gpsMode = 'real';       // 'sim' | 'real'（デフォルトは実GPS）
try { gpsMode = localStorage.getItem('s24t-gps') === 'sim' ? 'sim' : 'real'; } catch (e) {}
function saveGpsMode() { try { localStorage.setItem('s24t-gps', gpsMode); } catch (e) {} }
var gpsWatchId = null, gpsTimer = null, gpsLast = null, gpsError = '';
/* 鍵貸出シートの取得結果と、借りる人の名前の下書き（本人入力・初期は空） */
var keyData = null, keyLoading = false, keyBorrower = {};
/* 現場報告の選択（案件ID -> {result, detail, cause}。常に未選択から始める） */
var reportSel = {};
/* 勤務記録（my_history の取得結果） */
var histData = null, histLoading = false;

function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
function pad2(n) { return (n < 10 ? '0' : '') + n; }
function clockOf(ts) { var d = new Date(ts * 1000); return pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds()); }
function hmOf(ts) { var d = new Date(ts * 1000); return pad2(d.getHours()) + ':' + pad2(d.getMinutes()); }
function dateOf(ts) { var d = new Date(ts * 1000); return d.getFullYear() + '/' + pad2(d.getMonth() + 1) + '/' + pad2(d.getDate()); }
function nowSrv() { return Math.floor(Date.now() / 1000) + serverOffset; }
function api(data) { return fetch('api.php', { method: 'POST', body: new URLSearchParams(data) }).then(function (r) { return r.json(); }); }
function act(data) { return api(data).then(function (r) { if (!r.ok) alert(r.error || 'エラー'); refresh(); }).catch(function () { alert('通信エラーが発生しました（サーバー側の logs/ に記録されます）'); }); }
function havKm(a, b, c, d) { var R = 6371, t = Math.PI / 180, x = (c - a) * t, y = (d - b) * t; var h = Math.sin(x / 2) * Math.sin(x / 2) + Math.cos(a * t) * Math.cos(c * t) * Math.sin(y / 2) * Math.sin(y / 2); return 2 * R * Math.asin(Math.sqrt(h)); }
function fmtDist(km) { return km < 1 ? Math.round(km * 1000) + 'm' : (Math.round(km * 10) / 10) + 'km'; }

var STATE_LABEL = { standby: '待機中', keyout: '鍵出納中', enroute: '出動中', onscene: '現着', searching: '検索中', reported: '報告済み', returning: '帰投中', accident: '活動不可', offduty: '退勤', dutyout: '施解錠出向中' };
var CASE_STATE_LABEL = { 'new': '未受付', claimed: '受信確認済み', dispatched: '出動指令済み', arrived: '現着', searching: '検索中', reported: '報告済み', closed: '処理完了' };

/* ================= 報告送信後の電話（やりとり風の読み上げ） =================
   報告を送信すると、管制と隊員の電話のやりとりを2つの声で読み上げる（ブルーの
   指示 2026-12-23）。演出のみで、サーバー側の状態は変えない。通知音 OFF の
   ときは流さない。読み上げが終わったら切る（残りの読み上げは打ち切る） */
var jaVoicesT = [];
function pickJaVoicesT() {
    if (!('speechSynthesis' in window)) return;
    var vs = [];
    try { vs = window.speechSynthesis.getVoices() || []; } catch (e) { vs = []; }
    jaVoicesT = [];
    for (var i = 0; i < vs.length; i++) {
        if (vs[i].lang && vs[i].lang.toLowerCase().indexOf('ja') === 0) jaVoicesT.push(vs[i]);
    }
}
if ('speechSynthesis' in window) {
    pickJaVoicesT();
    try { window.speechSynthesis.onvoiceschanged = pickJaVoicesT; } catch (e) {}
}
function voiceGenderT(v) {
    var n = ((v && v.name) || '').toLowerCase();
    if (!n) return null;
    var female = ['female', 'woman', '女性', 'おんな', 'josei', 'haruka', 'ayumi', 'kyoko', 'akari'];
    for (var i = 0; i < female.length; i++) if (n.indexOf(female[i]) !== -1) return 'female';
    var male = ['male', 'man', '男性', 'おとこ', 'dansei', 'ichiro', 'otoya', 'takumi', 'keita'];
    for (var j = 0; j < male.length; j++) if (n.indexOf(male[j]) !== -1) return 'male';
    return null;
}
function speakLineT(text, voice, pitch) {
    var u = new SpeechSynthesisUtterance(text);
    u.lang = 'ja-JP';
    if (voice) u.voice = voice;
    u.pitch = pitch; u.rate = 1.0;
    window.speechSynthesis.speak(u);
    return u;
}
function playReportCall(unitLabel) {
    if (!SND || !('speechSynthesis' in window)) return;
    try {
        if (!jaVoicesT.length) pickJaVoicesT();
        var malePool = jaVoicesT.filter(function (v) { return voiceGenderT(v) === 'male'; });
        var officerVoice = malePool.length ? malePool[Math.floor(Math.random() * malePool.length)] : (jaVoicesT[0] || null);
        var ctrlPool = jaVoicesT.filter(function (v) { return v !== officerVoice; });
        var ctrlVoice = ctrlPool.length ? ctrlPool[Math.floor(Math.random() * ctrlPool.length)] : officerVoice;
        window.speechSynthesis.cancel();
        speakLineT('はい、管制です。', ctrlVoice, 1.0);
        speakLineT((unitLabel ? unitLabel + 'です。' : '') + '報告を送信しましたので、確認をお願いします。', officerVoice, 0.8);
        var last = speakLineT('承知しました。', ctrlVoice, 1.0);
        if (last) last.onend = function () { try { window.speechSynthesis.cancel(); } catch (e) {} };
    } catch (e) { /* 音声合成が使えない環境では何もしない */ }
}

/* ================= 受信音（レガシー版と同じパターン） =================
   880Hz→1174Hz→880Hz の短いビープを 1.4 秒間隔で繰り返す。
   事案メッセージを表示する（view_case）と止む。音響停止ボタンでも止む。
   AudioContext はユーザー操作（クリック等）を起点に初期化・resume する。 */
function ac() {
    if (!AC) { try { AC = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { AC = null; } }
    if (AC && AC.state === 'suspended') AC.resume();
    return AC;
}
document.addEventListener('pointerdown', function () { ac(); }, false);
function beep(freq, dur, delay) {
    if (!SND) return;
    var ctx = ac(); if (!ctx) return;
    var t0 = ctx.currentTime + (delay || 0);
    var o = ctx.createOscillator(), g = ctx.createGain();
    o.type = 'square'; o.frequency.value = freq;
    g.gain.setValueAtTime(0.0001, t0);
    g.gain.exponentialRampToValueAtTime(0.12, t0 + 0.02);
    g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);
    o.connect(g); g.connect(ctx.destination); o.start(t0); o.stop(t0 + dur + 0.05);
}
function startAlarmSound() {
    if (!SND || alarmTimer) return;
    var seq = function () { beep(880, 0.16, 0); beep(1174, 0.16, 0.2); beep(880, 0.16, 0.45); };
    seq(); alarmTimer = setInterval(seq, 1400);
}
function stopAlarmSound() { if (alarmTimer) { clearInterval(alarmTimer); alarmTimer = null; } }
function updateSound() {
    var c = S && S.my_case;
    var ringing = !!(c && !c.msg_viewed && !silenced[c.id]);
    if (ringing) startAlarmSound(); else stopAlarmSound();
}

/* ================= 状態取得 ================= */
/* 通信失敗はステータスバーに事実として出す（以前は無言で固まっていた） */
function noteCommError() {
    $('app').classList.remove('hidden');
    $('sb-led').className = 'led alarm';
    $('sb-state').textContent = '通信エラー';
}
var lastRev = -1, lastRevShift = -1, pollCount = 0;
function refresh() {
    pollCount++;
    var params = { action: 'state' };
    /* 差分ポーリング: 前回の版数を送り、一致すればサーバーは軽量応答を返す。
       安全網として20回に1回は版数を送らず全件を取り直す（版数の上げ漏れ対策） */
    if (lastRev >= 0 && pollCount % 20 !== 0) { params.rev = lastRev; params.rev_shift = lastRevShift; }
    api(params).then(function (r) {
        if (!r.ok) { noteCommError(); return; }
        serverOffset = r.server_now - Math.floor(Date.now() / 1000);
        if (r.unchanged) {
            if (!S) return;
            /* 変化なし: 自隊と全隊の動態だけ差し替える（移動の進み具合は
               手元の案件データと時刻から描き直される） */
            S.unit = r.unit; S.all_units = r.all_units; S.station_units = r.station_units;
            S.server_now = r.server_now; S.shift = r.shift; S.station_name = r.station_name;
        } else {
            S = r;
            if (typeof r.rev === 'number') { lastRev = r.rev; lastRevShift = r.shift ? r.shift.id : -1; }
        }
        updateSound();
        render();
        ensureOwnRoute();
    }).catch(function () { noteCommError(); });
}
/* ================= 道路ルート（OSRM）の取得とサーバーへの報告 =================
   自隊のペア（所属待機所→担当物件）の経路は、端末側でも OSRM で取得して
   サーバーへ報告する（正本 mobile.html の fetchRoute と同じ考え方）。
   報告済みの経路はサーバー側に保持され、管制卓・端末で共有される。
   取得できない場合は直線フォールバックとして fail を報告する */
var ownRouteCache = {};
function ensureOwnRoute() {
    var u = S.unit, c = S.my_case;
    if (!u || !c || u.status !== 'enroute' || u.from_lat == null) return;
    var key = u.station_id + '>' + c.property_id;
    if (ownRouteCache[key]) return;
    var entry = { status: 'pending' };
    ownRouteCache[key] = entry;
    var url = 'https://router.project-osrm.org/route/v1/driving/' +
        u.from_lng + ',' + u.from_lat + ';' + c.prop_lng + ',' + c.prop_lat +
        '?overview=full&geometries=geojson&steps=false';
    var settled = false;
    var controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
    var timer = setTimeout(function () {
        if (settled) return;
        settled = true;
        entry.status = 'fail';
        reportOwnRoute(u, c, entry);
        if (controller) { try { controller.abort(); } catch (e) {} }
    }, 7000);
    function reportOwnRoute(u, c, entry) {
        var data = { action: 'route_report', station_id: u.station_id, property_id: c.property_id, status: entry.status };
        if (entry.status === 'ok') {
            data.km = entry.km;
            data.mins = entry.mins;
            data.coords = JSON.stringify(entry.coords);
        }
        api(data).catch(function () {});
    }
    var fp;
    try { fp = fetch(url, controller ? { signal: controller.signal } : {}); } catch (e) { fp = null; }
    if (!fp || typeof fp.then !== 'function') {
        clearTimeout(timer);
        if (!settled) { settled = true; entry.status = 'fail'; reportOwnRoute(u, c, entry); }
        return;
    }
    fp.then(function (res) {
        if (!res || !res.ok) throw new Error('http');
        return res.json();
    }).then(function (data) {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        var route = data && data.code === 'Ok' && data.routes && data.routes[0] ? data.routes[0] : null;
        var coords = route && route.geometry && route.geometry.coordinates ? route.geometry.coordinates : null;
        if (!route || !coords || coords.length < 2 || typeof route.distance !== 'number' || typeof route.duration !== 'number') {
            entry.status = 'fail';
        } else {
            entry.coords = coords.map(function (x) { return [x[1], x[0]]; });
            entry.km = Math.max(0.1, Math.round(route.distance / 100) / 10);
            entry.mins = Math.max(1, Math.round(route.duration / 60));
            entry.status = 'ok';
        }
        reportOwnRoute(u, c, entry);
    }).catch(function () {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        entry.status = 'fail';
        reportOwnRoute(u, c, entry);
    });
}
function unitProgress(u) {
    /* 実GPSで進捗を出している隊員は、サーバー計算の実距離ベースの進捗を使う（ブルーの指示） */
    if (u && u.gps_pos && u.progress != null) return u.progress;
    if (!u || !u.move_start || !u.move_eta) return (u && u.progress != null) ? u.progress : 1;
    return Math.max(0, Math.min(1, (nowSrv() - u.move_start) / u.move_eta));
}
function interpPos(u) {
    if (!u) return null;
    /* 実GPSの隊員は、サーバー側の現在地（実GPSそのもの）をそのまま出す */
    if ((u.status === 'enroute' || u.status === 'returning') && u.gps_pos && u.lat != null) return [u.lat, u.lng];
    if ((u.status === 'enroute' || u.status === 'returning') && u.from_lat != null && u.to_lat != null) {
        var p = unitProgress(u);
        /* 道路ルートが取れている移動は、サーバー保持の経路上を進む（位置はサーバー側の
           unit_pos と同じ計算になるよう、経路座標から按分する） */
        if (u.route && u.route.length >= 2) return posAlongRouteJS(u.route, p);
        return [u.from_lat + (u.to_lat - u.from_lat) * p, u.from_lng + (u.to_lng - u.from_lng) * p];
    }
    return [u.lat, u.lng];
}
/* 座標列の上を frac の位置まで進んだ地点（区間距離で按分。正本 posAlongRoute と同じ） */
function posAlongRouteJS(coords, frac) {
    if (!coords || !coords.length) return null;
    if (coords.length === 1 || frac <= 0) return coords[0];
    if (frac >= 1) return coords[coords.length - 1];
    var total = 0, segs = [];
    for (var i = 0; i < coords.length - 1; i++) {
        var d = havKm(coords[i][0], coords[i][1], coords[i + 1][0], coords[i + 1][1]);
        segs.push(d); total += d;
    }
    if (total <= 0) return coords[0];
    var target = total * frac;
    for (var j = 0; j < segs.length; j++) {
        if (target <= segs[j] || j === segs.length - 1) {
            var f = segs[j] > 0 ? Math.min(1, Math.max(0, target / segs[j])) : 0;
            return [coords[j][0] + (coords[j + 1][0] - coords[j][0]) * f, coords[j][1] + (coords[j + 1][1] - coords[j][1]) * f];
        }
        target -= segs[j];
    }
    return coords[coords.length - 1];
}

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
    if (view === 'case') { if (!viewHasEditableFocus('view-case')) renderCase(); }
    if (view === 'map') { renderMap(); renderUnits(); }
    if (view === 'position') renderGps();
    if (view === 'history') renderHistory();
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

/* ================= 位置情報 ================= */
function sendGps() {
    if (gpsMode !== 'real' || !gpsLast) return;
    api({ action: 'gps', lat: gpsLast.lat, lng: gpsLast.lng }).catch(function () {});
}
function startGps() {
    gpsError = '';
    gpsMode = 'real'; saveGpsMode();
    if (!navigator.geolocation) {
        gpsMode = 'sim'; gpsError = 'この端末では位置情報（geolocation）に対応していません。';
        render(); return;
    }
    if (gpsWatchId !== null) return;
    gpsWatchId = navigator.geolocation.watchPosition(function (pos) {
        gpsError = '';
        gpsLast = {
            lat: pos.coords.latitude, lng: pos.coords.longitude,
            acc: pos.coords.accuracy != null ? pos.coords.accuracy : null,
            at: Math.floor(pos.timestamp / 1000)
        };
        sendGps();
        if (view === 'position') renderGps();
        var sb = $('sb-gps'); if (sb) sb.textContent = 'GPS 実測';
    }, function (err) {
        gpsError = '位置情報を取得できませんでした' + (err && err.message ? '：' + err.message : '') + '（許可設定を確認してください）';
        if (view === 'position') renderGps();
    }, { enableHighAccuracy: true, maximumAge: 10000, timeout: 20000 });
    if (gpsTimer) clearInterval(gpsTimer);
    gpsTimer = setInterval(sendGps, 15000);
}
function stopGps(keepSetting) {
    gpsMode = 'sim'; gpsError = '';
    if (!keepSetting) saveGpsMode(); // 勤務終了での停止では保持した設定を消さない
    if (gpsWatchId !== null && navigator.geolocation) navigator.geolocation.clearWatch(gpsWatchId);
    gpsWatchId = null;
    if (gpsTimer) { clearInterval(gpsTimer); gpsTimer = null; }
}
function renderGps() {
    var u = S.unit; if (!u) return;
    document.querySelectorAll('#gps-seg [data-gps]').forEach(function (b) {
        b.classList.toggle('on', b.getAttribute('data-gps') === (gpsMode === 'real' ? 'real' : 'sim'));
    });
    var note = $('gps-note');
    if (gpsMode === 'real') {
        $('gps-kind').textContent = '実GPS';
        $('gps-area').textContent = S.station_name || '―';
        $('gps-coord').textContent = gpsLast ? gpsLast.lat.toFixed(5) + ', ' + gpsLast.lng.toFixed(5) : '―';
        $('gps-acc').textContent = gpsLast && gpsLast.acc != null ? Math.round(gpsLast.acc) + ' m' : '―';
        $('gps-updated').textContent = gpsLast ? clockOf(gpsLast.at) : '―';
        $('gps-station').textContent = S.station_name || '―';
        if (note) note.textContent = gpsError || '実GPS：端末の位置情報を表示し、サーバーへ送信しています。';
        return;
    }
    var pos = interpPos(u);
    $('gps-kind').textContent = 'シミュレーション';
    $('gps-area').textContent = S.station_name || '―';
    $('gps-coord').textContent = pos ? pos[0].toFixed(5) + ', ' + pos[1].toFixed(5) : '―';
    $('gps-acc').textContent = '―';
    $('gps-updated').textContent = clockOf(nowSrv());
    $('gps-station').textContent = S.station_name || '―';
    if (note) note.textContent = gpsError || 'シミュレーション位置：サーバー側の動態記録から表示しています。';
}

/* ================= 地図・全隊動態 ================= */
/* 他隊の状態色（正本 mobile.html の OTHER_COLOR と同じ固定値。テーマ変数では置き換えない。
   交通事故の活動不可は正本コンソールの凡例と同じ赤 #d92c2c） */
function otherColor(st) {
    return { enroute: '#58a6ff', onscene: '#ffb02e', searching: '#ffb02e', reported: '#ffb02e', returning: '#a371f7', accident: '#d92c2c' }[st] || '#8b9ca9';
}
function renderMap() {
    var u = S.unit, c = S.my_case;
    var pos = interpPos(u);
    if (pos && c && (u.status === 'enroute' || u.status === 'returning')) {
        var target = u.status === 'returning' ? pos : [c.prop_lat, c.prop_lng];
        $('dist-main').textContent = fmtDist(havKm(pos[0], pos[1], target[0], target[1]));
        $('dist-label').textContent = u.status === 'returning' ? '帰投中' : esc(c.prop_name);
        var remain = u.move_eta ? Math.max(0, Math.round(u.move_eta * (1 - unitProgress(u)) / 60)) : null;
        $('eta-main').textContent = remain != null ? '約' + remain + '分' : '―';
    } else {
        $('dist-main').textContent = '―';
        $('dist-label').textContent = u ? (STATE_LABEL[u.status] || '') : '待機中';
        $('eta-main').textContent = '―';
    }
    if (!window.L) return;
    var el = $('tmap'); if (!el) return;
    if (!tmap) {
        tmap = L.map('tmap').setView(pos || [35.68, 139.69], 14);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(tmap);
    }
    mapMarkers.forEach(function (m) { tmap.removeLayer(m); }); mapMarkers = [];
    var pin = function (latlng, cls, label) {
        var m = L.marker(latlng, { icon: L.divIcon({ className: '', html: '<div class="pin-dot ' + cls + '"></div>', iconSize: [18, 18], iconAnchor: [9, 9] }) }).addTo(tmap);
        if (label) m.bindTooltip(label);
        mapMarkers.push(m); return m;
    };
    /* 地図で選択（タップ／ホバー）したら状態も表示する（ブルーの指示） */
    if (pos) pin(pos, 'pin-me', u.label + '（' + (STATE_LABEL[u.status] || u.status) + '）');
    if (c) pin([c.prop_lat, c.prop_lng], 'pin-prop', c.prop_name + '（' + (CASE_STATE_LABEL[c.state] || c.state) + '）');
    /* 自隊の動態ライン: 道路ルートが取れている移動はその経路を実線で、直線は破線で引く
       （色は正本コンソールの移動ラインと同じ。交通事故は赤） */
    if (u && (u.status === 'enroute' || u.status === 'returning' || u.status === 'accident') && u.from_lat != null && u.to_lat != null) {
        var coords = (u.route && u.route.length >= 2) ? u.route : [[u.from_lat, u.from_lng], [u.to_lat, u.to_lng]];
        var isRoad = u.route_kind === 'road';
        var ln = L.polyline(coords, { color: u.status === 'accident' ? '#d92c2c' : u.status === 'returning' ? '#4d6376' : '#0da35e', weight: 3, dashArray: isRoad ? null : '6 5', opacity: 0.75 }).addTo(tmap);
        mapMarkers.push(ln);
    }
    (S.all_units || []).forEach(function (x) {
        if (u && x.id === u.id) return;
        var xp = interpPos(x);
        if (xp) {
            /* 他隊のピンは正本 mobile.html の otherPinIcon と同じく、状態色ドット（OTHER_COLOR）で出す */
            var m = L.marker(xp, { icon: L.divIcon({ className: '', html: '<div class="pin-dot" style="background:' + otherColor(x.status) + '"></div>', iconSize: [18, 18], iconAnchor: [9, 9] }) }).addTo(tmap);
            m.bindTooltip(x.label + '（' + (x.station_name || '') + '）' + ' ／ ' + (STATE_LABEL[x.status] || x.status));
            mapMarkers.push(m);
        }
    });
    if (followMe && pos) tmap.setView(pos);
    setTimeout(function () { if (tmap) tmap.invalidateSize(); }, 60);
}
function renderUnits() {
    var list = S.all_units || S.station_units || [];
    $('units-summary').textContent = list.length + ' 名';
    $('units-list').innerHTML = list.length ? list.map(function (x) {
        var cls = x.status === 'enroute' ? 'go' : (x.status === 'onscene' || x.status === 'searching' || x.status === 'reported') ? 'on' : (x.status === 'returning' ? 'ret' : '');
        /* ドット色は正本 mobile.html と同じ固定色: 他隊は OTHER_COLOR、自隊は待機中=#8b9ca9／活動中=#2fe08a */
        var dot = (S.unit && x.id === S.unit.id) ? (x.status === 'standby' ? '#8b9ca9' : x.status === 'accident' ? '#d92c2c' : '#2fe08a') : otherColor(x.status);
        return '<div class="u-row"><span class="u-dot" style="background:' + dot + '"></span><span class="u-name">' + esc(x.label) + '</span>' +
            '<span class="u-st ' + cls + '">' + esc(STATE_LABEL[x.status] || x.status) + '</span>' +
            '<span class="u-dest">' + esc(x.station_name || '') + ' ／ ' + (x.kind === 'human' ? '応援隊員' : '常勤隊員') + '</span>' +
            (S.unit && x.id === S.unit.id ? '<span class="u-me">自分</span>' : '') + '</div>';
    }).join('') : '<p class="empty">勤務中の隊員はいません。</p>';
}

/* ================= 活動履歴 ================= */
function renderHistory() {
    var c = S.my_case;
    var rl = $('reports-list');
    if (c && c.report) {
        rl.innerHTML = '<div class="h-row"><span class="h-time mono">' + (c.report.at ? hmOf(c.report.at) : '') + '</span>' +
            '<span style="font-weight:700">' + esc(c.prop_name) + '</span>' +
            '<span class="h-tag ' + (c.report.result === '異常あり' ? 'tag-dispatch' : (c.report.result === '誤報' ? 'tag-call' : 'tag-report')) + '">' + esc(c.report.result || '') + '</span>' +
            '<span>' + esc(c.report.summary || '') + '</span></div>';
    } else { rl.innerHTML = '<p class="empty">まだ報告はありません。</p>'; }
    var h = $('hist');
    if (c && c.signals && c.signals.length) {
        h.innerHTML = c.signals.map(function (s) {
            return '<div class="h-row"><span class="h-time mono">' + clockOf(s.at) + '</span><span>' + esc(s.text) + '</span></div>';
        }).join('');
    } else { h.innerHTML = '<p class="empty">まだ記録はありません。</p>'; }
    var wh = $('work-history');
    if (wh) {
        if (histLoading) { wh.innerHTML = '<p class="empty">取得中です。</p>'; }
        else if (!histData) { wh.innerHTML = '<p class="empty">勤務記録は取得できませんでした。</p>'; }
        else {
            var by = histData.by_result || {}, keys = Object.keys(by);
            var html = '';
            if (histData.shift_started_at) html += '<div class="kv"><span class="k">勤務開始</span><span class="v">' + esc(dateOf(histData.shift_started_at) + ' ' + hmOf(histData.shift_started_at)) + '</span></div>';
            html += '<div class="kv"><span class="k">結果別件数</span><span class="v">' +
                (keys.length ? keys.map(function (k) { return esc(k) + ' ' + by[k] + '件'; }).join(' ／ ') : '―') + '</span></div>';
            var items = histData.items || [];
            html += items.length ? items.map(function (x) {
                var res = (x.report && x.report.result) || '―';
                return '<div class="h-row" style="display:flex;gap:8px;padding:5px 0;border-bottom:1px solid var(--line-soft);font-size:13px"><span class="h-time mono" style="color:var(--ink-faint);flex:none">' + hmOf(x.created_at) + '</span>' +
                    '<span style="font-weight:700">' + esc(x.prop_name) + '</span>' +
                    '<span>' + esc(x.type_label) + '</span>' +
                    '<span>結果：' + esc(res) + '</span>' +
                    '<span>異常有無：' + esc(x.record_result || '―') + '</span>' +
                    (x.closed_at ? '<span>完了 ' + hmOf(x.closed_at) + '</span>' : '') + '</div>';
            }).join('') : '<p class="empty">自分の対応案件はまだありません。</p>';
            wh.innerHTML = html;
        }
    }
}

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
        var DUTY_STATE = { pending: '未送付', sent: '送付済み', unlocked: '解錠済み', done: '完了' };
        var dlist = S.lock_duties || [];
        var dh = '<h2 class="off-sec-title">本日の施解錠（' + esc(S.station_name || '') + '）</h2>';
        dh += dlist.length ? dlist.map(function (d) {
            var phase = d.state === 'sent' ? '解錠' : (d.state === 'unlocked' ? '施錠' : null);
            var canGo = !!phase && !d.busy_label && u && u.status === 'standby' && !S.my_case;
            return '<div class="list-row"><div class="lr-main"><div class="lr-name">' + esc(d.prop_name) + '（' + esc(d.place || '') + '）</div>' +
                '<div class="lr-sub">' + esc(d.prop_addr || '') + ' ／ 解錠 ' + hmOf(d.unlock_at) + ' ／ 施錠 ' + hmOf(d.lock_at) +
                ' ／ ' + (DUTY_STATE[d.state] || d.state) +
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
