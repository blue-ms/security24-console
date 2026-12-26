'use strict';
/* SECURITY24 管制コンソール (PHP版)
   土台: レガシー版「SECURITY24 管制コンソール」の画面構成・文言・挙動。
   裏側だけ PHP の API (api.php 管制員アクション) に差し替えたもの。
   設計法: 表示は事実のみ／事前選択・誘導・自動遷移なし（新しい発報で選択や画面を
   自動で切り替えない）／管制記録の異常有無は常に未入力から／判断は管制員に残す。
   スキーマ変更なし: 使うのは既存APIの返却フィールドのみ。 */
var S = null;                 // state
var view = 'alarms';          // alarms | grid | detail | map | stations
var tab = 'new';              // new | handling | done
var handlingAll = true;       // 対応中タブの表示範囲（レガシー版の既定は全体）
var selCase = null;           // 選択中案件ID（管制員自身の操作でのみ変わる）
var selStation = null;        // 選択中待機所ID
var selOp = null;             // 選択中管制員 {kind, label}
var detail = null;            // 選択中案件の case_detail
var detailCache = {};         // case_id -> case_detail（信号履歴・隊員報告の全体表示用に少しずつ取得）
var cacheQueue = [];
var serverOffset = 0;
var formMemo = {};            // case_id -> {result, summary} 管制記録の下書き（再描画で消さない）
var soundOn = true;           // 全体の音声 ON/OFF（レガシー版 btn-sound。警報ごとの音響停止とは別）
var reportScope = 'all';      // all | own | other
var logMode = 'all';          // all | case
var logCaseId = null;
var areaFilter = '';
var alarmOnly = false;
var custFilter = '';          // 顧客番号の部分一致フィルタ
var allProps = [];            // properties アクションで取得した全物件（500件）
var allPropsAt = 0;           // 最終取得時刻（クライアント時刻・秒）
var propDetail = null;        // property_detail の応答（物件詳細ビュー用）
var selPropId = null;         // 物件グリッド／詳細で選んだ物件ID（管制員自身の操作でのみ変わる）
var perspStation = 0;         // 卓の拠点: 0=広域管制 / それ以外=待機所ID（localStorage保持）
try { perspStation = parseInt(localStorage.getItem('s24php_persp') || '0', 10) || 0; } catch (e) { perspStation = 0; }
var speechOn = true;          // 読み上げ ON/OFF（デフォルトON。レガシー版 S.voice の初期値 true に合わせる）
var answeredCalls = {};       // （旧）応答済み入電の表示状態。入電は開いたら消える仕様に変更済みで未使用
var foreignDoubleSince = {};  // 他管制員の二重警報を自卓で緊急音鳴動させ始めた時刻（クライアント観測）
var map = null, mapTile = null, mapLayers = null, mapShow = { props: true, stations: true, units: true };

function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
function pad2(n) { return (n < 10 ? '0' : '') + n; }
function clockOf(ts) { var d = new Date(ts * 1000); return pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds()); }
function hmOf(ts) { var d = new Date(ts * 1000); return pad2(d.getHours()) + ':' + pad2(d.getMinutes()); }
function dateOf(ts) { var d = new Date(ts * 1000); return d.getFullYear() + '/' + pad2(d.getMonth() + 1) + '/' + pad2(d.getDate()); }
function nowSrv() { return Math.floor(Date.now() / 1000) + serverOffset; }
function isMine(c) { return !!(S && c && c.owner_kind === 'human' && c.owner_name === S.me.label); }
function isNpc(c) { return !!(c && c.owner_kind === 'npc'); }
function havKm(aLat, aLng, bLat, bLng) {
    var r = 6371, dLat = (bLat - aLat) * Math.PI / 180, dLng = (bLng - aLng) * Math.PI / 180;
    var h = Math.sin(dLat / 2) ** 2 + Math.cos(aLat * Math.PI / 180) * Math.cos(bLat * Math.PI / 180) * Math.sin(dLng / 2) ** 2;
    return 2 * r * Math.asin(Math.min(1, Math.sqrt(h)));
}
function fmtDur(sec) {
    sec = Math.max(0, Math.floor(sec || 0));
    var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
    return pad2(h) + ':' + pad2(m) + ':' + pad2(s);
}
/* 拠点フィルタ: 訓練モード中は広域管制に固定。それ以外は選択中の待機所（0=全体） */
function effPersp() {
    if (S && S.shift && S.shift.mode === 'training') return 0;
    return perspStation || 0;
}
function inPersp(c) { var p = effPersp(); return !p || (c && c.prop_station_id === p); }
/* ================= voice（音声読み上げ: 正本 admin.html の実装をそのまま移植） =================
   ブラウザ標準の音声合成（speechSynthesis）を使う。読み上げの ON/OFF は speechOn で
   管理し、発報音（soundOn）・音響停止とは独立。
   顧客側（緊急連絡先）の声は完全ランダム、隊員の声は男性メイン・低め。 */
