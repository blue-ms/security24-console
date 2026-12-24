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
        renderHeader(); renderAlarms(); renderProps(); renderStations(); renderOps(); renderOpDetail(); renderLocks(); renderReports(); renderLog(); renderMap();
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
        if (selCase !== id) { renderLog(); renderReports(); return; }
        detail = r.case;
        renderAction(keepForm); renderZone(); renderLog();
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
            if (r.ok) { detailCache[id] = r.case; renderLog(); renderReports(); if (selCase === id) { detail = r.case; renderAction(true); renderZone(); } }
            next();
        });
    };
    next();
}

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
    var humans = 0;
    list.forEach(function (c) { if (c.kind === 'human') humans++; });
    $('ops-summary').textContent = list.length ? ('管制員 ' + list.length + '名（ログイン中 ' + humans + '名）') : '—';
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
    $('locks-summary').textContent = list.length ? (list.length + '件（開いてる ' + open + '件／未送付 ' + pending + '件）') : '—';
    var sendAll = $('locks-send-all');
    if (sendAll) sendAll.disabled = pending === 0;
    if (!list.length) { box.innerHTML = '<p class="hint" style="margin:0">本日の施解錠リストはありません。</p>'; return; }
    var stateNames = { pending: '未送付', sent: '送付済み', unlocked: '開いてる', done: '施錠済み' };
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
                '<td>' + stateNames[d.state] + '</td><td>' + esc(d.sent_by || '—') + '</td>' +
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

/* ================= 道路ルート（OSRM）＋直線フォールバック =================
   待機所→物件の経路は、通常は公開ルーティングサービス（OSRM）で実際の道路に
   沿った経路を取得して使う。取得できない場合（通信失敗・経路なし・タイムアウト・
   形式不正）は従来の直線にフォールバックする。距離・所要時間の表示も、道路
   ルートが取れていればその実距離・実時間を使い、取れていなければ直線距離
   ベースの概算を使う（正本 admin.html と同じ）。
   PHP版では世界をサーバー側に1つ持ち、卓・端末で共有するため、取得結果は
   サーバーへ報告して保持する（route_report）。以後の出動指令の ETA と動態は
   サーバー側の保持済み経路を使い、取得完了時点で移動中の隊の現着予定も
   サーバー側で道路の実時間へ再計算される。この画面のキャッシュは候補表示
   （線・距離・所要時間）用で、失敗したペアも fail として保持し、再描画の
   たびに再試行して通信を繰り返さない（正本と同じ） */
