<?php
// 隊員端末（レガシー版「SECURITY24 隊員端末」の画面構成・レイアウトを移植）
// ログイン（SP-ID＋パスワード）は login.php、氏名と所属待機所は設定画面（profile.php）が担う。
// この画面はログイン済み隊員向けに、api.php の隊員アクションへポーリングして描画する。
// 隊員⇔管制間の通話機能は方針により設けない。
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
$user = require_role('officer');
if (!profile_complete($user)) { header('Location: profile.php'); exit; }
$pools = [
    'detail' => DETAIL_POOLS,
    'patrolDetail' => PATROL_DETAIL_POOL,
    'cause' => CAUSE_OPTIONS,
    'falseCause' => FALSE_CAUSE_OPTIONS,
];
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
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>SECURITY24 隊員端末</title>
<link rel="manifest" href="manifest.webmanifest">
<meta name="theme-color" content="#0b1220">
<link rel="icon" type="image/png" href="assets/icons/icon-192.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="assets/terminal.css">
</head>
<body>
<div id="app" class="hidden">
  <div class="statusbar">
    <div class="row1">
      <span class="unit" id="sb-unit">―</span>
      <span class="officer" id="sb-officer"><?= htmlspecialchars(officer_label($user)) ?></span>
      <span class="clock mono" id="sb-clock">--:--</span>
    </div>
    <div class="row2">
      <span class="led" id="sb-led"><span class="dot"></span><span id="sb-state">待機中</span></span>
      <span class="chip" id="sb-gps">GPS ―</span>
      <span class="chip" id="sb-mode">通常</span>
      <button class="icon-btn push" id="btn-sound" type="button">通知音 ON</button>
      <button class="icon-btn" id="btn-theme" type="button">テーマ ライト</button>
    </div>
  </div>

  <div class="wrap">
    <button type="button" id="btn-back" class="back-bar hidden">← 業務選択へ戻る</button>

    <!-- 業務選択（メニュー画面） -->
    <div id="view-menu">
      <section class="card" aria-label="業務選択">
        <h2>業務選択</h2>
        <div class="menu-grid" id="menu-grid">
          <button type="button" data-menu="case">発報一覧<span class="badge hidden" id="badge-case">未確認</span></button>
          <button type="button" data-menu="patrol">予防派遣</button>
          <button type="button" data-menu="duties">施解錠<span class="menu-sub">本日のリスト</span></button>
          <button type="button" data-menu="map">地図表示<span class="menu-sub">全隊の動態</span></button>
          <button type="button" data-menu="position">位置情報<span class="menu-sub" id="menu-pos-sub">シミュレーション</span></button>
          <button type="button" data-menu="officer">隊員情報<span class="menu-sub">待機所別</span></button>
          <button type="button" data-menu="property">物件情報<span class="menu-sub">発報履歴</span></button>
          <button type="button" data-menu="keys">警備鍵貸出／返納</button>
          <button type="button" data-menu="keys-out">鍵未返納一覧<span class="badge hidden" id="badge-keys">0</span></button>
          <button type="button" data-menu="history">活動履歴</button>
        </div>
      </section>
      <button type="button" id="menu-case-banner" class="menu-case-banner hidden"></button>
      <p class="note hidden" id="menu-wait-note"></p>
      <button class="btn ghost" id="btn-end" type="button">勤務終了</button>
    </div>

    <!-- 事案処置 -->
    <div id="view-case" class="hidden">
      <div id="case-detail-head" class="hidden">
        <button type="button" id="btn-case-list" class="back-bar">← 一覧へ</button>
      </div>
      <div id="case-area"></div>
    </div>

    <!-- 位置情報 -->
    <div id="view-position" class="hidden">
      <section class="card" aria-label="位置情報">
        <h2>位置情報</h2>
        <div class="seg" id="gps-seg">
          <button type="button" data-gps="real">実GPS</button>
          <button type="button" data-gps="sim">シミュレーション</button>
        </div>
        <div class="kv" style="margin-top:8px"><span class="k">種別</span><span class="v" id="gps-kind">―</span></div>
        <div class="kv"><span class="k">現在地</span><span class="v" id="gps-area">―</span></div>
        <div class="kv"><span class="k">座標</span><span class="v mono" id="gps-coord">―</span></div>
        <div class="kv"><span class="k">精度</span><span class="v" id="gps-acc">―</span></div>
        <div class="kv"><span class="k">最終更新</span><span class="v mono" id="gps-updated">―</span></div>
        <div class="kv"><span class="k">所属待機所</span><span class="v" id="gps-station">―</span></div>
        <p class="note" id="gps-note">シミュレーション位置：サーバー側の動態記録から表示しています。</p>
      </section>
    </div>

    <!-- 地図 -->
    <div id="view-map" class="hidden">
      <section class="card" aria-label="地図">
        <h2>地図</h2>
        <div id="tmap"></div>
        <div class="map-legend" aria-label="凡例">
          <span class="lg"><span class="lg-dot" style="background:#1668c4"></span>自隊</span>
          <span class="lg"><span class="lg-dot" style="background:#8b9ca9"></span>待機中</span>
          <span class="lg"><span class="lg-dot" style="background:#58a6ff"></span>出動中</span>
          <span class="lg"><span class="lg-dot" style="background:#ffb02e"></span>現場対応中</span>
          <span class="lg"><span class="lg-dot" style="background:#a371f7"></span>帰投中</span>
          <span class="lg"><span class="lg-dot" style="background:#d92c2c"></span>活動不可</span>
        </div>
        <div class="map-tools">
          <button type="button" id="btn-follow" class="on">自分を追尾</button>
          <button type="button" id="btn-center">全体表示</button>
        </div>
        <div class="big-dist">
          <div><div class="d mono" id="dist-main">―</div><div class="e" id="dist-label">待機中</div></div>
          <div><div class="d mono" id="eta-main" style="font-size:21px">―</div><div class="e">到着見込み</div></div>
        </div>
      </section>
      <section class="card" aria-label="全隊動態">
        <h2>全隊動態</h2>
        <div class="kv"><span class="k">全隊の状況</span><span class="v" id="units-summary">―</span></div>
        <div class="units-list" id="units-list"><p class="empty">勤務開始後に表示されます。</p></div>
        <p class="note">表示は全待機所の隊員です。</p>
      </section>
    </div>

    <!-- 活動履歴 -->
    <div id="view-history" class="hidden">
      <section class="card" aria-label="現場報告">
        <h2>現場報告</h2>
        <div id="reports-list"><p class="empty">まだ報告はありません。</p></div>
      </section>
      <section class="card" aria-label="活動履歴">
        <h2>活動履歴</h2>
        <div class="hist" id="hist"><p class="empty">まだ記録はありません。</p></div>
      </section>
      <section class="card" aria-label="勤務記録">
        <h2>勤務記録</h2>
        <div id="work-history"><p class="empty">履歴を開くと取得します。</p></div>
      </section>
    </div>
  </div>
  <footer class="ver">SECURITY24 ver <?= htmlspecialchars(APP_VERSION) ?></footer>