var jaVoices = [];
function pickJaVoices() {
    if (!('speechSynthesis' in window)) return;
    var vs = [];
    try { vs = window.speechSynthesis.getVoices() || []; } catch (e) { vs = []; }
    jaVoices = [];
    for (var i = 0; i < vs.length; i++) {
        if (vs[i].lang && vs[i].lang.toLowerCase().indexOf('ja') === 0) jaVoices.push(vs[i]);
    }
}
if ('speechSynthesis' in window) {
    pickJaVoices();
    try { window.speechSynthesis.onvoiceschanged = pickJaVoices; } catch (e) {}
}
function voiceGender(v) {
    var n = ((v && v.name) || '').toLowerCase();
    if (!n) return null;
    var female = ['female', 'woman', '女性', 'おんな', 'josei', 'haruka', 'ayumi', 'kyoko', 'akari'];
    for (var i = 0; i < female.length; i++) if (n.indexOf(female[i]) !== -1) return 'female';
    var male = ['male', 'man', '男性', 'おとこ', 'dansei', 'ichiro', 'otoya', 'takumi', 'keita'];
    for (var j = 0; j < male.length; j++) if (n.indexOf(male[j]) !== -1) return 'male';
    return null;
}
function randomJaVoice(mode) {
    if (!jaVoices.length) pickJaVoices();
    if (!jaVoices.length) return null;
    if (mode === 'male') {
        var malePool = jaVoices.filter(function (v) { return voiceGender(v) === 'male'; });
        if (malePool.length) return malePool[Math.floor(Math.random() * malePool.length)];
    }
    return jaVoices[Math.floor(Math.random() * jaVoices.length)];
}
function speak(text, pitch, rate, voiceMode) {
    if (!speechOn || !text) return;
    if (!('speechSynthesis' in window)) return;
    try {
        var u = new SpeechSynthesisUtterance(text);
        u.lang = 'ja-JP';
        var v = randomJaVoice(voiceMode);
        if (v) u.voice = v;
        u.pitch = pitch; u.rate = rate;
        window.speechSynthesis.speak(u);
    } catch (e) { /* 音声合成が使えない環境ではテキスト表示のみで運用する */ }
}
/* 顧客側（緊急連絡先）の声: 性別・音声・ピッチ・速度すべてを通話ごとにランダム */
function speakPhone(text) {
    speak(text, 0.50 + Math.random() * 1.00, 0.85 + Math.random() * 0.30, 'any');
}
/* 隊員の声: 男性音声を優先し、ピッチは低め（0.7台中心）で入電ごとにランダム */
function speakUnit(text) {
    speak(text, 0.65 + Math.random() * 0.25, 0.90 + Math.random() * 0.16, 'male');
}
function stopSpeech() {
    if ('speechSynthesis' in window) { try { window.speechSynthesis.cancel(); } catch (e) {} }
}
/* 入電の呼び出し音（読み上げ側の音。発報音の ON/OFF とは独立に speechOn で制御） */
function vtone(freq, dur, delay) {
    if (!speechOn) return;
    tone(freq, dur, delay, 'sine', 0.045, 0.03);
}
function sndRing() { vtone(440, 0.22, 0); vtone(480, 0.22, 0.28); vtone(440, 0.22, 0.56); vtone(480, 0.22, 0.84); }
function stateLabel(st) {
    return { new: '未対応', claimed: '受信確認済み', dispatched: '出動中', arrived: '現着', searching: '検索中', reported: '報告済み', closed: '処理完了' }[st] || st;
}
function unitStatusLabel(st) {
    return { standby: '待機中', keyout: '鍵出納中', enroute: '出動中', onscene: '現着', searching: '検索中', reported: '報告済み', returning: '帰投中', accident: '活動不可', offduty: '勤務終了', dutyout: '施解錠出向' }[st] || st;
}

