<?php
// 管制コンソール（レガシー版「SECURITY24 管制コンソール」の画面構成・レイアウト・見た目を土台に、
// データ取得と操作だけを PHP の API（api.php の管制員アクション）へ差し替えたもの）
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
$user = require_role('controller');
if (!profile_complete($user)) { header('Location: profile.php'); exit; }
$label = controller_label($user);
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate, max-age=0">
<meta http-equiv="Pragma" content="no-cache">
<meta http-equiv="Expires" content="0">
<script>/* 右クリック禁止（ブルーの指示） */
document.addEventListener('contextmenu', function (e) { e.preventDefault(); });
</script>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<title>SECURITY24 管制コンソール</title>
<link rel="manifest" href="manifest.webmanifest">
<meta name="theme-color" content="#0b1220">
<link rel="icon" type="image/png" href="assets/icons/icon-192.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="assets/console.css">
<script>
/* 初期テーマはデフォルトをライトとし、保存済みのテーマ設定があればそちらを優先する
   （ブルーの指示による。レガシー版のOS設定追随とは異なる）。以降は画面上のボタンで切り替え、選択は保存される */
(function () {
  var t = null;
  try { t = window.localStorage.getItem("s24c-theme"); } catch (e) {}
  document.documentElement.setAttribute("data-theme", t === "dark" ? "dark" : "light");
})();
</script>
</head>
<body>
<header class="faceplate">
  <div class="clockbox">
    <div class="clock mono" id="clock">--:--:--</div>
    <div>
      <div class="dateline" id="dateline">—</div>
      <div class="shiftline" id="shiftline">管制員：<?= htmlspecialchars($label) ?></div>
    </div>
  </div>
  <div class="leds" aria-label="装置状態">
    <span class="led-item"><span class="led on-green" id="led-line"></span>回線</span>
    <span class="led-item"><span class="led on-green" id="led-rcv"></span>受信機</span>
    <span class="led-item"><span class="led on-green" id="led-pow"></span>電源</span>
    <span class="led-item"><span class="led" id="led-alm"></span>警報</span>
  </div>
  <div class="face-right">
    <label class="face-ctl" for="persp-select">拠点
      <select id="persp-select" aria-label="卓の拠点（広域管制／待機所）"><option value="">広域管制</option></select>
    </label>
    <span class="face-note" id="persp-note" hidden>訓練モード中は広域管制に固定されます</span>
    <label class="face-ctl" id="speed-ctl" for="speed-select" hidden>速度
      <select id="speed-select" aria-label="世界の進行速度">
        <option value="1">×1</option><option value="2">×2</option><option value="4">×4</option><option value="8">×8</option>
      </select>
    </label>
    <button class="fbtn" id="btn-pause" aria-pressed="false" title="世界の進行を一時停止／再開します">一時停止</button>
    <button class="fbtn" id="btn-sound" aria-pressed="true">音声 ON</button>
    <button class="fbtn" id="btn-speech" aria-pressed="true" title="緊急連絡先への電話の応答や隊員の入電を声で読み上げます（着信時は呼び出し音のみ。内容は音声で応答したときに読み上げます）">読み上げ ON</button>
    <button class="fbtn" id="btn-theme" aria-pressed="false" title="画面テーマを ダーク ⇄ ライト で切り替えます。地図も同じテーマに連動します">テーマ：ライト</button>
    <button class="fbtn" id="btn-shift" type="button">勤務開始</button>
    <a href="logout.php"><button class="fbtn" type="button">ログアウト</button></a>
  </div>
</header>

<div class="quake-bar" id="quake-bar" hidden>
  <div class="qb-in"><span class="qb-tag">地震情報</span><span id="quake-text">—</span></div>
</div>

<nav class="viewbar" aria-label="表示切替">
  <span class="vb-label">表示</span>
  <div class="view-switch" role="group" aria-label="メイン画面の表示形式">
    <button class="view-btn" id="view-alarms" aria-pressed="true">アラームリスト</button>
    <button class="view-btn" id="view-grid" aria-pressed="false">物件リスト</button>
    <button class="view-btn" id="view-detail" aria-pressed="false">物件詳細</button>
    <button class="view-btn" id="view-map" aria-pressed="false">地図</button>
    <button class="view-btn" id="view-stations" aria-pressed="false">待機所・隊員</button>
    <button class="view-btn" id="view-ops" aria-pressed="false">管制員</button>
    <button class="view-btn" id="view-locks" aria-pressed="false">施解錠</button>
    <button class="view-btn" id="view-keys" aria-pressed="false">鍵管理</button>
  </div>
  <div class="prop-filter" role="group" aria-label="物件の地域絞り込み">
    <label for="area-filter">物件絞込</label>
    <select id="area-filter" aria-label="エリアで絞り込む"><option value="">全エリア</option></select>
    <button type="button" class="pf-toggle" id="alarm-only-btn" aria-pressed="false" title="発報中の物件だけを物件一覧に表示します">発報中のみ</button>
    <span class="cust-search">
      <label for="cust-filter">顧客番号</label>
      <input type="text" id="cust-filter" inputmode="search" placeholder="顧客番号で検索" aria-label="顧客番号で物件を絞り込む">
    </span>
    <span class="pf-count" id="pf-count" role="status"></span>
  </div>
  <span class="vb-hint" id="view-hint">対応中アラームを中心に表示しています</span>