</div>

<!-- 事案メッセージ受信ダイアログ -->
<div class="modal-veil hidden" id="msg-dialog">
  <div class="modal-box">
    <div class="m-head">お知らせ</div>
    <div class="m-body">発報メッセージを受信しました<br>発報メッセージを表示しますか<br><span id="msg-dialog-case" style="font-weight:800;color:var(--red)"></span></div>
    <div class="m-btns">
      <button class="m-yes" id="btn-msg-yes" type="button">はい</button>
      <button class="m-no" id="btn-msg-no" type="button">いいえ</button>
    </div>
  </div>
</div>

<!-- 業務メニューのシート -->
<div class="overlay sheet-overlay hidden" id="sheet-overlay">
  <div class="sheet">
    <div class="sheet-head">
      <h1 id="sheet-title">―</h1>
      <button class="sheet-close" id="btn-sheet-close" type="button">閉じる</button>
    </div>
    <div id="sheet-body"></div>
  </div>
</div>

<script>window.S24_POOLS = <?= json_encode($pools, JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="assets/terminal.js"></script>
<script src="assets/terminal-views.js"></script>
<script src="assets/terminal-map.js"></script>
<script src="assets/terminal-ui.js"></script>
<script>
if ('serviceWorker' in navigator) { navigator.serviceWorker.register('sw.js').catch(function () {}); }
</script>
</body>
</html>