function api(data) {
    return fetch('api.php', { method: 'POST', body: new URLSearchParams(data) }).then(function (r) { return r.json(); });
}
function act(data) {
    ensureAudio();
    return api(data).then(function (r) {
        if (!r.ok) alert(r.error || 'エラー');
        refresh();
    }).catch(function () {
        alert('通信エラーが発生しました（サーバー側の logs/ に記録されます）');
    });
}

/* ================= audio（レガシー版の発振パターンをそのまま移植） =================
   tone/beep/sndAlarm/sndDoubleAlarm/sndUrgentTick はレガシー版と同一の周波数・長さ・音量。
   ringTick は 1600ms 間隔で呼ばれ、未対応・未消音の自卓発報がある間は鳴り続ける。
   止まるのは、管制員がその警報の「音響停止」を押したとき（案件が未対応でなくなるか
   silenced になるか処理完了したとき）だけ。新規発報時に1回だけ鳴らす方式ではない。 */
var AC = null;
function ensureAudio() {
    try {
        if (!AC) AC = new (window.AudioContext || window.webkitAudioContext)();
        if (AC.state === 'suspended') AC.resume();
    } catch (e) { /* audio unavailable */ }
}
/* ブラウザ自動再生制限への配慮: 最初のユーザー操作で AudioContext を初期化・resume する */
document.addEventListener('pointerdown', ensureAudio);
document.addEventListener('keydown', ensureAudio);
function tone(freq, dur, delay, type, vol, ramp) {
    try {
        if (!AC) return; // ユーザー操作で初期化されるまでは鳴らさない（自動再生制限）
        if (AC.state === 'suspended') AC.resume();
        var t0 = AC.currentTime + (delay || 0);
        var o = AC.createOscillator(), g = AC.createGain();
        o.type = type; o.frequency.value = freq;
        g.gain.setValueAtTime(0.0001, t0);
        g.gain.exponentialRampToValueAtTime(vol, t0 + ramp);
        g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);
        o.connect(g); g.connect(AC.destination);
        o.start(t0); o.stop(t0 + dur + 0.05);
    } catch (e) { /* audio unavailable */ }
}
function beep(freq, dur, delay, type, vol) {
    if (!soundOn) return;
    tone(freq, dur, delay, type || 'square', vol || 0.06, 0.02);
}
function sndUrgentTick() {
    beep(1318, 0.10, 0, 'square', 0.09); beep(1318, 0.10, 0.13, 'square', 0.09);
    beep(1568, 0.10, 0.26, 'square', 0.09); beep(1568, 0.10, 0.39, 'square', 0.09);
}
/* per-alarm ringing: keeps sounding until that alarm's 音響停止（レガシー版 ringTick）。
   入電の呼び出し音は読み上げ（speechOn）側の音で、発報音（soundOn）とは独立。
   優先順位は正本どおり 発報音 → 入電の呼び出し音 */
