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

/* ポーリング再描画で内側のスクロール位置が先頭に戻らないようにする（ブルーの指摘）。
   再描画の前後で対象要素の scrollTop を保持する */
function keepScroll(sel, fn) {
    var el = document.querySelector(sel);
    var top = el ? el.scrollTop : 0;
    fn();
    var el2 = document.querySelector(sel);
    if (el && el2) el2.scrollTop = top;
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