</nav>

<main class="console" id="console-main" data-view="alarms">
  <!-- left: alarm list + field reports + signal history -->
  <div class="col-left">
    <section class="panel" aria-label="アラームリスト">
      <div class="panel-head">アラームリスト<span class="sub" id="alarm-panel-sub">未処理が上に残ります</span></div>
      <div class="tabs" role="tablist" aria-label="ステータス区分">
        <button class="tab" role="tab" id="tab-new" aria-selected="true" aria-label="未対応">未対応 <span class="cnt hot mono" id="cnt-new">0</span></button>
        <button class="tab" role="tab" id="tab-handling" aria-selected="false" aria-label="対応中">対応中<span class="tab-sub" id="tab-handling-sub">全体</span> <span class="cnt mono" id="cnt-handling">0</span></button>
        <button class="tab" role="tab" id="tab-done" aria-selected="false" aria-label="完了（全体）">完了<span class="tab-sub">全体</span> <span class="cnt mono" id="cnt-done">0</span></button>
      </div>
      <div class="scope-row" id="scope-row" hidden>
        <span class="scope-label">対応中の表示範囲</span>
        <button class="scope-btn" id="scope-own" aria-pressed="false">自（自身の受け持ち）</button>
        <button class="scope-btn" id="scope-all" aria-pressed="true">全体（他管制員含む）</button>
      </div>
      <div class="alarm-list" id="alarm-list"></div>
    </section>
    <section class="panel" id="panel-reports" aria-label="隊員報告">
      <div class="panel-head">隊員報告<span class="sub" id="reports-sub">全体</span><button class="panel-toggle" data-collapse="panel-reports" aria-expanded="true">閉じる</button></div>
      <div class="panel-body">
        <div class="log-mode-row report-tools" role="group" aria-label="隊員報告の表示範囲">
          <span class="log-mode-label">表示</span>
          <button class="log-mode-btn" id="report-scope-all" aria-pressed="true">全体 <span class="mono" id="report-cnt-all">0</span></button>
          <button class="log-mode-btn" id="report-scope-own" aria-pressed="false">自（自分の案件） <span class="mono" id="report-cnt-own">0</span></button>
          <button class="log-mode-btn" id="report-scope-other" aria-pressed="false">他（他管制員の案件） <span class="mono" id="report-cnt-other">0</span></button>
        </div>
        <div class="report-feed" id="report-feed"></div>
      </div>
    </section>
    <section class="panel" id="panel-log" aria-label="信号履歴">
      <div class="panel-head">信号履歴<span class="sub" id="log-sub">全体・受信順</span><button class="panel-toggle" data-collapse="panel-log" aria-expanded="true">閉じる</button></div>
      <div class="panel-body log-wrap">
        <div class="log-tools">
          <div class="log-mode-row" role="group" aria-label="信号履歴の表示範囲">
            <span class="log-mode-label">表示</span>
            <button class="log-mode-btn" id="log-mode-all" aria-pressed="true">全体</button>
            <button class="log-mode-btn" id="log-mode-case" aria-pressed="false">案件別</button>
          </div>
          <div class="log-case-row" id="log-case-row" hidden>
            <label for="log-case-select">案件</label>
            <select class="log-case-select" id="log-case-select" aria-label="履歴を表示する案件"></select>
          </div>
        </div>
        <div class="log mono" id="log"></div>
      </div>
    </section>
  </div>

  <!-- center: properties / zones / stations / map -->
  <div class="col-center">
    <section class="panel panel-props" aria-label="物件一覧">
      <div class="panel-head">物件・回路表示<span class="sub" id="sr-summary">—</span></div>
      <div class="panel-body"><div class="prop-grid" id="prop-grid"></div></div>
    </section>
    <section class="panel panel-zone" aria-label="ゾーン詳細">
      <div class="panel-head">ゾーン詳細<span class="sub" id="zone-sub">物件を選択</span></div>
      <div class="panel-body" id="zone-detail">
        <p class="hint" style="margin:0">物件カードを選ぶと、その物件のゾーン（回路）ごとの状態が出ます。発報したゾーンは赤く点滅します。</p>
      </div>
    </section>
    <section class="panel panel-stations" aria-label="待機所一覧">
      <div class="panel-head">待機所・隊員一覧<span class="sub" id="station-summary">—</span></div>
      <div class="panel-body"><div class="station-grid" id="station-grid"></div></div>
    </section>
    <section class="panel panel-ops" aria-label="管制員一覧">
      <div class="panel-head">管制員一覧<span class="sub" id="ops-summary">—</span></div>
      <div class="panel-body"><div class="station-grid" id="ops-list"></div></div>
    </section>
    <section class="panel panel-op-detail" aria-label="管制員詳細">
      <div class="panel-head">管制員詳細<span class="sub" id="op-detail-sub">管制員を選択</span></div>
      <div class="panel-body" id="op-detail">
        <p class="hint" style="margin:0">管制員を選ぶと、その管制員の対応中と完了履歴が表示されます。</p>
      </div>
    </section>
    <section class="panel panel-locks" aria-label="施解錠リスト">
      <div class="panel-head">施解錠リスト<span class="sub" id="locks-summary">—</span><button class="btn" id="locks-send-all">未送付を一括送付</button></div>
      <div class="panel-body"><div id="locks-list"></div></div>
    </section>
    <section class="panel panel-keys" aria-label="鍵状況一覧">
      <div class="panel-head">鍵状況一覧<span class="sub" id="keys-summary">—</span></div>
      <div class="panel-body"><div id="keys-list"></div></div>
    </section>
    <section class="panel panel-station-detail" aria-label="待機所詳細">
      <div class="panel-head">待機所詳細<span class="sub" id="station-detail-sub">待機所を選択</span></div>
      <div class="panel-body" id="station-detail">
        <p class="hint" style="margin:0">待機所を選ぶと詳細が表示されます。</p>
      </div>
    </section>
    <section class="panel panel-case" aria-label="案件詳細">
      <div class="panel-head">案件詳細<span class="sub" id="case-sub">記録閲覧用</span></div>
      <div class="panel-body" id="case-record">
        <p class="hint" style="margin:0">物件や待機所の履歴から案件を選ぶと、その案件の記録が表示されます。</p>
      </div>
    </section>
    <section class="panel panel-map" aria-label="地図">
      <div class="panel-head">地図<span class="sub">物件・待機所・隊員の分布（地図は画面テーマに連動）</span></div>
      <div class="panel-body">
        <div class="map-legend" aria-label="凡例">
          <span class="lg"><span class="lg-dot" style="background:var(--red)"></span>発報中</span>
          <span class="lg"><span class="lg-dot" style="background:var(--amber)"></span>機器故障・停電</span>
          <span class="lg"><span class="lg-dot" style="background:var(--violet)"></span>設備異常</span>
          <span class="lg"><span class="lg-dot" style="background:var(--green)"></span>警戒中</span>
          <span class="lg"><span class="lg-dot" style="background:#9fb0bc"></span>解除中</span>
          <span class="lg"><span class="lg-dot" style="background:var(--slate)"></span>他管制員対応中</span>
          <span class="lg"><span class="lg-station">所</span>待機所（固定・隊員が在所）</span>
          <span class="lg"><span class="lg-station empty">所</span>待機所（隊員は出動中・不在）</span>
          <span class="lg"><span class="lg-unit"></span>隊員（待機中・待機所付近）</span>
          <span class="lg"><span class="lg-line road"></span>道路ルート</span>
          <span class="lg"><span class="lg-line straight"></span>直線（道路ルート取得不可時）</span>
          <span class="lg"><span class="lg-unit moving"></span>隊員・移動中（動態・ルート上を移動）</span>
          <span class="lg"><span class="lg-unit busy"></span>隊員・現場対応中</span>
          <span class="lg"><span class="lg-unit" style="background:var(--slate)"></span>隊員・帰投中</span>
          <span class="lg"><span class="lg-unit accident"></span>隊員・活動不可</span>
        </div>
        <div class="map-layer-bar" role="group" aria-label="地図の表示切替（物件・待機所・隊員）">
          <span class="mlb-label">分けて表示</span>
          <button type="button" class="mlt-btn" id="map-show-props" aria-pressed="true">物件</button>
          <button type="button" class="mlt-btn" id="map-show-stations" aria-pressed="true">待機所</button>
          <button type="button" class="mlt-btn" id="map-show-units" aria-pressed="true">隊員</button>
          <span class="mlb-hint">待機所は固定マーカー、隊員は現在位置マーカーで別々に表示します</span>
        </div>
        <div id="map" aria-label="物件と待機所の地図"></div>
        <div id="map-fallback" class="empty-note" hidden>地図を読み込めませんでした（地図ライブラリ／タイルの取得に失敗）。地図以外のビューでは全機能がそのまま使えます。</div>
        <div class="map-info" id="map-info">物件ピンを選ぶと、その物件が対応パネルに表示されます。地図のダーク／ライトは画面テーマ（右上の「テーマ：ダーク／ライト」）に連動します。</div>
      </div>
    </section>
  </div>

  <!-- right: action + units -->
  <div class="col-right">
    <section class="panel panel-incoming" id="incoming-panel" aria-label="入電" hidden>
      <div class="panel-head">入電<span class="inc-count" id="incoming-count">0</span><span class="sub" id="incoming-sub">隊員からの電話です</span></div>
      <div class="panel-body" id="incoming-body"></div>
    </section>
    <section class="panel" aria-label="対応パネル">
      <div class="panel-head">対応パネル</div>
      <div class="panel-body" id="action-panel"></div>
    </section>
    <section class="panel collapsed" id="panel-dispatch" aria-label="予防派遣">
      <div class="panel-head">予防派遣<span class="sub">隊員と行き先は管制員が選びます（未選択では派遣できません）</span><button class="panel-toggle" data-collapse="panel-dispatch" aria-expanded="false">開く</button></div>
      <div class="panel-body"><div class="dispatch-form" id="dispatch-panel">
        <label for="dispatch-unit" style="display:block;font-size:12px;font-weight:700;color:var(--ink-dim)">隊員（待機中のみ）</label>
        <select id="dispatch-unit" aria-label="予防派遣する隊員"><option value="">（未選択）</option></select>
        <label for="dispatch-prop" style="display:block;font-size:12px;font-weight:700;color:var(--ink-dim);margin-top:8px">行き先の物件</label>
        <select id="dispatch-prop" aria-label="予防派遣の行き先物件"><option value="">（未選択）</option></select>
        <div class="btnrow"><button class="btn primary" id="btn-dispatch" type="button">予防派遣する</button></div>
        <p class="hint" id="dispatch-msg" role="status"></p>
      </div></div>
    </section>
  </div>