function ringTick() {
    if (!S || !S.shift) return;
    var now = nowSrv();
    /* 二重警報の緊急音: 自分の案件は音響停止まで緊急パターンで鳴り続ける。
       他の管制員の案件は通常は自卓で鳴らないが、二重警報の間だけ自卓でも鳴らす
       （レガシー版 foreignRing 相当。サーバー側に担当者の音響停止時刻が無いため、
       クライアントが最初に観測してから30秒を鳴動の上限とする近似） */
    var urgent = false, ringing = false;
    (S.cases || []).forEach(function (c) {
        if (c.type === 'patrol') return; // 予防派遣は発報ではないため発報音の対象にしない
        if (c.state === 'closed' || c.silenced) { delete foreignDoubleSince[c.id]; return; }
        if (c.is_double && isNpc(c)) {
            if (!foreignDoubleSince[c.id]) foreignDoubleSince[c.id] = now;
            if (now - foreignDoubleSince[c.id] <= 30) urgent = true;
            return;
        }
        if (isNpc(c)) return; // 他の管制員の案件は自卓では鳴らない（音響停止扱い）
        if (c.is_double) { urgent = true; return; }
        // 正本 ringTick と同じ: 未完了・未消音の自卓案件は状態を問わず鳴り続ける
        // （止まるのは音響停止か処理完了のときだけ）
        ringing = true;
    });
    if (soundOn) {
        if (urgent) { sndUrgentTick(); return; }
        if (ringing) { beep(880, 0.14, 0); beep(880, 0.14, 0.2); return; }
    }
    /* 入電の呼び出し音: 未応答の着信がある間だけ鳴る（正本どおり着信から3分まで。
       世界の速度で割り戻した実効秒数で判定する）。着信は応答すると消える */
    if (speechOn) {
        var ringLimit = 180 / ((S.world && S.world.speed) || 1);
        var callRinging = (S.calls || []).some(function (cl) { return cl.state === 'ringing' && (now - cl.created_at) < ringLimit; });
        if (callRinging) sndRing();
    }
}
setInterval(ringTick, 1600);

/* ポーリング再描画で内側のスクロール位置が先頭に戻らないようにする（ブルーの指摘）。
   再描画の前後で対象要素の scrollTop を保持する。mode 'prepend' は先頭に増える一覧用で、
   スクロール中は増えた高さ分を足して、同じ内容を見続けられるようにする */
function keepScroll(sel, fn, mode) {
    var el = document.querySelector(sel);
    var top = el ? el.scrollTop : 0;
    var h = el ? el.scrollHeight : 0;
    fn();
    var el2 = document.querySelector(sel);
    if (el && el2) el2.scrollTop = (mode === 'prepend' && top > 0) ? Math.max(0, top + (el2.scrollHeight - h)) : top;
}

/* ================= 状態取得 ================= */
/* 通信の成否は「回線」LEDに事実として出す（成功=緑、失敗=赤）。
   以前は失敗しても無言で固まり、画面が止まった理由が分からなかった。 */
