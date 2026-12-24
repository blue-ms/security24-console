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

function controller_action(PDO $pdo, array $user, string $action, int $now): void
{
    $label = controller_label($user);
    switch ($action) {
        case 'state': {
            $shift = active_shift($pdo);
            // 差分ポーリング: 版数が一致していれば重い一覧は読まず、隊員の位置だけ返す
            $rev = state_rev($pdo);
            $clientRev = isset($_POST['rev']) ? (int)$_POST['rev'] : -1;
            $clientShift = isset($_POST['rev_shift']) ? (int)$_POST['rev_shift'] : -1;
            if ($shift && $clientShift === (int)$shift['id'] && $clientRev >= 0 && $clientRev === $rev) {
                json_out(['ok' => true, 'unchanged' => true, 'rev' => $rev, 'server_now' => $now, 'version' => APP_VERSION,
                          'me' => ['label' => $label],
                          'shift' => ['id' => (int)$shift['id'], 'started_at' => (int)$shift['started_at'], 'mode' => $shift['mode'] ?? 'normal'],
                          'world' => ['speed' => world_speed($pdo), 'paused' => world_paused($pdo)],
                          'units' => fetch_units($pdo, (int)$shift['id'], $now)]);
            }
            $out = ['ok' => true, 'server_now' => $now, 'version' => APP_VERSION, 'rev' => $rev, 'me' => ['label' => $label], 'shift' => null,
                    'world' => ['speed' => world_speed($pdo), 'paused' => world_paused($pdo)]];
            if ($shift) {
                $out['shift'] = ['id' => (int)$shift['id'], 'started_at' => (int)$shift['started_at'], 'mode' => $shift['mode'] ?? 'normal'];
                $out['cases'] = array_map(fn($c) => case_summary($c, $now), fetch_cases($pdo, (int)$shift['id']));
                $out['units'] = fetch_units($pdo, (int)$shift['id'], $now);
                $out['stations'] = fetch_stations($pdo, (int)$shift['id']);
                $out['feed_signals'] = fetch_signals_feed($pdo, (int)$shift['id']);
                $out['feed_reports'] = fetch_reports_feed($pdo, (int)$shift['id'], $now);
                $out['calls'] = fetch_calls($pdo, (int)$shift['id'], (int)$user['id']);
                $out['controllers'] = fetch_controllers($pdo, (int)$shift['id']);
                $out['lock_duties'] = fetch_lock_duties($pdo, (int)$shift['id']);
                $out['key_loans'] = fetch_key_loans($pdo, (int)$shift['id']);
            }
            json_out($out);
        }
        case 'case_detail': {
            $c = get_case($pdo, (int)($_POST['case_id'] ?? 0));
            if (!$c) {
                throw new RuntimeException('案件が見つかりません');
            }
            json_out(['ok' => true, 'server_now' => $now, 'case' => case_detail($pdo, $c, $now)]);
        }
        case 'start_shift': {
            $id = start_shift($pdo, $label, (string)($_POST['mode'] ?? 'normal'));
            json_out(['ok' => true, 'shift_id' => $id]);
        }
        case 'end_shift': {
            $shift = active_shift($pdo);
            $summary = $shift ? shift_summary_data($pdo, $shift) : null;
            end_shift($pdo);
            if ($summary) {
                // 集計は終了前に取得済み（終了後は active 勤務が無くなるため）
                $summary['ended_at'] = $now;
                $summary['duration_sec'] = $now - $summary['started_at'];
            }
            json_out(['ok' => true, 'summary' => $summary]);
        }
        case 'shift_summary': {
            $stmt = $pdo->query('SELECT * FROM shifts ORDER BY id DESC LIMIT 1');
            $shift = $stmt->fetch();
            if (!$shift) {
                throw new RuntimeException('勤務がありません');
            }
            json_out(['ok' => true, 'summary' => shift_summary_data($pdo, $shift)]);
        }
        case 'set_speed': {
            $s = (int)($_POST['speed'] ?? 1);
            if (!in_array($s, [1, 2, 4, 8], true)) {
                throw new RuntimeException('速度は 1/2/4/8 のいずれかです');
            }
            meta_set($pdo, 'world_speed', (string)$s);
            json_out(['ok' => true, 'speed' => $s]);
        }
        case 'set_pause': {
            meta_set($pdo, 'world_paused', !empty($_POST['paused']) && $_POST['paused'] !== '0' ? '1' : '0');
            json_out(['ok' => true, 'paused' => world_paused($pdo)]);
        }
        case 'properties': {
            $shift = active_shift($pdo);
            if (!$shift) {
                throw new RuntimeException('勤務が開始されていません');
            }
            json_out(['ok' => true, 'server_now' => $now, 'properties' => fetch_properties($pdo, (int)$shift['id'])]);
        }
        case 'property_detail': {
            $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
            $stmt->execute([(int)($_POST['property_id'] ?? 0)]);
            $prop = $stmt->fetch();
            if (!$prop) {
                throw new RuntimeException('物件が見つかりません');
            }
            json_out(['ok' => true, 'server_now' => $now] + property_detail_data($pdo, $prop, $now));
        }
        case 'answer_call': {
            $stmt = $pdo->prepare('SELECT * FROM console_calls WHERE id = ?');
            $stmt->execute([(int)($_POST['call_id'] ?? 0)]);
            $call = $stmt->fetch();
            if (!$call || $call['state'] !== 'ringing') {
                throw new RuntimeException('着信中の入電がありません');
            }
            // 入電は宛先の卓（案件の担当管制員）だけが応答できる。他卓宛や、
            // 廃止した物件・契約先からの入電（kind='customer'）は対象にしない
            $callCase = !empty($call['case_id']) ? get_case($pdo, (int)$call['case_id']) : null;
            if (($call['kind'] ?? '') === 'customer' || !$callCase
                || $callCase['owner_kind'] !== 'human' || (int)$callCase['owner_user_id'] !== (int)$user['id']) {
                throw new RuntimeException('自卓宛の入電ではありません');
            }
            $method = ($_POST['method'] ?? 'text') === 'voice' ? 'voice' : 'text';
            $pdo->prepare("UPDATE console_calls SET state = 'done', method = ?, answered_at = ? WHERE id = ?")
                ->execute([$method, $now, $call['id']]);
            // 現着入電を開くのが遅れた場合、報告の作成は入電完了後に始める（ブルーの指示）。
            // 点検が既に終わっているNPC隊員は、ここから作成時間（30〜90秒）をかけて報告する
            if (($call['kind'] ?? '') === 'unit' && $callCase && !empty($callCase['unit_id'])) {
                $uq = $pdo->prepare('SELECT * FROM units WHERE id = ?');
                $uq->execute([$callCase['unit_id']]);
                $uu = $uq->fetch();
                if ($uu && $uu['kind'] === 'npc' && $uu['status'] === 'searching'
                    && (int)($uu['search_end'] ?? 0) > 0 && $now >= (int)$uu['search_end']) {
                    $newAt = $now + scaled_sec(random_int(30, 90), world_speed($pdo));
                    if ($newAt > (int)($uu['report_at'] ?? 0)) {
                        $pdo->prepare('UPDATE units SET report_at = ? WHERE id = ?')->execute([$newAt, $uu['id']]);
                    }
                }
            }
            if (!empty($call['case_id'])) {
                $c = get_case($pdo, (int)$call['case_id']);
                if ($c) {
                    // 確認の経過（方法）と入電の全文を信号履歴に記録する（正本
                    // confirmIncomingCall の文面: 入電応答＝音声で確認／入電確認＝
                    // テキストで確認（音声では聞かなかった））。報告の入電は結果も添える
                    $resultPart = '';
                    if (($call['kind'] ?? '') === 'unit' && !empty($c['report_json'])) {
                        $rep = json_decode($c['report_json'], true) ?: [];
                        if (!empty($rep['result']) || !empty($rep['summary'])) {
                            $resultPart = ' 確認結果：' . (!empty($rep['result']) ? '「' . $rep['result'] . '」' : '')
                                . (!empty($rep['summary']) ? ' ' . rtrim((string)$rep['summary'], '。') . '。' : '');
                        }
                    }
                    // 隊員からの発信は「隊員から入電」と明示する（ブルーの指示）。
                    // 緊急連絡先からの折り返し入電は隊員発信ではないので従来どおり
                    $fromOfficer = in_array($call['kind'] ?? '', ['unit', 'accident'], true);
                    add_signal($pdo, $c, $label,
                        ($fromOfficer ? '隊員から' : '') . ($method === 'voice' ? '入電応答' : '入電確認') . ' ― ' . $call['from_label'] . ' → ' . $call['prop_name']
                        . '：' . ($method === 'voice' ? '音声で確認' : 'テキストで確認（音声では聞かなかった）')
                        . '。内容：「' . $call['content'] . '」' . $resultPart);
                }
            }
            // 音声確認の場合は内容を返す（画面には出さず、コンソールが読み上げるだけ。
            // パネル表示用の取得では従来どおり音声確認分の内容は出さない）
            json_out(['ok' => true, 'content' => $call['content'], 'kind' => $call['kind'] ?? '',
                      'case_id' => !empty($call['case_id']) ? (int)$call['case_id'] : null]);
        }
        case 'dismiss_call': {
            $stmt = $pdo->prepare('SELECT * FROM console_calls WHERE id = ?');
            $stmt->execute([(int)($_POST['call_id'] ?? 0)]);
            $call = $stmt->fetch();
            if ($call && !empty($call['case_id'])) {
                $callCase = get_case($pdo, (int)$call['case_id']);
                if (!$callCase || $callCase['owner_kind'] !== 'human' || (int)$callCase['owner_user_id'] !== (int)$user['id']) {
                    throw new RuntimeException('自卓宛の入電ではありません');
                }
            }
            $pdo->prepare("UPDATE console_calls SET state = 'closed' WHERE id = ? AND state = 'done'")
                ->execute([(int)($_POST['call_id'] ?? 0)]);
            json_out(['ok' => true]);
        }
        case 'preventive': { // 管制員からの予防派遣: 隊員と行き先は管制員が選ぶ（事前選択なし）
            $shift = active_shift($pdo);
            if (!$shift) {
                throw new RuntimeException('勤務が開始されていません');
            }
            $stmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
            $stmt->execute([(int)($_POST['unit_id'] ?? 0)]);
            $unit = $stmt->fetch();
            if (!$unit || !in_array($unit['status'], ['standby', 'returning'], true)) {
                throw new RuntimeException('待機中または帰投中の隊員を選んでください');
            }
            if (meta_get($pdo, 'chain_' . (int)$unit['id'], '')) {
                throw new RuntimeException('その隊員は転戦のため帰所中です');
            }
            $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ? AND shift_id = ?');
            $stmt->execute([(int)($_POST['property_id'] ?? 0), $shift['id']]);
            $prop = $stmt->fetch();
            if (!$prop) {
                throw new RuntimeException('行き先の物件を選んでください');
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE property_id = ? AND state != 'closed'");
            $stmt->execute([$prop['id']]);
            if ((int)$stmt->fetchColumn() > 0) {
                throw new RuntimeException('対応中の案件がある物件です');
            }
            $no = alloc_reception_no($pdo, (int)$shift['id']);
            $zones = json_decode($prop['zones_json'], true) ?: [];
            $pdo->prepare('INSERT INTO cases (shift_id, reception_no, property_id, type, type_label, detail, zone_name, zone_idx, '
                . 'state, owner_kind, owner_user_id, owner_name, created_at) VALUES (?, ?, ?, \'patrol\', \'予防派遣\', \'予防派遣\', ?, 0, \'claimed\', \'human\', ?, ?, ?)')
                ->execute([$shift['id'], $no, $prop['id'], $zones[0]['name'] ?? '', $user['id'], $label, $now]);
            $newCase = get_case($pdo, (int)$pdo->lastInsertId());
            add_signal($pdo, $newCase, $label, '予防派遣 ― ' . $unit['label']);
            dispatch_unit($pdo, $newCase, $unit, $label);
            json_out(['ok' => true, 'case_id' => (int)$newCase['id']]);
        }
    }

    // 以下は案件操作（対象案件の取得と権限確認を共通化）
    $case = get_case($pdo, (int)($_POST['case_id'] ?? 0));
    if (!$case) {
        throw new RuntimeException('案件が見つかりません');
    }
    $mine = $case['owner_kind'] === 'human' && (int)$case['owner_user_id'] === (int)$user['id'];

    switch ($action) {
        case 'claim': {
            if ($case['state'] !== 'new') {
                throw new RuntimeException('既に受信確認済みです');
            }
            $claimStmt = $pdo->prepare("UPDATE cases SET state = 'claimed', owner_kind = 'human', owner_user_id = ?, owner_name = ?, claimed_at = ? WHERE id = ? AND state = 'new'");
            $claimStmt->execute([$user['id'], $label, $now, $case['id']]);
            if ($claimStmt->rowCount() === 0) {
                throw new RuntimeException('既に受信確認済みです');
            }
            add_signal($pdo, $case, $label, '受信確認 ― 管制員 ' . $user['name']);
            json_out(['ok' => true]);
        }
        case 'silence': {
            $pdo->prepare('UPDATE cases SET silenced = 1 WHERE id = ?')->execute([$case['id']]);
            add_signal($pdo, $case, $label, '音響停止');
            json_out(['ok' => true]);
        }
        case 'dispatch': {
            if (!$mine || $case['state'] !== 'claimed') {
                throw new RuntimeException('出動指令できる状態ではありません');
            }
            $stmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
            $stmt->execute([(int)($_POST['unit_id'] ?? 0)]);
            $unit = $stmt->fetch();
            if (!$unit || !in_array($unit['status'], ['standby', 'returning'], true)) {
                throw new RuntimeException('待機中または帰投中の隊員を選んでください');
            }
            if (meta_get($pdo, 'chain_' . (int)$unit['id'], '')) {
                throw new RuntimeException('その隊員は転戦のため帰所中です');
            }
            dispatch_unit($pdo, $case, $unit, $label);
            json_out(['ok' => true]);
        }
        case 'recall': { // 退却: 隊員を帰投させ、案件を受信確認済みへ戻す
            if (!$mine || !in_array($case['state'], ['dispatched', 'arrived', 'searching'], true)) {
                throw new RuntimeException('退却できる状態ではありません');
            }
            // 鍵のある物件への転戦として予約されている案件は、予約を取り消すだけにする
            // （隊員は前の案件から帰投中であり、その帰投はそのまま続く）
            if (!empty($case['unit_id']) && (int)(meta_get($pdo, 'chain_' . (int)$case['unit_id'], '0') ?? '0') === (int)$case['id']) {
                $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute(['chain_' . (int)$case['unit_id']]);
                $pdo->prepare("UPDATE cases SET state = 'claimed', unit_id = NULL WHERE id = ?")->execute([$case['id']]);
                add_signal($pdo, $case, $label, '転戦取消');
                json_out(['ok' => true]);
            }
            send_unit_returning($pdo, $case, $label, '退却 ― ' . $label);
            $pdo->prepare("UPDATE cases SET state = 'claimed', unit_id = NULL WHERE id = ?")->execute([$case['id']]);
            json_out(['ok' => true]);
        }
        case 'approve_report': { // 現場報告の確認・承認（承認されるまで隊員は帰投できない）
            if (!$mine || $case['state'] !== 'reported' || empty($case['report_json'])) {
                throw new RuntimeException('承認できる現場報告がありません');
            }
            if (!empty($case['report_approved_at'])) {
                throw new RuntimeException('承認済みです');
            }
            $pdo->prepare('UPDATE cases SET report_approved_at = ?, report_approved_by = ? WHERE id = ?')
                ->execute([$now, $label, $case['id']]);
            add_signal($pdo, $case, $label, '現場報告を承認 ― ' . $label);
            json_out(['ok' => true]);
        }
        case 'call_ec': {
            if (!$mine) {
                throw new RuntimeException('自分の案件のみ操作できます');
            }
            if ($case['call_state'] === 'calling' || $case['call_state'] === 'talking') {
                throw new RuntimeException('通話中です');
            }
            // 結果の決定・接続予定時刻の設定は start_ec_call（正本の二段階方式）
            start_ec_call($pdo, $case, $label);
            json_out(['ok' => true]);
        }
        case 'hangup_ec': {
            // 手動切断（正本 hangupEcCall）: 呼び出し中は応答前の取りやめ（不通に数えず、
            // 折り返しも発生させない）。通話中は結論が確定する前に終えたものとして
            // 保留中の結論を破棄する
            if (!$mine) {
                throw new RuntimeException('自分の案件のみ操作できます');
            }
            if ($case['call_state'] === 'calling') {
                $pdo->prepare("UPDATE cases SET call_state = 'done', call_outcome = ?, call_line = NULL, call_pending = NULL, call_reveal_at = NULL WHERE id = ?")
                    ->execute(['手動切断 — 応答前に管制が発信を取りやめました', $case['id']]);
                $ci = cust_info($case);
                add_signal($pdo, $case, $label, '緊急連絡先への発信を手動で切断 ― ' . $ci['ec_name'] . '：応答前。通話内容なし。');
            } elseif ($case['call_state'] === 'talking') {
                $pdo->prepare("UPDATE cases SET call_state = 'done', call_outcome = ?, call_line = NULL, call_pending = NULL, call_reveal_at = NULL WHERE id = ?")
                    ->execute(['手動切断（通話中）— 結論が確定する前に管制が通話を終了しました', $case['id']]);
                $ci = cust_info($case);
                add_signal($pdo, $case, $label, '緊急連絡先への通話を手動で終了 ― ' . $ci['ec_name'] . '：結論が確定する前に切断。通話内容による判定は行いませんでした。');
            } else {
                throw new RuntimeException('通話中ではありません');
            }
            json_out(['ok' => true]);
        }
        case 'call110':
        case 'call119': {
            if (!$mine) {
                throw new RuntimeException('自分の案件のみ操作できます');
            }
            $num = $action === 'call110' ? '110' : '119';
            $pdo->prepare("UPDATE cases SET called{$num} = 1, called{$num}_by = ? WHERE id = ?")->execute([$label, $case['id']]);
            add_signal($pdo, $case, $label, $num . '番通報 ― ' . $label);
            json_out(['ok' => true]);
        }
        case 'save_record': {
            if (!$mine) {
                throw new RuntimeException('自分の案件のみ操作できます');
            }
            $result = $_POST['record_result'] ?? '';
            if (!in_array($result, ['異常あり', '異常なし', '誤報'], true)) {
                throw new RuntimeException('異常有無を選んでください');
            }
            $pdo->prepare('UPDATE cases SET record_result = ?, record_summary = ? WHERE id = ?')
                ->execute([$result, (string)($_POST['record_summary'] ?? ''), $case['id']]);
            add_signal($pdo, $case, $label, '異常有無：' . $result);
            json_out(['ok' => true]);
        }
        case 'close_case': {
            if (!$mine) {
                throw new RuntimeException('自分の案件のみ操作できます');
            }
            if ($case['state'] === 'closed') {
                throw new RuntimeException('処理完了済みです');
            }
            if (empty($case['record_result'])) {
                throw new RuntimeException('異常有無を入力してください');
            }
            if (!empty($case['report_json']) && empty($case['report_approved_at'])) {
                throw new RuntimeException('現場報告が未承認です。先に承認してください');
            }
            if (!empty($case['unit_id'])) {
                $stmt = $pdo->prepare('SELECT status FROM units WHERE id = ?');
                $stmt->execute([$case['unit_id']]);
                $us = $stmt->fetchColumn();
                if (in_array($us, ['keyout', 'enroute', 'onscene', 'searching', 'reported'], true)) {
                    send_unit_returning($pdo, $case, $label, '帰投 ― ' . $label);
                }
            }
            $pdo->prepare("UPDATE cases SET state = 'closed', closed_at = ? WHERE id = ?")->execute([$now, $case['id']]);
            add_signal($pdo, $case, $label, '処理完了');
            officer_arm_on_close($pdo, $case);
            json_out(['ok' => true]);
        }
        case 'send_lock_duty': {
            $shift = active_shift($pdo);
            if (!$shift) {
                throw new RuntimeException('勤務がありません');
            }
            $pdo->prepare("UPDATE lock_duties SET state = 'sent', sent_by = ?, sent_at = ? WHERE id = ? AND shift_id = ? AND state = 'pending'")
                ->execute([$label, $now, (int)($_POST['duty_id'] ?? 0), (int)$shift['id']]);
            bump_state_rev($pdo);
            json_out(['ok' => true]);
        }
        case 'send_lock_all': {
            $shift = active_shift($pdo);
            if (!$shift) {
                throw new RuntimeException('勤務がありません');
            }
            $pdo->prepare("UPDATE lock_duties SET state = 'sent', sent_by = ?, sent_at = ? WHERE shift_id = ? AND state = 'pending'")
                ->execute([$label, $now, (int)$shift['id']]);
            bump_state_rev($pdo);
            json_out(['ok' => true]);
        }
        case 'send_lock_station': { // 待機所単位の一括送付（リストは待機所単位で扱う。ブルーの指示 2026-12-25）
            $shift = active_shift($pdo);
            if (!$shift) {
                throw new RuntimeException('勤務がありません');
            }
            $pdo->prepare("UPDATE lock_duties SET state = 'sent', sent_by = ?, sent_at = ? WHERE shift_id = ? AND station_id = ? AND state = 'pending'")
                ->execute([$label, $now, (int)$shift['id'], (int)($_POST['station_id'] ?? 0)]);
            bump_state_rev($pdo);
            json_out(['ok' => true]);
        }
    }
    json_out(['ok' => false, 'error' => '不明なアクションです']);
}

/* ================= 隊員 ================= */

function officer_action(PDO $pdo, array $user, string $action, int $now): void
{
    $shift = active_shift($pdo);
    $unit = $shift ? ensure_officer_unit($pdo, $user) : null;

    if ($action === 'state') {
        // 差分ポーリング: 版数が一致していれば案件一覧は読まず、自隊と全隊の動態だけ返す
        $rev = state_rev($pdo);
        $clientRev = isset($_POST['rev']) ? (int)$_POST['rev'] : -1;
        $clientShift = isset($_POST['rev_shift']) ? (int)$_POST['rev_shift'] : -1;
        if ($shift && $unit && $clientShift === (int)$shift['id'] && $clientRev >= 0 && $clientRev === $rev) {
            $units = fetch_units($pdo, (int)$shift['id'], $now);
            $light = ['ok' => true, 'unchanged' => true, 'rev' => $rev, 'server_now' => $now, 'version' => APP_VERSION,
                      'me' => ['name' => $user['name']],
                      'shift' => ['id' => (int)$shift['id'], 'started_at' => (int)$shift['started_at']],
                      'unit' => null, 'station_units' => [], 'all_units' => $units, 'station_name' => ''];
            foreach ($units as $u) {
                if ($u['id'] === (int)$unit['id']) {
                    $light['unit'] = $u;
                }
                if ($u['station_id'] === (int)$unit['station_id']) {
                    $light['station_units'][] = $u;
                }
            }
            $stmt = $pdo->prepare('SELECT name FROM stations WHERE id = ?');
            $stmt->execute([$unit['station_id']]);
            $light['station_name'] = $stmt->fetchColumn() ?: '';
            json_out($light);
        }
        $out = ['ok' => true, 'server_now' => $now, 'version' => APP_VERSION, 'rev' => $rev,
                'me' => ['name' => $user['name']], 'shift' => null, 'unit' => null, 'my_case' => null,
                'area_cases' => [], 'station_units' => [], 'area_properties' => []];
        if ($shift && $unit) {
            $out['shift'] = ['id' => (int)$shift['id'], 'started_at' => (int)$shift['started_at']];
            $units = fetch_units($pdo, (int)$shift['id'], $now);
            foreach ($units as $u) {
                if ($u['id'] === (int)$unit['id']) {
                    $out['unit'] = $u;
                }
                if ($u['station_id'] === (int)$unit['station_id']) {
                    $out['station_units'][] = $u;
                }
            }
            $stmt = $pdo->prepare('SELECT name FROM stations WHERE id = ?');
            $stmt->execute([$unit['station_id']]);
            $out['station_name'] = $stmt->fetchColumn() ?: '';
            if (!empty($unit['case_id'])) {
                $c = get_case($pdo, (int)$unit['case_id']);
                if ($c) {
                    $out['my_case'] = case_detail($pdo, $c, $now);
                }
            }
            // 鍵のある物件への転戦が予約されている場合は、帰所後の行き先を端末にも出す
            $chainId = (int)(meta_get($pdo, 'chain_' . (int)$unit['id'], '0') ?? '0');
            if ($chainId > 0) {
                $nc = get_case($pdo, $chainId);
                if ($nc) {
                    $out['next_case'] = case_summary($nc, $now);
                }
            }
            $out['area_cases'] = array_map(fn($c) => case_summary($c, $now), fetch_cases($pdo, (int)$shift['id'], (int)$unit['station_id']));
            // 全体の事案情報も端末で見られるようにする（ブルーの指示）。要約のみ・閲覧のみ
            $out['all_cases'] = array_map(fn($c) => case_summary($c, $now), fetch_cases($pdo, (int)$shift['id']));
            $stmt = $pdo->prepare('SELECT id, name, addr FROM properties WHERE station_id = ? ORDER BY name');
            $stmt->execute([$unit['station_id']]);
            $out['area_properties'] = array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name'], 'addr' => $p['addr']], $stmt->fetchAll());
            // 全隊の動態（他待機所の隊員も位置表示する。レガシー端末の「全隊の動態」と同じ）
            $out['all_units'] = $units;
            // 鍵の未返納件数（自待機所）
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM key_loans WHERE shift_id = ? AND station_id = ? AND back_at IS NULL');
            $stmt->execute([$shift['id'], $unit['station_id']]);
            $out['keys_out_count'] = (int)$stmt->fetchColumn();
            // 自待機所の施解錠リスト（端末でも扱える。ブルーの指示 2026-12-25）
            $out['lock_duties'] = fetch_lock_duties_for_station($pdo, (int)$shift['id'], (int)$unit['station_id']);
        }
        json_out($out);
    }

    if (!$shift || !$unit) {
        throw new RuntimeException('勤務が開始されていません');
    }
    $case = !empty($unit['case_id']) ? get_case($pdo, (int)$unit['case_id']) : null;

    // 案件に依存しないアクション（GPS・鍵・連絡・履歴）
    switch ($action) {
        case 'property_detail': { // 物件の詳細情報（閲覧のみ。物件情報・発報一覧から見る）
            $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
            $stmt->execute([(int)($_POST['property_id'] ?? 0)]);
            $prop = $stmt->fetch();
            if (!$prop) {
                throw new RuntimeException('物件が見つかりません');
            }
            json_out(['ok' => true, 'server_now' => $now] + property_detail_data($pdo, $prop, $now));
        }
        case 'case_signals': { // 事案の信号履歴（閲覧のみ。端末の事案詳細から見る）
            $cid = (int)($_POST['case_id'] ?? 0);
            $c = $cid ? get_case($pdo, $cid) : null;
            // 全体の事案情報が見られる方針に合わせ、現在の勤務の案件なら管轄外でも閲覧可
            if (!$c || (int)$c['shift_id'] !== (int)$shift['id']) {
                throw new RuntimeException('この事案の記録は閲覧できません');
            }
            $stmt = $pdo->prepare('SELECT at, actor, text FROM signals WHERE case_id = ? ORDER BY id');
            $stmt->execute([$cid]);
            $sigs = array_map(fn($s) => ['at' => (int)$s['at'], 'actor' => $s['actor'], 'text' => $s['text']], $stmt->fetchAll());
            json_out(['ok' => true, 'signals' => $sigs]);
        }
        case 'gps': { // 端末の実GPS送信（位置情報で実GPSを選んだときだけ端末が送る）
            $lat = (float)($_POST['lat'] ?? 0);
            $lng = (float)($_POST['lng'] ?? 0);
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat === 0.0 && $lng === 0.0)) {
                throw new RuntimeException('位置が取得できていません');
            }
            $pdo->prepare('UPDATE units SET gps_lat = ?, gps_lng = ?, gps_at = ? WHERE id = ?')
                ->execute([$lat, $lng, $now, $unit['id']]);
            json_out(['ok' => true]);
        }
        case 'key_list': {
            $stmt = $pdo->prepare('SELECT * FROM properties WHERE station_id = ? ORDER BY name');
            $stmt->execute([$unit['station_id']]);
            $props = array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name'], 'addr' => $p['addr'],
                                           'key_label' => key_label_for($p), 'has_key' => (int)($p['has_key'] ?? 1), 'code' => $p['code']], $stmt->fetchAll());
            $stmt = $pdo->prepare('SELECT kl.*, p.name AS prop_name FROM key_loans kl JOIN properties p ON p.id = kl.property_id '
                . 'WHERE kl.shift_id = ? AND kl.station_id = ? ORDER BY kl.id DESC LIMIT 100');
            $stmt->execute([$shift['id'], $unit['station_id']]);
            $loans = array_map(fn($r) => ['id' => (int)$r['id'], 'property_id' => (int)$r['property_id'], 'prop_name' => $r['prop_name'],
                                           'key_label' => $r['key_label'], 'borrower' => $r['borrower'], 'unit_label' => $r['unit_label'],
                                           'out_at' => (int)$r['out_at'], 'back_at' => $r['back_at'] ? (int)$r['back_at'] : null], $stmt->fetchAll());
            json_out(['ok' => true, 'properties' => $props, 'loans' => $loans]);
        }
        case 'key_out': {
            $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ? AND station_id = ?');
            $stmt->execute([(int)($_POST['property_id'] ?? 0), $unit['station_id']]);
            $prop = $stmt->fetch();
            $borrower = trim((string)($_POST['borrower'] ?? ''));
            if (!$prop) {
                throw new RuntimeException('自待機所の担当物件を選んでください');
            }
            if ((int)($prop['has_key'] ?? 1) === 0) {
                throw new RuntimeException('鍵のない物件です');
            }
            if ($borrower === '') {
                throw new RuntimeException('借りる人の名前を入力してください');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM key_loans WHERE shift_id = ? AND property_id = ? AND back_at IS NULL');
            $stmt->execute([$shift['id'], $prop['id']]);
            if ((int)$stmt->fetchColumn() > 0) {
                throw new RuntimeException('その鍵は貸出中です');
            }
            $pdo->prepare('INSERT INTO key_loans (shift_id, station_id, property_id, key_label, borrower, unit_label, out_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$shift['id'], $unit['station_id'], $prop['id'], key_label_for($prop), $borrower, $unit['label'], $now]);
            // 手動の出納操作も信号履歴に残す（ブルーの指示）。信号は案件に紐づくため、
            // その物件で対応中の案件がある場合にその案件の履歴へ記録する
            $kc = active_case_for_property($pdo, (int)$shift['id'], (int)$prop['id']);
            if ($kc) {
                add_signal($pdo, $kc, $unit['label'], '鍵出納 ― ' . $borrower . '（' . key_label_for($prop) . '）');
            }
            json_out(['ok' => true]);
        }
        case 'key_back': {
            $stmt = $pdo->prepare('SELECT * FROM key_loans WHERE id = ? AND shift_id = ? AND station_id = ? AND back_at IS NULL');
            $stmt->execute([(int)($_POST['loan_id'] ?? 0), $shift['id'], $unit['station_id']]);
            $loan = $stmt->fetch();
            if (!$loan) {
                throw new RuntimeException('貸出中の記録がありません');
            }
            $pdo->prepare('UPDATE key_loans SET back_at = ? WHERE id = ?')->execute([$now, (int)$_POST['loan_id']]);
            $kc = active_case_for_property($pdo, (int)$shift['id'], (int)$loan['property_id']);
            if ($kc) {
                add_signal($pdo, $kc, $unit['label'], '鍵返納 ― ' . $loan['borrower'] . '（' . $loan['key_label'] . '）');
            }
            json_out(['ok' => true]);
        }
        case 'duty_depart': { // 施解錠への出向（端末の施解錠リストから。ブルーの指示 2026-12-25）
            if (($unit['status'] ?? '') !== 'standby' || !empty($unit['case_id']) || !empty($unit['duty_id'])) {
                throw new RuntimeException('待機中のみ出向できます');
            }
            $stmt = $pdo->prepare('SELECT * FROM lock_duties WHERE id = ? AND shift_id = ? AND station_id = ?');
            $stmt->execute([(int)($_POST['duty_id'] ?? 0), $shift['id'], $unit['station_id']]);
            $duty = $stmt->fetch();
            if (!$duty) {
                throw new RuntimeException('自待機所の施解錠リストにありません');
            }
            $phase = $duty['state'] === 'sent' ? 'unlock' : ($duty['state'] === 'unlocked' ? 'lock' : null);
            if ($phase === null) {
                throw new RuntimeException('まだ送付されていないか、完了済みの依頼です');
            }
            $busy = $pdo->prepare('SELECT COUNT(*) FROM units WHERE duty_id = ?');
            $busy->execute([(int)$duty['id']]);
            if ((int)$busy->fetchColumn() > 0) {
                throw new RuntimeException('他の隊員が出向中です');
            }
            $stmt = $pdo->prepare('SELECT u.*, s.lat AS s_lat, s.lng AS s_lng FROM units u JOIN stations s ON s.id = u.station_id WHERE u.id = ?');
            $stmt->execute([$unit['id']]);
            $u2 = $stmt->fetch();
            if (!$u2) {
                throw new RuntimeException('隊員情報が見つかりません');
            }
            begin_lock_visit($pdo, $duty, $u2, $phase, $now, false);
            json_out(['ok' => true]);
        }
        case 'duty_arrive': { // 施解錠の現着（案件の現着と同じ85%／実GPSルール）
            if (empty($unit['duty_id']) || ($unit['status'] ?? '') !== 'dutyout') {
                throw new RuntimeException('現着できる状態ではありません');
            }
            [, , $prog] = unit_pos($unit, $now);
            $realGps = ($unit['kind'] ?? '') === 'human' && (
                (($_POST['gps_mode'] ?? '') === 'real')
                || (!empty($unit['gps_at']) && ($now - (int)$unit['gps_at']) <= 180 && ($unit['gps_lat'] ?? null) !== null)
            );
            if ($prog < 0.85 && !$realGps) {
                throw new RuntimeException('まだ現着できません');
            }
            $pdo->prepare("UPDATE units SET status = 'onscene' WHERE id = ?")->execute([$unit['id']]);
            bump_state_rev($pdo);
            json_out(['ok' => true]);
        }
        case 'duty_done': { // 施解錠の現地作業の完了（解錠／施錠）→ 帰投へ
            if (empty($unit['duty_id']) || ($unit['status'] ?? '') !== 'onscene') {
                throw new RuntimeException('作業を完了できる状態ではありません');
            }
            finish_lock_visit($pdo, $unit, $now);
            json_out(['ok' => true]);
        }
        case 'my_history': { // 自分が対応した案件の一覧（勤務記録サマリ用）
            $stmt = $pdo->prepare('SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.unit_id = ? ORDER BY c.id DESC LIMIT 100');
            $stmt->execute([$shift['id'], $unit['id']]);
            $items = [];
            $byResult = [];
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if (!$c) {
                    continue;
                }
                $rep = !empty($c['report_json']) ? json_decode($c['report_json'], true) : null;
                if ($rep && !empty($rep['draft'])) {
                    $rep = null;
                }
                $items[] = case_summary($c, $now) + ['report' => $rep, 'record_result' => $c['record_result'],
                                                     'closed_at' => $c['closed_at'] ? (int)$c['closed_at'] : null];
                $r = $c['record_result'] ?? ($rep['result'] ?? null);
                if ($r) {
                    $byResult[$r] = ($byResult[$r] ?? 0) + 1;
                }
            }
            json_out(['ok' => true, 'items' => $items, 'by_result' => $byResult,
                        'shift_started_at' => (int)$shift['started_at']]);
        }
    }

    switch ($action) {
        case 'view_case': {
            if ($case) {
                $pdo->prepare('UPDATE cases SET msg_viewed = 1 WHERE id = ?')->execute([$case['id']]);
                // メッセージ確認が済んだら鍵の出納の予定を立てる（確認と出納は同時ではない。
                // 確認→出納→出発の順で、それぞれにラグがある。ブルーの指示）
                if ($unit && ($unit['status'] ?? '') === 'keyout' && ($case['state'] ?? '') === 'dispatched') {
                    schedule_key_checkout($pdo, $unit);
                }
            }
            json_out(['ok' => true]);
        }
        case 'arrive': {
            if (!$case || $unit['status'] !== 'enroute') {
                throw new RuntimeException('現着できる状態ではありません');
            }
            [, , $prog] = unit_pos($unit, $now);
            // 実GPSモードの隊員は進行度に関係なく現着できる（正本 mobile.html と同じ）。
            // 実GPSの判定は、端末が実GPSを申告しているか、直近（3分以内）の実GPS送信が
            // あるかで見る（3分は world.php の実GPS位置の鮮度判定と同じ）
            $realGps = ($unit['kind'] ?? '') === 'human' && (
                (($_POST['gps_mode'] ?? '') === 'real')
                || (!empty($unit['gps_at']) && ($now - (int)$unit['gps_at']) <= 180 && ($unit['gps_lat'] ?? null) !== null)
            );
            if ($prog < 0.85 && !$realGps) {
                throw new RuntimeException('まだ現着できません');
            }
            $pdo->prepare("UPDATE units SET status = 'onscene' WHERE id = ?")->execute([$unit['id']]);
            $pdo->prepare("UPDATE cases SET state = 'arrived', arrived_at = ? WHERE id = ?")->execute([$now, $case['id']]);
            add_signal($pdo, $case, $unit['label'], '現着 ― ' . $unit['label']);
            json_out(['ok' => true]);
        }
        case 'arrive_home': { // 帰所完了: 帰投中の隊員が待機所への帰着を自分で確定する（現着と同じ85%／実GPSルール）
            if ($unit['status'] !== 'returning') {
                throw new RuntimeException('帰投中ではありません');
            }
            [, , $prog] = unit_pos($unit, $now);
            $realGps = ($unit['kind'] ?? '') === 'human' && (
                (($_POST['gps_mode'] ?? '') === 'real')
                || (!empty($unit['gps_at']) && ($now - (int)$unit['gps_at']) <= 180 && ($unit['gps_lat'] ?? null) !== null)
            );
            if ($prog < 0.85 && !$realGps) {
                throw new RuntimeException('まだ帰所できません');
            }
            // 鍵のある物件への転戦が予約されていれば、帰着からそのまま出動フローへつなぐ
            arrive_station($pdo, $unit);
            json_out(['ok' => true]);
        }
        case 'check_zone': {
            if (!$case || !in_array($case['state'], ['arrived', 'searching'], true)) {
                throw new RuntimeException('検索できる状態ではありません');
            }
            $rep = !empty($case['report_json']) ? (json_decode($case['report_json'], true) ?: []) : [];
            $zones = $rep['zones'] ?? [];
            $zones[(string)($_POST['zone_idx'] ?? '0')] = [
                'result' => (string)($_POST['result'] ?? ''),
                'detail' => (string)($_POST['detail'] ?? ''),
                'cause' => (string)($_POST['cause'] ?? ''),
            ];
            $rep['draft'] = true;
            $rep['zones'] = $zones;
            $pdo->prepare('UPDATE cases SET report_json = ? WHERE id = ?')
                ->execute([json_encode($rep, JSON_UNESCAPED_UNICODE), $case['id']]);
            if ($case['state'] === 'arrived') {
                $pdo->prepare("UPDATE cases SET state = 'searching', search_at = ? WHERE id = ?")->execute([$now, $case['id']]);
                $pdo->prepare("UPDATE units SET status = 'searching' WHERE id = ?")->execute([$unit['id']]);
            }
            json_out(['ok' => true]);
        }
        case 'call110':
        case 'call119': { // 端末からの通報ボタン（押した事実を記録。既に通報済みなら二重にしない）
            if (!$case) {
                throw new RuntimeException('対応中の案件がありません');
            }
            $num = $action === 'call110' ? '110' : '119';
            if ((int)$case['called' . $num] === 1) {
                throw new RuntimeException($num . '番は通報済みです');
            }
            $pdo->prepare("UPDATE cases SET called{$num} = 1, called{$num}_by = ? WHERE id = ?")
                ->execute([$unit['label'] . '（端末から）', $case['id']]);
            add_signal($pdo, $case, $unit['label'], $num . '番通報 ― ' . $unit['label'] . '（端末から）');
            json_out(['ok' => true]);
        }
        case 'submit_report': {
            if (!$case || !in_array($case['state'], ['arrived', 'searching'], true)) {
                throw new RuntimeException('報告できる状態ではありません');
            }
            $summary = trim((string)($_POST['summary'] ?? ''));
            if ($summary === '') {
                throw new RuntimeException('概要を入力してください');
            }
            $rep = !empty($case['report_json']) ? (json_decode($case['report_json'], true) ?: []) : [];
            $zoneSel = $rep['zones'] ?? [];
            $zones = json_decode($case['zones_json'], true) ?: [];
            $need = count($zones) + ((int)$case['is_double'] === 1 ? 1 : 0);
            if (count($zoneSel) < $need) {
                throw new RuntimeException('全ゾーンの点検結果を選んでください');
            }
            // 現場報告の異常有無・内容・原因は隊員本人が選ぶ（未選択では報告できない。事前選択はしない）
            $selResult = (string)($_POST['sel_result'] ?? '');
            if (!in_array($selResult, ['異常あり', '異常なし', '誤報'], true)) {
                throw new RuntimeException('現場報告の異常有無を選んでください');
            }
            $selDetail = (string)($_POST['sel_detail'] ?? '');
            $selCause = (string)($_POST['sel_cause'] ?? '');
            if ($selResult === '異常あり') {
                $pool = $case['type'] === 'patrol' ? PATROL_DETAIL_POOL : (DETAIL_POOLS[$case['type_label']] ?? DETAIL_POOLS['侵入警報']);
                if (!in_array($selDetail, $pool, true)) {
                    throw new RuntimeException('異常の内容を選んでください');
                }
                if (!in_array($selCause, CAUSE_OPTIONS, true)) {
                    throw new RuntimeException('原因を選んでください');
                }
            } elseif ($selResult === '誤報') {
                $selDetail = '';
                if (!in_array($selCause, FALSE_CAUSE_OPTIONS, true)) {
                    throw new RuntimeException('誤報の原因を選んでください');
                }
            } else {
                $selDetail = '';
                $selCause = '';
            }
            $result = $selResult;
            $detail = $selDetail;
            $cause = $selCause;
            $final = ['result' => $result, 'detail' => $detail, 'cause' => $cause, 'summary' => $summary,
                      'by' => $unit['label'], 'at' => $now, 'zones' => $zoneSel];
            $pdo->prepare("UPDATE cases SET state = 'reported', report_json = ? WHERE id = ?")
                ->execute([json_encode($final, JSON_UNESCAPED_UNICODE), $case['id']]);
            $pdo->prepare("UPDATE units SET status = 'reported', report_at = ? WHERE id = ?")->execute([$now, $unit['id']]);
            add_signal($pdo, $case, $unit['label'], '現場報告 ― ' . $result . ($detail ? '（' . $detail . '）' : '') . '：' . $summary);
            // 所見に基づく通報（侵入・犯罪の形跡→110、火災→119）
            // 二重警報の案件では現場の隊員は110番通報をしない（正本の分担。119は従来どおり）
            $call = null;
            if ($result === '異常あり') {
                if (in_array($detail, DETAIL_CALL110, true)) {
                    $call = '110';
                } elseif (in_array($case['type_label'], DETAIL_CALL119_TYPES, true)) {
                    $call = '119';
                }
            }
            if ($call === '110' && (int)$case['is_double'] === 1) {
                $call = null;
            }
            if ($call === '110' && !(int)$case['called110']) {
                $pdo->prepare('UPDATE cases SET called110 = 1, called110_by = ? WHERE id = ?')->execute([$unit['label'] . '（現場から）', $case['id']]);
                add_signal($pdo, $case, $unit['label'], '110番通報 ― ' . $unit['label'] . '（現場から）');
            }
            if ($call === '119' && !(int)$case['called119']) {
                $pdo->prepare('UPDATE cases SET called119 = 1, called119_by = ? WHERE id = ?')->execute([$unit['label'] . '（現場から）', $case['id']]);
                add_signal($pdo, $case, $unit['label'], '119番通報 ― ' . $unit['label'] . '（現場から）');
            }
            json_out(['ok' => true]);
        }
        case 'return_self': { // 緊急出動: 報告が管制員に承認されたら、隊員が自分の操作で帰投する
            if (!$case || $case['type'] === 'patrol' || $case['state'] !== 'reported') {
                throw new RuntimeException('帰投できる状態ではありません');
            }
            if (empty($case['report_approved_at'])) {
                throw new RuntimeException('現場報告が未承認です。管制員の承認を待ってください');
            }
            send_unit_returning($pdo, $case, $unit['label'], '帰投 ― ' . $unit['label']);
            json_out(['ok' => true]);
        }
        case 'return_home': { // 予防派遣: 報告後に自分の判断で帰投し、案件を閉じる
            if (!$case || $case['type'] !== 'patrol' || $case['state'] !== 'reported') {
                throw new RuntimeException('帰投できる状態ではありません');
            }
            $rep = json_decode($case['report_json'], true) ?: [];
            send_unit_returning($pdo, $case, $unit['label'], '帰投 ― ' . $unit['label']);
            $pdo->prepare('UPDATE cases SET record_result = ?, state = \'closed\', closed_at = ? WHERE id = ?')
                ->execute([$rep['result'] ?? '異常なし', $now, $case['id']]);
            add_signal($pdo, $case, $unit['label'], '処理完了');
            json_out(['ok' => true]);
        }
        case 'preventive': { // 予防派遣: 行き先は隊員が選ぶ（未選択では出動できない）。帰投中からも可（ブルーの指示）
            if (!in_array($unit['status'], ['standby', 'returning'], true)) {
                throw new RuntimeException('待機中または帰投中のみ予防派遣できます');
            }
            if (meta_get($pdo, 'chain_' . (int)$unit['id'], '')) {
                throw new RuntimeException('転戦のため帰所中です');
            }
            $propId = (int)($_POST['property_id'] ?? 0);
            if (!$propId) {
                throw new RuntimeException('行き先の物件を選んでください');
            }
            $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ? AND station_id = ?');
            $stmt->execute([$propId, $unit['station_id']]);
            $prop = $stmt->fetch();
            if (!$prop) {
                throw new RuntimeException('担当エリアの物件を選んでください');
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE property_id = ? AND state != 'closed'");
            $stmt->execute([$propId]);
            if ((int)$stmt->fetchColumn() > 0) {
                throw new RuntimeException('対応中の案件がある物件です');
            }
            $op = OTHER_OPS[(int)$unit['station_id'] % count(OTHER_OPS)];
            $ownerName = $op['name'] . '（' . $op['id'] . '）';
            $no = alloc_reception_no($pdo, (int)$shift['id']);
            $zones = json_decode($prop['zones_json'], true) ?: [];
            $pdo->prepare('INSERT INTO cases (shift_id, reception_no, property_id, type, type_label, detail, zone_name, zone_idx, '
                . 'state, owner_kind, owner_name, msg_viewed, created_at) VALUES (?, ?, ?, \'patrol\', \'予防派遣\', \'予防派遣\', ?, 0, \'claimed\', \'npc\', ?, 1, ?)')
                ->execute([$shift['id'], $no, $propId, $zones[0]['name'] ?? '', $ownerName, $now]);
            $newCase = get_case($pdo, (int)$pdo->lastInsertId());
            add_signal($pdo, $newCase, $unit['label'], '予防派遣 ― ' . $unit['label']);
            dispatch_unit($pdo, $newCase, $unit, $ownerName);
            json_out(['ok' => true]);
        }
    }
    json_out(['ok' => false, 'error' => '不明なアクションです']);
}