</main>

<!-- 勤務開始オーバーレイ（勤務が無い間だけ表示） -->
<div class="overlay" id="start-overlay" hidden>
  <div class="sheet" role="dialog" aria-modal="true" aria-labelledby="start-title">
    <p class="login-sub">SECURITY24 管制コンソール</p>
    <h1 id="start-title">勤務開始</h1>
    <p>管制員：<?= htmlspecialchars($label) ?>。モードを選んで勤務を開始してください。拠点（広域管制／待機所）は開始後にヘッダーで切り替えます。</p>
    <div class="persp-box">
      <div class="persp-head">モード</div>
      <label class="persp-opt"><input type="radio" name="shift-mode" value="normal" checked> 通常 <span>― 通常の勤務です</span></label>
      <label class="persp-opt"><input type="radio" name="shift-mode" value="training"> 訓練 <span>― 訓練モード。拠点は広域管制に固定され、速度 ×4／×8 が使えます</span></label>
      <div id="training-speed-row" hidden>
        <label for="training-speed" style="display:block;font-size:12px;font-weight:700;color:var(--ink-dim);margin-top:8px">訓練の速度（開始後に適用）</label>
        <select id="training-speed" aria-label="訓練モードの速度">
          <option value="">（速度は変更しない）</option><option value="4">×4</option><option value="8">×8</option>
        </select>
      </div>
    </div>
    <button class="big-btn" id="btn-start-shift" type="button">勤務を開始する</button>
  </div>
</div>

<!-- 勤務終了サマリ -->
<div class="overlay" id="summary-overlay" hidden>
  <div class="sheet" role="dialog" aria-modal="true" aria-labelledby="summary-title">
    <h1 id="summary-title">勤務終了サマリ</h1>
    <div id="summary-body"></div>
    <button class="big-btn ghost-btn" id="btn-summary-close" type="button">閉じる</button>
  </div>
</div>
<footer class="ver">SECURITY24 ver <?= htmlspecialchars(APP_VERSION) ?></footer>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="assets/console.js"></script>
<script src="assets/console-views.js"></script>
<script src="assets/console-panel.js"></script>
<script src="assets/console-map.js"></script>
<script>
if ('serviceWorker' in navigator) { navigator.serviceWorker.register('sw.js').catch(function () {}); }
</script>
</body>
</html>
