<?php
// JSON API。コンソール／端末の双方がここをポーリングする。
// リクエストのたびに遅延tick（advance_world）で世界を経過時間分だけ進める。
// cron は「誰も接続していない間」の保険であり、進行の本体はここ＋cronの併用。

declare(strict_types=1);
ini_set('display_errors', '0'); // JSON応答にPHPの警告表示を混ぜない（エラーは logs/ へ残す）
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function json_out(array $data): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        app_log('api: json_encode failed: ' . json_last_error_msg());
        $json = '{"ok":false,"error":"応答の生成に失敗しました"}';
    }
    echo $json;
    exit;
}

$user = current_user();
if (!$user) {
    http_response_code(401);
    json_out(['ok' => false, 'error' => 'ログインが必要です']);
}

try {
    $pdo = db();
} catch (Throwable $e) {
    app_log_throwable('api: db connect', $e);
    json_out(['ok' => false, 'error' => 'データベースに接続できません（詳細はサーバーの logs/ を確認してください）']);
}
try {
    advance_world($pdo, false); // 遅延tick（15秒スロットル＋多重実行防止は関数内）
} catch (Throwable $e) {
    // 進行の失敗は握りつぶさずログへ残す（状態取得は続行する）
    app_log_throwable('api: advance_world', $e);
}

$action = $_POST['action'] ?? '';
$now = time();

try {
    // 差分ポーリング: 読み取り専用以外のアクションは世界の版数を上げる
    // （実行前に上げる。失敗しても次回ポーリングが全件になるだけで実害なし）
    if (!in_array($action, ['state', 'case_detail', 'property_detail', 'properties', 'summary'], true)) {
        bump_state_rev($pdo);
    }
    if ($action === 'route_report') {
        route_report_action($pdo, $user, $now); // 道路ルートの取得結果の報告（管制員・隊員共通）
    }
    if ($user['role'] === 'controller') {
        controller_action($pdo, $user, $action, $now);
    } else {
        officer_action($pdo, $user, $action, $now);
    }
    json_out(['ok' => false, 'error' => '不明なアクションです']);
} catch (Throwable $e) {
    app_log_throwable('api: action=' . $action . ' role=' . $user['role'], $e);
    json_out(['ok' => false, 'error' => $e->getMessage()]);
}

/* ================= 道路ルート（OSRM）の取得結果の報告 =================
   経路の取得自体は画面側ブラウザが行う（正本と同じ）。取得結果はサーバー側に
   保持し、管制卓・隊員端末で共有する。以後の出動指令の ETA と動態は、
   保持済みの道路ルートがあればその実距離・実時間を使う。取得できなかった
   ペアは fail として保持し、直線にフォールバックする（再取得しない） */
function route_report_action(PDO $pdo, array $user, int $now): void
{
    $shift = active_shift($pdo);
    if (!$shift) {
        throw new RuntimeException('勤務が開始されていません');
    }
    $stationId = (int)($_POST['station_id'] ?? 0);
    $propertyId = (int)($_POST['property_id'] ?? 0);
    $stmt = $pdo->prepare('SELECT id FROM stations WHERE id = ? AND shift_id = ?');
    $stmt->execute([$stationId, $shift['id']]);
    if (!$stmt->fetch()) {
        throw new RuntimeException('待機所が見つかりません');
    }
    $stmt = $pdo->prepare('SELECT id FROM properties WHERE id = ? AND shift_id = ?');
    $stmt->execute([$propertyId, $shift['id']]);
    if (!$stmt->fetch()) {
        throw new RuntimeException('物件が見つかりません');
    }
    $status = ($_POST['status'] ?? '') === 'ok' ? 'ok' : 'fail';
    $km = null;
    $mins = null;
    $coords = null;
    if ($status === 'ok') {
        $km = (float)($_POST['km'] ?? 0);
        $mins = (int)($_POST['mins'] ?? 0);
        $raw = json_decode((string)($_POST['coords'] ?? ''), true);
        if (is_array($raw)) {
            $coords = [];
            foreach ($raw as $pt) {
                if (is_array($pt) && isset($pt[0], $pt[1]) && is_numeric($pt[0]) && is_numeric($pt[1])) {
                    $coords[] = [(float)$pt[0], (float)$pt[1]];
                }
                if (count($coords) >= 2000) {
                    break;
                }
            }
        }
        if (!$coords || count($coords) < 2 || $km <= 0 || $mins <= 0) {
            $status = 'fail';
            $km = null;
            $mins = null;
            $coords = null;
        }
    }
    save_route($pdo, (int)$shift['id'], $stationId, $propertyId, $status, $km, $mins, $coords);
    if ($status === 'ok' && $coords) {
        /* 受令後に取得できた道路ルートを、移動中の隊員にもその場で反映する。
           従来は保持（キャッシュ）にしか入らず、その隊員の地図では直線のまま、
           ルートが効くのは次回以降の同じペアの出動からだった（ブルーの確認への対応）。
           帰投中は同じ経路の逆向きを入れる。移動の進捗・到着予定は変えない */
        $enc = json_encode($coords, JSON_UNESCAPED_UNICODE);
        $encRev = json_encode(array_reverse($coords), JSON_UNESCAPED_UNICODE);
        $pdo->prepare("UPDATE units u JOIN cases c ON c.id = u.case_id SET u.route_json = ?, u.route_kind = 'road' WHERE u.shift_id = ? AND u.station_id = ? AND u.status IN ('enroute','accident') AND c.property_id = ?")
            ->execute([$enc, (int)$shift['id'], $stationId, $propertyId]);
        $pdo->prepare("UPDATE units u JOIN cases c ON c.id = u.case_id SET u.route_json = ?, u.route_kind = 'road' WHERE u.shift_id = ? AND u.station_id = ? AND u.status = 'returning' AND c.property_id = ?")
            ->execute([$encRev, (int)$shift['id'], $stationId, $propertyId]);
    }
    json_out(['ok' => true, 'status' => $status]);
}

/* ================= 管制員 ================= */

/* ================= 隊員 ================= */