var routeCache = {};
var ROUTE_TIMEOUT_MS = 7000;
function routeKeyFor(st, p) { return st.id + '>' + p.id; }
function routeEntryFor(st, p) {
    if (!st || !p) return null;
    return routeCache[routeKeyFor(st, p)] || null;
}
function ensureRoadRoute(st, p) {
    if (!st || !p || p.id == null || p.lat == null) return null;
    var key = routeKeyFor(st, p);
    var entry = routeCache[key];
    if (entry) return entry;
    entry = { status: 'pending', coords: null, km: null, mins: null, reported: false };
    routeCache[key] = entry;
    var url = 'https://router.project-osrm.org/route/v1/driving/' +
        st.lng + ',' + st.lat + ';' + p.lng + ',' + p.lat +
        '?overview=full&geometries=geojson&steps=false';
    var settled = false;
    var controller = (typeof AbortController !== 'undefined') ? new AbortController() : null;
    var timer = setTimeout(function () {
        if (settled) return;
        settled = true;
        entry.status = 'fail';
        try { if (controller) controller.abort(); } catch (e) {}
        onRouteSettled(st, p, entry);
    }, ROUTE_TIMEOUT_MS);
    function onRouteSettled(st, p, entry) {
        if (!entry.reported) {
            entry.reported = true;
            var data = { action: 'route_report', station_id: st.id, property_id: p.id, status: entry.status };
            if (entry.status === 'ok') {
                data.km = entry.km;
                data.mins = entry.mins;
                data.coords = JSON.stringify(entry.coords);
            }
            api(data).catch(function () {});
        }
        if (map) renderMap();
    }
    var fetchOpts = controller ? { signal: controller.signal } : {};
    var fp;
    try { fp = fetch(url, fetchOpts); } catch (e) { fp = null; }
    if (!fp || typeof fp.then !== 'function') {
        clearTimeout(timer);
        if (!settled) { settled = true; entry.status = 'fail'; onRouteSettled(st, p, entry); }
        return entry;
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
            entry.coords = coords.map(function (c) { return [c[1], c[0]]; });
            entry.km = Math.max(0.1, Math.round(route.distance / 100) / 10);
            entry.mins = Math.max(1, Math.round(route.duration / 60));
            entry.status = 'ok';
        }
        onRouteSettled(st, p, entry);
    }).catch(function () {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        entry.status = 'fail';
        onRouteSettled(st, p, entry);
    });
    return entry;
}
/* 表示用距離・所要時間（正本 dispKm／dispEta／etaFor と同じ） */
function distKmC(st, p) { var d = Math.round(havKm(st.lat, st.lng, p.lat, p.lng) * 10) / 10; return d < 0.8 ? 0.8 : d; }
function etaForC(km) { return Math.max(5, Math.round(km * 1.6) + 4); }
function dispKm(st, p) { var e = ensureRoadRoute(st, p); return (e && e.status === 'ok') ? e.km : distKmC(st, p); }
function dispEta(st, p) { var e = ensureRoadRoute(st, p); return (e && e.status === 'ok') ? e.mins : etaForC(distKmC(st, p)); }
function routeSrcLabel(st, p) {
    var e = routeEntryFor(st, p);
    if (e && e.status === 'ok') return '道路';
    if (e && e.status === 'pending') return '直線・道路取得中';
    return '直線概算';
}
function routeIsRoad(st, p) { var e = routeEntryFor(st, p); return !!(e && e.status === 'ok'); }
function routeCoordsFor(st, p) {
    var e = ensureRoadRoute(st, p);
    if (e && e.status === 'ok' && e.coords && e.coords.length >= 2) return e.coords;
    return [[st.lat, st.lng], [p.lat, p.lng]];
}
function nearestStations(p, n) {
    var sts = (S.stations || []).slice();
    sts.sort(function (a, b) { return havKm(a.lat, a.lng, p.lat, p.lng) - havKm(b.lat, b.lng, p.lat, p.lng); });
    return sts.slice(0, n || 3);
}
/* 道路ルートの取得を開始しておくペア: 出動中の隊のペア（取得が完了すれば
   サーバー側で現着予定が道路の実時間へ再計算される）と、受信確認済みで
   選択中の案件の周辺3待機所（出動指令の ETA を道路ベースにするため） */
function ensureRoutesForActive() {
    if (!S) return;
    var stById = {};
    (S.stations || []).forEach(function (s) { stById[s.id] = s; });
    var caseById = {};
    (S.cases || []).forEach(function (c) { caseById[c.id] = c; });
    (S.units || []).forEach(function (u) {
        if (u.status !== 'enroute' || !u.case_id) return;
        var c = caseById[u.case_id];
        var st = stById[u.station_id];
        if (c && st) ensureRoadRoute(st, { id: c.property_id, lat: c.prop_lat, lng: c.prop_lng });
    });
    if (detail && detail.state === 'claimed' && detail.property_id != null) {
        var p = { id: detail.property_id, lat: detail.prop_lat, lng: detail.prop_lng };
        nearestStations(p, 3).forEach(function (st) { ensureRoadRoute(st, p); });
    }
}

/* ================= 地図 ================= */
/* タイルは正本と同じく OpenStreetMap のデフォルトのみを使う（CARTOは使わない）。
   ダーク時はタイルURLを切り替えず、#map の data-map-theme 属性で
   タイル面だけにCSSフィルタをかけて暗色化する（console.css 側に正本と同じ規則がある） */