function notePollFail() {
    var led = $('led-line');
    if (led) led.className = 'led on-red';
}
var lastRev = -1, lastRevShift = -1, pollCount = 0;
function refresh() {
    pollCount++;
    var params = { action: 'state' };
    /* 差分ポーリング: 前回の版数を送り、一致すればサーバーは軽量応答を返す。
       安全網として20回に1回は版数を送らず全件を取り直す（版数の上げ漏れ対策） */
    if (lastRev >= 0 && pollCount % 20 !== 0) { params.rev = lastRev; params.rev_shift = lastRevShift; }
    api(params).then(function (r) {
        if (!r.ok) { notePollFail(); return; }
        var led = $('led-line');
        if (led) led.className = 'led on-green';
        serverOffset = r.server_now - Math.floor(Date.now() / 1000);
        if (r.unchanged) {
            if (!S) return;
            /* 変化なし: 隊員の位置と世界の状態だけ差し替える（他の表示は手元の
               データで再描画され、経過時間などは時刻から進む） */
            S.units = r.units; S.world = r.world; S.server_now = r.server_now; S.shift = r.shift;
        } else {
            S = r;
            if (typeof r.rev === 'number') { lastRev = r.rev; lastRevShift = r.shift ? r.shift.id : -1; }
        }
        detectSpeechEvents();
        renderHeader(); keepScroll('#alarm-list', renderAlarms, 'prepend'); renderProps(); renderStations(); renderOps(); renderOpDetail(); renderLocks(); renderKeys(); keepScroll('#report-feed', renderReports, 'prepend'); keepScroll('#log', renderLog, logMode === 'all' ? 'prepend' : 'append'); renderMap();
        renderCalls(); renderDispatchForm();
        ensureRoutesForActive();
        if (S.shift && Math.floor(Date.now() / 1000) - allPropsAt >= 30) loadProperties();
        /* 対応パネルの入力欄（異常有無の概要など）にフォーカスがある間は詳細を再描画しない
           （ブルーの指摘: 3秒ポーリングの再描画で入力欄が作り直され、キーボードが引っ込むため。
           下書きは formMemo で保持されるが、フォーカスまでは守れないので描画ごと止める） */
        if (selCase && !editableFocusWithin($('action-panel'))) loadDetail(selCase, true);
        pumpDetailCache();
    }).catch(function () { notePollFail(); });
}
/* 全物件（500件）を properties アクションで取得する。勤務開始時と30秒ごと（refresh側で判定） */
function loadProperties() {
    allPropsAt = Math.floor(Date.now() / 1000);
    api({ action: 'properties' }).then(function (r) {
        if (!r.ok) return;
        allProps = r.properties || [];
        renderProps(); renderDispatchForm();
        if (selPropId) renderZone();
    }).catch(function () { /* 物件一覧の取得失敗は他機能に影響させない */ });
}
/* 読み上げの対象は電話・入電の「内容」だけ（正本と同じ）:
   - 入電は着信時には読み上げない（呼び出し音だけ）。音声で応答した時点で、
     その入電の全文を発信者の声（隊員＝speakUnit／顧客側＝speakPhone）で読む
   - 緊急連絡先への電話は、接続した時点で相手の発話文を speakPhone で読む
   新規発報は読み上げない（発報時は発報音のみ） */
var spokenEcKeys = {}; // case_id:call_result_at -> 読み上げ済み
function detectSpeechEvents() {
    if (!S || !speechOn) return;
    (S.cases || []).forEach(function (c) {
        /* 読み上げるのは自卓の案件の電話だけ（他卓宛の電話音声は流さない。
           NPC管制員が電話するようになってから混線したための対処） */
        if (c.owner_kind !== 'human' || !S.me || c.owner_name !== S.me.label) return;
        if (c.call_state === 'talking' && c.call_line) {
            var key = c.id + ':' + (c.call_result_at || '');
            if (!spokenEcKeys[key]) {
                spokenEcKeys[key] = true;
                speakPhone(c.call_line);
            }
        }
    });
}
function loadDetail(id, keepForm) {
    api({ action: 'case_detail', case_id: id }).then(function (r) {
        if (!r.ok) return;
        detailCache[id] = r.case;
        if (selCase !== id) { keepScroll('#log', renderLog, logMode === 'all' ? 'prepend' : 'append'); keepScroll('#report-feed', renderReports, 'prepend'); return; }
        detail = r.case;
        renderAction(keepForm); renderZone(); keepScroll('#log', renderLog, logMode === 'all' ? 'prepend' : 'append');
    });
}
/* 信号履歴（全体）と隊員報告（全体）は、サーバーに全体取得APIが無いため、
   新しい案件から少しずつ case_detail を取得してキャッシュし、事実だけを並べる */
function pumpDetailCache() {
    if (!S || !S.cases) return;
    var want = S.cases.slice(0, 14).map(function (c) { return c.id; });
    cacheQueue = want.filter(function (id) {
        var d = detailCache[id];
        return !d || (id !== selCase && d.state !== 'closed');
    }).slice(0, 3);
    var next = function () {
        var id = cacheQueue.shift();
        if (!id) return;
        api({ action: 'case_detail', case_id: id }).then(function (r) {
            if (r.ok) { detailCache[id] = r.case; keepScroll('#log', renderLog, logMode === 'all' ? 'prepend' : 'append'); keepScroll('#report-feed', renderReports, 'prepend'); if (selCase === id) { detail = r.case; renderAction(true); renderZone(); } }
            next();
        });
    };
    next();
}