var MAP_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
function ensureMap() {
    if (map || !window.L) { if (!window.L) $('map-fallback').hidden = false; return; }
    map = L.map('map').setView([35.7, 139.75], 9);
    mapTile = L.tileLayer(MAP_TILE_URL, { attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors' }).addTo(map);
    mapLayers = { props: L.layerGroup().addTo(map), units: L.layerGroup().addTo(map), stations: L.layerGroup().addTo(map), lines: L.layerGroup().addTo(map) };
    applyMapTheme();
}
function applyMapTheme() {
    var el = $('map');
    if (el) el.setAttribute('data-map-theme', document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light');
}
[['map-show-props', 'props'], ['map-show-stations', 'stations'], ['map-show-units', 'units']].forEach(function (pair) {
    $(pair[0]).addEventListener('click', function () {
        mapShow[pair[1]] = !mapShow[pair[1]];
        this.setAttribute('aria-pressed', mapShow[pair[1]] ? 'true' : 'false');
        renderMap();
    });
});
/* 物件ピンの状態クラス（正本 admin.html の pinState と同じ優先順位・色対応）。
   自分の案件があればそれを代表にし、開いているのが他管制員の案件だけなら other（スレート）。
   種別: intrusion/fire/emergency→alarm（赤）、facility→facility（紫）、それ以外（機器故障・停電）→trouble（amber）。
   案件が無い物件は警戒状態で決める: 解除中は off（灰）、警戒中・一部警戒は ok（緑） */
function pinStateFor(p, casesByProp) {
    var opens = casesByProp[p.id] || [];
    var own = null, other = null;
    opens.forEach(function (c) { if (isNpc(c)) { if (!other) other = c; } else if (!own) own = c; });
    var shown = own || other;
    if (shown && !own) return 'other';
    if (shown) {
        if (shown.type === 'intrusion' || shown.type === 'fire' || shown.type === 'emergency') return 'alarm';
        if (shown.type === 'facility') return 'facility';
        return 'trouble';
    }
    return p.sr === 'off' ? 'off' : 'ok';
}
/* 隊員マーカーのクラス（正本 unitMarkerClass と同じ: 移動中=moving（緑＋発光）、帰投中=returning（スレート）、
   現地=busy（amber）、待機中=無印（青）。視点の待機所の隊には persp（amberリング） */
function unitMarkerClass(u) {
    var cls = 'munit';
    if (perspStation && u.station_id === perspStation) cls += ' persp';
    if (u.status === 'accident') cls += ' accident';
    else if (u.status === 'enroute') cls += ' moving';
    else if (u.status === 'returning') cls += ' returning';
    else if (u.status === 'onscene' || u.status === 'searching' || u.status === 'reported') cls += ' busy';
    return cls;
}
/* 選択中の事案・物件の場所（地図のズーム先） */
function selectionLatLng() {
    if (selPropId) {
        var p = (allProps || []).find(function (x) { return x.id === selPropId; });
        if (p && p.lat != null) return [p.lat, p.lng];
    }
    if (detail && detail.prop_lat != null) return [detail.prop_lat, detail.prop_lng];
    return null;
}
/* 事案や物件を選んだ状態で地図を出したら、その場所へズームする（ブルーの指示）。
   地図を開く操作のときだけ寄せる。ポーリングの再描画では視点を動かさない。
   ズーム具合は、最寄りの待機所からのルートが見える範囲に合わせる（ブルーの指示）:
   物件と最寄り待機所の両方が収まるように寄せ、近すぎる場合は上限を付ける */
function zoomToSelection() {
    if (!map) return;
    var ll = selectionLatLng();
    if (!ll) return;
    var selP = null;
    if (selPropId) selP = (allProps || []).find(function (x) { return x.id === selPropId; }) || null;
    if (!selP && detail && detail.prop_lat != null) selP = { lat: detail.prop_lat, lng: detail.prop_lng };
    var nu = selP ? nearestStations(selP, 1)[0] : null;
    if (nu && (nu.lat !== ll[0] || nu.lng !== ll[1])) {
        map.fitBounds([[ll[0], ll[1]], [nu.lat, nu.lng]], { padding: [50, 50], maxZoom: 15 });
    } else {
        map.setView(ll, Math.max(map.getZoom(), 14));
    }
}
function renderMap() {
    if (view !== 'map' && !map) return;
    ensureMap();
    if (!map || !S) return;
    mapLayers.props.clearLayers(); mapLayers.units.clearLayers(); mapLayers.stations.clearLayers(); mapLayers.lines.clearLayers();
    if (mapShow.stations) (S.stations || []).forEach(function (s) {
        var cls = 'mstation ' + (s.standby_count > 0 ? 'present' : 'empty') + (perspStation && s.id === perspStation ? ' persp' : '');
        var icon = L.divIcon({ className: 'mstation-wrap', html: '<div class="' + cls + '">所</div>', iconSize: [26, 26], iconAnchor: [13, 13] });
        L.marker([s.lat, s.lng], { icon: icon }).addTo(mapLayers.stations).bindTooltip(s.name + '（' + (s.standby_count > 0 ? '隊員在所' : '隊員は出動中・不在') + '）');
    });
    var casesByProp = {};
    (S.cases || []).forEach(function (c) { if (c.state !== 'closed' && c.property_id) (casesByProp[c.property_id] = casesByProp[c.property_id] || []).push(c); });
    if (mapShow.props) (allProps || []).forEach(function (p) {
        var icon = L.divIcon({ className: 'mpin-wrap', html: '<div class="mpin ' + pinStateFor(p, casesByProp) + '"><span class="dot"></span></div>', iconSize: [22, 22], iconAnchor: [11, 11] });
        var mk = L.marker([p.lat, p.lng], { icon: icon }).addTo(mapLayers.props);
        mk.bindTooltip(p.name + (p.active_case_id ? ' ― ' + esc(p.active_type_label || '') + '（' + stateLabel(p.active_state) + '）' : ''));
        mk.on('click', function () {
            var cs = (casesByProp[p.id] || [])[0];
            if (cs) { clearPropSel(); selCase = cs.id; renderAlarms(); loadDetail(cs.id, false); }
            else { selPropId = p.id; propDetail = null; loadPropertyDetail(p.id); $('view-detail').click(); }
        });
    });
    if (mapShow.units) {
        var byCase = {};
        (S.cases || []).forEach(function (c) { byCase[c.id] = c; });
        var stById = {};
        (S.stations || []).forEach(function (s) { stById[s.id] = s; });
        var standbySeen = {};
        (S.units || []).forEach(function (u) {
            if (u.status === 'offduty') return;
            var isAcc = u.status === 'accident';
            if ((u.status === 'enroute' || u.status === 'returning' || isAcc) && u.from_lat != null && u.to_lat != null) {
                var isRet = u.status === 'returning';
                /* 動態ライン: 正本の移動ラインと同じ色（移動中=#0da35e／帰投中=#4d6376／
                   交通事故=#d92c2c、太さ3・不透明度0.75）。道路ルートが取れている移動は
                   その経路を実線で引き、直線の場合は破線（6 5）にする（正本と同じ）。
                   経路座標はサーバー側の保持済み経路（卓・端末で共有）を使う */
                var coords = (u.route && u.route.length >= 2) ? u.route : [[u.from_lat, u.from_lng], [u.to_lat, u.to_lng]];
                var isRoad = u.route_kind === 'road';
                var line = L.polyline(coords, { color: isAcc ? '#d92c2c' : isRet ? '#4d6376' : '#0da35e', weight: 3, dashArray: isRoad ? null : '6 5', opacity: 0.75 }).addTo(mapLayers.lines);
                var c = u.case_id ? byCase[u.case_id] : null;
                line.bindTooltip(esc(u.label) + (isAcc ? ' 活動不可' : isRet ? ' 帰投中' : ' → ' + (c ? esc(c.prop_name) : '')) + ' ' + Math.round((u.progress || 0) * 100) + '%' + (isRoad ? '（道路）' : '（直線）'), { permanent: false, direction: 'center', className: 'dist-tip' });
            }
            var lat = u.lat, lng = u.lng;
            var st = stById[u.station_id];
            if (u.status === 'standby' && st && lat === st.lat && lng === st.lng) {
                /* 待機中の隊は正本どおり待機所の少し横に出す（同座標の重なり回避） */
                var n = standbySeen[u.station_id] = (standbySeen[u.station_id] || 0) + 1;
                lng = lng + (n - 1) * 0.004;
            }
            var icon = L.divIcon({ className: 'munit-wrap', html: '<div class="' + unitMarkerClass(u) + '"><span>' + esc(u.label) + '</span></div>', iconSize: [48, 22], iconAnchor: [24, 11] });
            L.marker([lat, lng], { icon: icon }).addTo(mapLayers.units).bindTooltip(u.label + '（' + unitStatusLabel(u.status) + '）');
        });
    }
    /* 選択中物件 → 周辺の待機所へのルートラインと距離情報（正本と同じ）:
       通常は OSRM で取得した道路ルート（実線）を引き、取得できない場合
       （失敗・経路なし・タイムアウト）は直線（破線）にフォールバックする。
       取得中も暫定で直線を出し、取得が完了したら道路ルートへ描き替える。
       ルートラインは周辺の待機所（近い順に最大3か所）だけに引く */
    var selP = null;
    if (selPropId) selP = (allProps || []).find(function (p) { return p.id === selPropId; }) || null;
    if (!selP && detail && detail.property_id != null) {
        selP = { id: detail.property_id, lat: detail.prop_lat, lng: detail.prop_lng, name: detail.prop_name, area: detail.prop_area };
    }
    if (selP && selP.lat != null) {
        var near3 = nearestStations(selP, 3);
        var nu = near3[0];
        near3.forEach(function (st) {
            var isNear = nu && st.id === nu.id;
            var isRoad = routeIsRoad(st, selP);
            var km = dispKm(st, selP);
            var line = L.polyline(routeCoordsFor(st, selP), {
                color: isNear ? '#0da35e' : (isRoad ? '#1668c4' : '#8595a1'),
                weight: isNear ? 3 : 1.5,
                dashArray: isRoad ? null : '5 5',
                opacity: 0.9
            }).addTo(mapLayers.lines);
            line.bindTooltip(esc(st.name) + ' ' + km + 'km（' + routeSrcLabel(st, selP) + '）', { permanent: true, direction: 'center', className: 'dist-tip' });
        });
        var info = $('map-info');
        if (info && nu) {
            var nuEntry = routeEntryFor(nu, selP);
            var routeNote = (nuEntry && nuEntry.status === 'ok')
                ? '最寄りへは<b>道路ルート</b>で表示しています（距離・所要時間は道路ベースの実距離・実時間）。'
                : (nuEntry && nuEntry.status === 'pending')
                    ? '道路ルートを<b>取得中</b>です。暫定で直線を表示しています（取得できたら道路ルートに切り替わります）。'
                    : '道路ルートを取得できなかったため、<b>直線表示</b>にフォールバックしています（距離・所要時間は直線ベースの概算）。';
            info.innerHTML = '選択中：<b>' + esc(selP.name) + '</b>（' + esc(selP.area || '') + '） ／ 最寄り待機所：<b>' + esc(nu.name) + '</b>（' + dispKm(nu, selP) + 'km（' + routeSrcLabel(nu, selP) + '） ／ 現着まで約' + dispEta(nu, selP) + '分）<br>' + routeNote;
        }
    }
}
setInterval(function () { if (map && view === 'map') renderMap(); }, 5000);

refresh();
setInterval(refresh, 3000);
