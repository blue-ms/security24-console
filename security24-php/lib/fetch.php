<?php
// 状態の組み立てと取得: 管制コンソール・隊員端末への応答データ、施解錠リスト、物件一覧、全体フィード、勤務記録。

/* ---------- 状態の組み立て ---------- */

function case_summary(array $c, int $now): array
{
    return [
        'id' => (int)$c['id'],
        'property_id' => isset($c['property_id']) ? (int)$c['property_id'] : null,
        'reception_no' => (int)$c['reception_no'],
        'type' => $c['type'],
        'type_label' => $c['type_label'],
        'detail' => $c['detail'],
        'zone_name' => $c['zone_name'],
        'state' => $c['state'],
        'prop_name' => $c['prop_name'],
        'prop_area' => $c['prop_area'],
        'prop_lat' => isset($c['prop_lat']) ? (float)$c['prop_lat'] : null,
        'prop_lng' => isset($c['prop_lng']) ? (float)$c['prop_lng'] : null,
        'owner_kind' => $c['owner_kind'],
        'owner_name' => $c['owner_name'],
        'prop_station_id' => isset($c['prop_station_id']) ? (int)$c['prop_station_id'] : null,
        'search_at' => !empty($c['search_at']) ? (int)$c['search_at'] : null,
        'unit_label' => $c['unit_label'] ?? '',
        'silenced' => (int)$c['silenced'] === 1,
        'is_double' => (int)$c['is_double'] === 1,
        'accident' => (int)($c['accident'] ?? 0) === 1,
        'accident_count' => (int)($c['accident_count'] ?? 0),
        'call_state' => $c['call_state'] ?? 'none',
        // 通話中だけ、相手の発話文を読み上げ用に渡す（結論は含まない）
        'call_line' => (($c['call_state'] ?? '') === 'talking') ? ($c['call_line'] ?? null) : null,
        'call_result_at' => !empty($c['call_result_at']) ? (int)$c['call_result_at'] : null,
        'has_notice' => !empty($c['prior_notice_json']),
        'created_at' => (int)$c['created_at'],
        'age_sec' => $now - (int)$c['created_at'],
    ];
}

function case_detail(PDO $pdo, array $c, int $now): array
{
    $d = case_summary($c, $now);
    $d += [
        'prop_addr' => $c['prop_addr'],
        'cust_no' => $c['cust_no'],
        'prop_code' => $c['prop_code'],
        'prop_has_key' => (int)($c['prop_has_key'] ?? 1),
        'machine_no' => $c['machine_no'],
        'ec_center' => (int)$c['ec_center'] === 1,
        'prop_lat' => (float)$c['prop_lat'],
        'prop_lng' => (float)$c['prop_lng'],
        'zones' => json_decode($c['zones_json'], true) ?: [],
        'double_zone_name' => $c['double_zone_name'],
        'notice' => !empty($c['prior_notice_json']) ? json_decode($c['prior_notice_json'], true) : null,
        'notice_covers' => (int)$c['notice_covers'] === 1,
        'report' => !empty($c['report_json']) ? json_decode($c['report_json'], true) : null,
        'report_approved_at' => !empty($c['report_approved_at']) ? (int)$c['report_approved_at'] : null,
        'report_approved_by' => $c['report_approved_by'] ?? null,
        'record_result' => $c['record_result'],
        'record_summary' => $c['record_summary'],
        'called110' => (int)$c['called110'] === 1,
        'called110_by' => $c['called110_by'],
        'called119' => (int)$c['called119'] === 1,
        'called119_by' => $c['called119_by'],
        'call_state' => $c['call_state'],
        'call_outcome' => $c['call_outcome'],
        // 通話中だけ、相手の発話文を読み上げ用に渡す（結論・結果は反映まで渡さない）
        'call_line' => ($c['call_state'] === 'talking') ? ($c['call_line'] ?? null) : null,
        'ec_name' => cust_info($c)['ec_name'],
        'ec_phone' => cust_info($c)['ec_phone'],
        'misop_revealed' => (int)$c['misop_revealed'] === 1,
        'msg_viewed' => (int)$c['msg_viewed'] === 1,
        'claimed_at' => $c['claimed_at'] ? (int)$c['claimed_at'] : null,
        'dispatched_at' => $c['dispatched_at'] ? (int)$c['dispatched_at'] : null,
        'arrived_at' => $c['arrived_at'] ? (int)$c['arrived_at'] : null,
        'closed_at' => $c['closed_at'] ? (int)$c['closed_at'] : null,
    ];
    $stmt = $pdo->prepare('SELECT at, actor, text FROM signals WHERE case_id = ? ORDER BY id');
    $stmt->execute([$c['id']]);
    $d['signals'] = array_map(fn($s) => ['at' => (int)$s['at'], 'actor' => $s['actor'], 'text' => $s['text']], $stmt->fetchAll());
    if (!empty($c['unit_id'])) {
        $u = get_unit($pdo, (int)($c['unit_id']));
        if ($u) {
            [$lat, $lng, $prog] = unit_pos($u, $now);
            $d['unit'] = ['id' => (int)$u['id'], 'label' => $u['label'], 'kind' => $u['kind'], 'status' => $u['status'],
                          'lat' => $lat, 'lng' => $lng, 'progress' => $prog,
                          'busy_until' => !empty($u['busy_until']) ? (int)$u['busy_until'] : null,
                          'route_kind' => $u['route_kind'] ?? null,
                          'route' => !empty($u['route_json']) ? (json_decode((string)$u['route_json'], true) ?: null) : null,
                          'move_start' => $u['move_start'] ? (int)$u['move_start'] : null,
                          'move_eta' => $u['move_eta'] ? (int)$u['move_eta'] : null,
                          'from_lat' => $u['from_lat'] !== null ? (float)$u['from_lat'] : null,
                          'from_lng' => $u['from_lng'] !== null ? (float)$u['from_lng'] : null,
                          'to_lat' => $u['to_lat'] !== null ? (float)$u['to_lat'] : null,
                          'to_lng' => $u['to_lng'] !== null ? (float)$u['to_lng'] : null];
        }
    }
    return $d;
}

function fetch_cases(PDO $pdo, int $shiftId, ?int $stationId = null): array
{
    $sql = 'SELECT c.*, p.name AS prop_name, p.area AS prop_area, p.lat AS prop_lat, p.lng AS prop_lng, p.station_id AS prop_station_id, u.label AS unit_label '
        . 'FROM cases c JOIN properties p ON p.id = c.property_id LEFT JOIN units u ON u.id = c.unit_id '
        . 'WHERE c.shift_id = ?';
    $args = [$shiftId];
    if ($stationId !== null) {
        $sql .= ' AND p.station_id = ?';
        $args[] = $stationId;
    }
    // 区切り（ブルーの指示 2026-12-24）: 未完了の案件は全件残し、完了分だけ
    // 直近300件に区切る。新しい順の一律300件だと、長勤務のときに古い未完了
    // 案件（長距離の対応中など）が一覧から落ちてしまうため
    $openSql = $sql . " AND c.state != 'closed'";
    $closedSql = 'SELECT * FROM (' . $sql . " AND c.state = 'closed' ORDER BY c.id DESC LIMIT 300) AS closed_recent";
    $stmt = $pdo->prepare('(' . $openSql . ') UNION ALL (' . $closedSql . ') ORDER BY id DESC');
    $stmt->execute(array_merge($args, $args));
    return $stmt->fetchAll();
}

/* ---------- 施解錠リスト（計画業務） ----------
   発報（案件）とは別の計画業務の台帳（ブルーの発案 2026-12-24。計画
   システムの試案）。朝6時に、その日の「解錠時間＋施錠時間」のペアが
   まとめて立つ。リストの送付は管制員全般の仕事（人間・NPCとも）で、
   送付されたら管轄待機所のNPC隊員が自律的に2回の出向（解錠／施錠）で
   処理する。解錠したら現場を離れてよく、施錠時刻にまた行く。発報対応
   が優先で、待機中の隊員がいない時は出向が後ろへずれる */

function ensure_lock_list(PDO $pdo, array $shift, int $now): void
{
    if ((int)date('H', $now) < 6) {
        return; // 朝6時までは前日分の運用（生成は6時、解錠は7時以降）
    }
    $today = date('Y-m-d', $now);
    if ((string)(meta_get($pdo, 'lock_list_date', '') ?? '') === $today) {
        return;
    }
    $sid = (int)$shift['id'];
    $stmt = $pdo->prepare('SELECT * FROM properties WHERE shift_id = ? AND lock_contract = 1');
    $stmt->execute([$sid]);
    $all = $stmt->fetchAll();
    if (!$all) {
        return;
    }
    shuffle($all);
    $day0 = strtotime($today . ' 00:00:00');
    $ins = $pdo->prepare('INSERT INTO lock_duties (shift_id, duty_date, property_id, prop_name, station_id, place, unlock_at, lock_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $add = function (array $p, string $place, int $unlockAt, int $lockAt) use ($ins, $sid, $today, $now) {
        if ($lockAt <= $now) {
            return; // ペア全体が過去のものは立てない
        }
        $ins->execute([$sid, $today, (int)$p['id'], (string)$p['name'], (int)$p['station_id'], $place, $unlockAt, $lockAt]);
    };
    // 入館・退館まわり: 解錠は朝、施錠はその物件の終了時刻（arm_close の時刻）
    $entrances = ['玄関', '通用口', '裏口', '正面入口'];
    foreach (array_slice($all, 0, 14) as $p) {
        $unlock = $day0 + random_int(7 * 3600, 9 * 3600 + 1800); // 7:00–9:30（生成は6時、解錠は7時以降）
        $closeMin = !empty($p['arm_close']) ? (int)date('H', (int)$p['arm_close']) * 60 + (int)date('i', (int)$p['arm_close']) : 19 * 60;
        $add($p, $entrances[array_rand($entrances)], $unlock, $day0 + $closeMin * 60);
    }
    // 日中の工事など: 設備系の部屋を日中に開け、数時間後に閉める
    $rooms = ['MDF', 'EPS', 'PS', '機械室', '電気室'];
    foreach (array_slice($all, 14, 5) as $p) {
        $unlock = $day0 + random_int(9 * 3600, 15 * 3600);
        $add($p, $rooms[array_rand($rooms)], $unlock, min($unlock + random_int(3600, 14400), $day0 + 19 * 3600 + 1800));
    }
    // 生成が最後まで通ってから、その日を生成済みにする（途中で失敗したら
    // 次のtickでやり直す。先に印を付けると欠けたリストが残る）
    meta_set($pdo, 'lock_list_date', $today);
}

/* NPC管制員の送付: 解錠時刻の30分前あたりから順に送る（人間が先に送ることもできる） */
function npc_send_lock_duties(PDO $pdo, array $shift, int $now): void
{
    $stmt = $pdo->prepare("SELECT * FROM lock_duties WHERE shift_id = ? AND state = 'pending'");
    $stmt->execute([(int)$shift['id']]);
    foreach ($stmt->fetchAll() as $d) {
        $sendAt = (int)$d['unlock_at'] - 1800 + ((int)$d['id'] * 37) % 1200;
        if ($now < $sendAt) {
            continue;
        }
        $op = OTHER_OPS[(int)$d['id'] % count(OTHER_OPS)];
        $pdo->prepare("UPDATE lock_duties SET state = 'sent', sent_by = ?, sent_at = ? WHERE id = ? AND state = 'pending'")
            ->execute([$op['name'] . '（' . $op['id'] . '）', $now, (int)$d['id']]);
        bump_state_rev($pdo);
    }
}

/* 施解錠の出向を開始する（隊員1名分）。NPC隊員は現地作業まで自動で進む
   （search_end に作業終了時刻を入れる）。人間隊員は端末のボタンで進めるため
   search_end は入れない（ブルーの指示 2026-12-25: 端末でも施解錠を扱う） */
function begin_lock_visit(PDO $pdo, array $duty, array $u, string $phase, int $now, bool $autoWork): void
{
    $prop = get_property($pdo, (int)((int)$duty['property_id']));
    if (!$prop) {
        return;
    }
    /* 移動時間は案件の出動と同じく世界の速度で換算する（従来は未換算で、
       訓練モードの高速時に施解錠出向の動きだけが世界の時計に付いていかなかった） */
    $travel = scaled_sec(eta_seconds(haversine_km((float)$u['s_lat'], (float)$u['s_lng'], (float)$prop['lat'], (float)$prop['lng'])), world_speed($pdo));
    $searchEnd = $autoWork ? $now + $travel + scaled_sec(random_int(120, 300), world_speed($pdo)) : null;
    $pdo->prepare("UPDATE units SET status = 'dutyout', duty_id = ?, duty_phase = ?, from_lat = ?, from_lng = ?, to_lat = ?, to_lng = ?, move_start = ?, move_eta = ?, search_end = ?, route_json = NULL, route_kind = 'line' WHERE id = ?")
        ->execute([(int)$duty['id'], $phase, (float)$u['s_lat'], (float)$u['s_lng'], (float)$prop['lat'], (float)$prop['lng'], $now, $travel, $searchEnd, (int)$u['id']]);
    bump_state_rev($pdo);
    // 鍵のある物件は出向時に鍵を持ち出す（貸出記録。帰所時に返納される）
    if ((int)($prop['has_key'] ?? 1) === 1) {
        $chk = $pdo->prepare('SELECT COUNT(*) FROM key_loans WHERE shift_id = ? AND property_id = ? AND unit_label = ? AND back_at IS NULL');
        $chk->execute([(int)$duty['shift_id'], (int)$prop['id'], (string)$u['label']]);
        if ((int)$chk->fetchColumn() === 0) {
            $pdo->prepare('INSERT INTO key_loans (shift_id, station_id, property_id, key_label, borrower, unit_label, out_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([(int)$duty['shift_id'], (int)$duty['station_id'], (int)$prop['id'], key_label_for($prop), (string)$u['label'], (string)$u['label'], $now]);
        }
    }
}

function start_lock_visit(PDO $pdo, array $duty, string $phase, int $now): void
{
    $stmt = $pdo->prepare("SELECT u.*, s.lat AS s_lat, s.lng AS s_lng FROM units u JOIN stations s ON s.id = u.station_id WHERE u.shift_id = ? AND u.station_id = ? AND u.kind = 'npc' AND u.status = 'standby' AND u.duty_id IS NULL ORDER BY u.slot LIMIT 1");
    $stmt->execute([(int)$duty['shift_id'], (int)$duty['station_id']]);
    $u = $stmt->fetch();
    if (!$u) {
        return; // 空き隊員がいない時は出向が後ろへずれる（発報対応が優先）
    }
    begin_lock_visit($pdo, $duty, $u, $phase, $now, true);
}

/* 施解錠の現地作業の完了: リストの状態を進め、隊員を帰投へ向かわせる。
   NPC隊員は作業終了時刻で、人間隊員は端末の完了ボタンで呼ばれる */
function finish_lock_visit(PDO $pdo, array $u, int $now): void
{
    $dStmt = $pdo->prepare('SELECT * FROM lock_duties WHERE id = ?');
    $dStmt->execute([(int)$u['duty_id']]);
    $d = $dStmt->fetch();
    if ($d) {
        if ($u['duty_phase'] === 'unlock') {
            $pdo->prepare("UPDATE lock_duties SET state = 'unlocked', unlock_unit = ?, unlock_done_at = ? WHERE id = ?")
                ->execute([(string)$u['label'], $now, (int)$d['id']]);
            // 解錠が終わったら隊員が管制へ電話する（ブルーの指示 2026-12-26:
            // 施解錠の両方で電話させる。仕組みは施錠完了の入電と同じ）
            $callText = strtr(pick(UNLOCK_DONE_CALLS), [
                '{unit}' => (string)$u['label'], '{prop}' => (string)$d['prop_name'], '{place}' => (string)$d['place'],
            ]);
            $pdo->prepare('INSERT INTO console_calls (shift_id, case_id, kind, from_label, prop_name, content, created_at) VALUES (?, NULL, ?, ?, ?, ?, ?)')
                ->execute([(int)$d['shift_id'], 'unlock', (string)$u['label'], (string)$d['prop_name'], $callText, $now]);
        } else {
            $pdo->prepare("UPDATE lock_duties SET state = 'done', lock_unit = ?, lock_done_at = ? WHERE id = ?")
                ->execute([(string)$u['label'], $now, (int)$d['id']]);
            // 施錠が終わったら隊員が管制へ電話する（ブルーの指示 2026-12-26）。
            // 宛先は決めず、管制員の誰かが出る。出た管制員だけが内容を聞く
            $callText = strtr(pick(LOCK_DONE_CALLS), [
                '{unit}' => (string)$u['label'], '{prop}' => (string)$d['prop_name'], '{place}' => (string)$d['place'],
            ]);
            $pdo->prepare('INSERT INTO console_calls (shift_id, case_id, kind, from_label, prop_name, content, created_at) VALUES (?, NULL, ?, ?, ?, ?, ?)')
                ->execute([(int)$d['shift_id'], 'lock', (string)$u['label'], (string)$d['prop_name'], $callText, $now]);
        }
        bump_state_rev($pdo);
    }
    $travel = scaled_sec(eta_seconds(haversine_km((float)$u['to_lat'], (float)$u['to_lng'], (float)$u['from_lat'], (float)$u['from_lng'])), world_speed($pdo));
    $pdo->prepare("UPDATE units SET status = 'returning', from_lat = ?, from_lng = ?, to_lat = ?, to_lng = ?, move_start = ?, move_eta = ?, search_end = NULL WHERE id = ?")
        ->execute([(float)$u['to_lat'], (float)$u['to_lng'], (float)$u['from_lat'], (float)$u['from_lng'], $now, $travel, (int)$u['id']]);
}

/* 施錠完了の入電へのNPC管制員の応答: 着信から少し経っても人間管制員が
   誰も出なければ、NPC管制員の誰かが出る（ブルーの指示 2026-12-26）。
   応答はその卓の中で完結し、内容は他の管制員には聞こえない */
function npc_answer_lock_calls(PDO $pdo, array $shift, int $now, int $spd): void
{
    $stmt = $pdo->prepare("SELECT * FROM console_calls WHERE shift_id = ? AND kind IN ('lock', 'unlock') AND state = 'ringing'");
    $stmt->execute([(int)$shift['id']]);
    foreach ($stmt->fetchAll() as $call) {
        $answerAt = (int)$call['created_at'] + scaled_sec(15 + ((int)$call['id'] * 7) % 30, $spd);
        if ($now < $answerAt) {
            continue;
        }
        $op = OTHER_OPS[(int)$call['id'] % count(OTHER_OPS)];
        $upd = $pdo->prepare("UPDATE console_calls SET state = 'done', method = 'voice', answered_at = ?, answered_by = ? WHERE id = ? AND state = 'ringing'");
        $upd->execute([$now, $op['name'] . '（' . $op['id'] . '）', (int)$call['id']]);
        if ($upd->rowCount() > 0) {
            bump_state_rev($pdo);
        }
    }
}

function run_lock_duties(PDO $pdo, array $shift, int $now): void
{
    $sid = (int)$shift['id'];
    // 出向の開始: 解錠（送付済み・時刻到来）／施錠（解錠済み・時刻到来）
    $stmt = $pdo->prepare("SELECT * FROM lock_duties WHERE shift_id = ? AND ((state = 'sent' AND unlock_at <= ?) OR (state = 'unlocked' AND lock_at <= ?)) ORDER BY unlock_at");
    $stmt->execute([$sid, $now, $now]);
    foreach ($stmt->fetchAll() as $d) {
        $busy = $pdo->prepare('SELECT COUNT(*) FROM units WHERE duty_id = ?');
        $busy->execute([(int)$d['id']]);
        if ((int)$busy->fetchColumn() > 0) {
            continue; // その物件に出向中の隊員がいる場合は重ねない
        }
        start_lock_visit($pdo, $d, $d['state'] === 'sent' ? 'unlock' : 'lock', $now);
    }
    // 出向の完了（現地作業の終了）→ 帰投へ（NPC隊員は時刻で自動。人間隊員は
    // search_end が無いため対象にならず、端末の完了ボタンで進む）
    $stmt = $pdo->prepare("SELECT * FROM units WHERE shift_id = ? AND status = 'dutyout' AND search_end IS NOT NULL AND search_end <= ?");
    $stmt->execute([$sid, $now]);
    foreach ($stmt->fetchAll() as $u) {
        finish_lock_visit($pdo, $u, $now);
    }
    // 施解錠出向からの帰着: 待機へ戻し、その物件の鍵を返納する（NPC隊員のみ。
    // 人間隊員の帰所は端末の「帰所完了」ボタンで確定する＝案件と同じ手動フロー）
    // （隊員の移動処理（手順6）より前に処理し、案件用の帰所処理と競合させない）
    $stmt = $pdo->prepare("SELECT * FROM units WHERE shift_id = ? AND kind = 'npc' AND status = 'returning' AND duty_id IS NOT NULL AND move_start IS NOT NULL AND move_eta IS NOT NULL AND move_start + move_eta <= ?");
    $stmt->execute([$sid, $now]);
    foreach ($stmt->fetchAll() as $u) {
        $dStmt = $pdo->prepare('SELECT property_id FROM lock_duties WHERE id = ?');
        $dStmt->execute([(int)$u['duty_id']]);
        $propId = $dStmt->fetchColumn();
        $pdo->prepare("UPDATE units SET status = 'standby', duty_id = NULL, duty_phase = NULL, route_json = NULL, route_kind = NULL WHERE id = ?")
            ->execute([(int)$u['id']]);
        if ($propId !== false) {
            $pdo->prepare('UPDATE key_loans SET back_at = ? WHERE shift_id = ? AND property_id = ? AND unit_label = ? AND back_at IS NULL')
                ->execute([$now, $sid, (int)$propId, (string)$u['label']]);
        }
    }
}

function fetch_lock_duties(PDO $pdo, int $shiftId): array
{
    $today = date('Y-m-d');
    $stmt = $pdo->prepare("SELECT d.*, s.name AS station_name FROM lock_duties d JOIN stations s ON s.id = d.station_id WHERE d.shift_id = ? AND (d.state != 'done' OR d.duty_date = ?) ORDER BY d.unlock_at, d.id");
    $stmt->execute([$shiftId, $today]);
    return array_map(fn($d) => [
        'id' => (int)$d['id'], 'duty_date' => $d['duty_date'], 'prop_name' => $d['prop_name'], 'place' => $d['place'],
        'station_id' => (int)$d['station_id'], 'station_name' => $d['station_name'],
        'unlock_at' => (int)$d['unlock_at'], 'lock_at' => (int)$d['lock_at'], 'state' => $d['state'],
        'sent_by' => $d['sent_by'],
        'unlock_unit' => $d['unlock_unit'], 'unlock_done_at' => $d['unlock_done_at'] ? (int)$d['unlock_done_at'] : null,
        'lock_unit' => $d['lock_unit'], 'lock_done_at' => $d['lock_done_at'] ? (int)$d['lock_done_at'] : null,
    ], $stmt->fetchAll());
}

/* 端末用: 自待機所の施解錠リスト。出向中の隊員名も付ける（表示は事実のみ） */
function fetch_lock_duties_for_station(PDO $pdo, int $shiftId, int $stationId): array
{
    $today = date('Y-m-d');
    $stmt = $pdo->prepare(
        "SELECT d.*, p.addr AS prop_addr, p.has_key AS prop_has_key, "
        . "(SELECT u.label FROM units u WHERE u.duty_id = d.id AND u.shift_id = d.shift_id LIMIT 1) AS busy_label "
        . "FROM lock_duties d JOIN properties p ON p.id = d.property_id "
        . "WHERE d.shift_id = ? AND d.station_id = ? AND (d.state != 'done' OR d.duty_date = ?) ORDER BY d.unlock_at, d.id"
    );
    $stmt->execute([$shiftId, $stationId, $today]);
    return array_map(fn($d) => [
        'id' => (int)$d['id'], 'prop_name' => $d['prop_name'], 'prop_addr' => $d['prop_addr'], 'place' => $d['place'],
        'unlock_at' => (int)$d['unlock_at'], 'lock_at' => (int)$d['lock_at'], 'state' => $d['state'],
        'has_key' => (int)($d['prop_has_key'] ?? 1), 'busy_label' => $d['busy_label'],
        'unlock_unit' => $d['unlock_unit'], 'unlock_done_at' => $d['unlock_done_at'] ? (int)$d['unlock_done_at'] : null,
        'lock_unit' => $d['lock_unit'], 'lock_done_at' => $d['lock_done_at'] ? (int)$d['lock_done_at'] : null,
    ], $stmt->fetchAll());
}

function fetch_controllers(PDO $pdo, int $shiftId): array
{
    // 管制員一覧（コンソールの管制員ビュー用）: ログイン中の人間管制員と
    // NPC管制員（OTHER_OPS）について、担当中（未完了）と完了の件数を返す。
    // 並びは人間→NPC（OTHER_OPS の定義順）。表示は事実のみ
    $out = [];
    $openH = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE shift_id = ? AND owner_kind = 'human' AND owner_user_id = ? AND state != 'closed'");
    $closedH = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE shift_id = ? AND owner_kind = 'human' AND owner_user_id = ? AND state = 'closed'");
    $users = $pdo->query("SELECT * FROM users WHERE role = 'controller' ORDER BY id")->fetchAll();
    foreach ($users as $u) {
        $openH->execute([$shiftId, (int)$u['id']]);
        $closedH->execute([$shiftId, (int)$u['id']]);
        $out[] = ['label' => controller_label($u), 'kind' => 'human', 'cap' => null,
                  'open' => (int)$openH->fetchColumn(), 'closed' => (int)$closedH->fetchColumn()];
    }
    $openN = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE shift_id = ? AND owner_kind = 'npc' AND owner_name = ? AND state != 'closed'");
    $closedN = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE shift_id = ? AND owner_kind = 'npc' AND owner_name = ? AND state = 'closed'");
    foreach (OTHER_OPS as $op) {
        $label = $op['name'] . '（' . $op['id'] . '）';
        $openN->execute([$shiftId, $label]);
        $closedN->execute([$shiftId, $label]);
        $out[] = ['label' => $label, 'kind' => 'npc', 'cap' => (int)$op['cap'],
                  'open' => (int)$openN->fetchColumn(), 'closed' => (int)$closedN->fetchColumn()];
    }
    return $out;
}

function fetch_units(PDO $pdo, int $shiftId, int $now): array
{
    $stmt = $pdo->prepare('SELECT u.*, s.name AS station_name, s.city AS station_city, s.lat AS s_lat, s.lng AS s_lng FROM units u JOIN stations s ON s.id = u.station_id WHERE u.shift_id = ? ORDER BY s.id, u.slot');
    $stmt->execute([$shiftId]);
    $out = [];
    foreach ($stmt->fetchAll() as $u) {
        [$lat, $lng, $prog] = unit_pos($u, $now);
        if (in_array($u['status'], ['standby', 'offduty'], true)) {
            // 実GPSが新しい人間隊員は unit_pos のGPS位置を優先する
            $gpsFresh = ($u['kind'] === 'human' && !empty($u['gps_at']) && ($now - (int)$u['gps_at']) <= 180);
            if (!$gpsFresh) {
                $lat = (float)$u['s_lat'];
                $lng = (float)$u['s_lng'];
            }
            $prog = 0.0;
        }
        $out[] = ['id' => (int)$u['id'], 'label' => $u['label'], 'kind' => $u['kind'], 'status' => $u['status'],
                  'station_id' => (int)$u['station_id'], 'station_name' => $u['station_name'], 'station_city' => $u['station_city'],
                  'case_id' => $u['case_id'] ? (int)$u['case_id'] : null,
                  'duty_id' => !empty($u['duty_id']) ? (int)$u['duty_id'] : null, 'duty_phase' => $u['duty_phase'] ?? null,
                  'lat' => $lat, 'lng' => $lng, 'progress' => $prog,
                  // 実GPS（3分以内）で位置・進捗を出している隊員かどうか（端末側の表示切替用）
                  'gps_pos' => ($u['kind'] ?? '') === 'human' && !empty($u['gps_at']) && ($now - (int)$u['gps_at']) <= 180 && ($u['gps_lat'] ?? null) !== null,
                  'busy_until' => !empty($u['busy_until']) ? (int)$u['busy_until'] : null,
                  'route_kind' => $u['route_kind'] ?? null,
                  'route' => !empty($u['route_json']) ? (json_decode((string)$u['route_json'], true) ?: null) : null,
                  'gps_at' => !empty($u['gps_at']) ? (int)$u['gps_at'] : null,
                  'gps_lat' => ($u['gps_lat'] ?? null) !== null ? (float)$u['gps_lat'] : null,
                  'gps_lng' => ($u['gps_lng'] ?? null) !== null ? (float)$u['gps_lng'] : null,
                  'move_start' => $u['move_start'] ? (int)$u['move_start'] : null, 'move_eta' => $u['move_eta'] ? (int)$u['move_eta'] : null,
                  'from_lat' => $u['from_lat'] !== null ? (float)$u['from_lat'] : null, 'from_lng' => $u['from_lng'] !== null ? (float)$u['from_lng'] : null,
                  'to_lat' => $u['to_lat'] !== null ? (float)$u['to_lat'] : null, 'to_lng' => $u['to_lng'] !== null ? (float)$u['to_lng'] : null];
    }
    return $out;
}

/* ---------- 入電の取得 ----------
   入電の発生源は正本 admin.html と同じ3種だけ:
   - 隊員入電（kind='unit'）: 自卓担当事案のNPC隊員の現着と、報告時のたまにある確認電話（push_officer_call）
   - 折り返し入電（kind='callback'）: 自卓が発信した緊急連絡先電話が不通だった場合
   - 交通事故の入電（kind='accident'）: 自卓担当事案の隊員の交通事故（push_accident_call）
   物件・契約先からランダムにかかってくる入電は正本に無いため、PHP版独自の
   確率生成（旧 kind='customer'）は廃止した。過去の勤務に残っている customer 行は
   取得側でも除外し、表示しない。
   宛先は「案件の担当管制員（卓）」であり、一覧は要求した管制員本人の案件分だけを
   返す（他卓宛の入電を自卓の画面に出さない）。 */

// 入電一覧（着信中＋確認済み。内容は確認済みのものだけ含める＝着信中は内容を出さない）
function fetch_calls(PDO $pdo, int $shiftId, int $userId, string $userLabel = ''): array
{
    // 案件に紐づく入電は担当管制員の卓だけに出す。施解錠完了の入電
    // （kind='lock'/'unlock'、案件なし）は全管制員の卓で鳴らし、出た
    // 管制員の卓にだけ残す（ブルーの指示 2026-12-26）
    $stmt = $pdo->prepare(
        "SELECT cc.* FROM console_calls cc LEFT JOIN cases c ON c.id = cc.case_id "
        . "WHERE cc.shift_id = ? AND cc.state != 'closed' AND cc.kind != 'customer' "
        . "AND ((cc.case_id IS NOT NULL AND c.owner_kind = 'human' AND c.owner_user_id = ?) "
        . "OR (cc.kind IN ('lock', 'unlock') AND (cc.state = 'ringing' OR cc.answered_by = ?))) "
        . "ORDER BY cc.id DESC LIMIT 20"
    );
    $stmt->execute([$shiftId, $userId, $userLabel]);
    return array_map(function ($r) {
        $answered = $r['state'] === 'done';
        return [
            'id' => (int)$r['id'], 'case_id' => $r['case_id'] ? (int)$r['case_id'] : null,
            'kind' => $r['kind'] ?? '',
            'from_label' => $r['from_label'], 'prop_name' => $r['prop_name'],
            'state' => $r['state'], 'method' => $r['method'],
            'created_at' => (int)$r['created_at'], 'answered_at' => $r['answered_at'] ? (int)$r['answered_at'] : null,
            'answered_by' => $r['answered_by'] ?? null,
            // 音声で確認した場合はパネルに内容を出さない（信号履歴にだけ残る。レガシー版と同じ）
            'content' => ($answered && $r['method'] === 'text') ? $r['content'] : null,
        ];
    }, $stmt->fetchAll());
}

/* ---------- 物件一覧・詳細（全件） ---------- */

function fetch_properties(PDO $pdo, int $shiftId): array
{
    $stmt = $pdo->prepare(
        'SELECT p.*, s.name AS station_name, '
        . '(SELECT COUNT(*) FROM cases c WHERE c.property_id = p.id AND c.type != \'patrol\') AS alarm_count, '
        . '(SELECT MAX(c.created_at) FROM cases c WHERE c.property_id = p.id AND c.type != \'patrol\') AS last_alarm_at, '
        . '(SELECT c.id FROM cases c WHERE c.property_id = p.id AND c.state != \'closed\' ORDER BY c.id DESC LIMIT 1) AS active_case_id, '
        . '(SELECT c.type_label FROM cases c WHERE c.property_id = p.id AND c.state != \'closed\' ORDER BY c.id DESC LIMIT 1) AS active_type_label, '
        . '(SELECT c.state FROM cases c WHERE c.property_id = p.id AND c.state != \'closed\' ORDER BY c.id DESC LIMIT 1) AS active_state, '
        . '(SELECT c.zone_name FROM cases c WHERE c.property_id = p.id AND c.state != \'closed\' ORDER BY c.id DESC LIMIT 1) AS active_zone '
        . 'FROM properties p JOIN stations s ON s.id = p.station_id WHERE p.shift_id = ? ORDER BY p.id'
    );
    $stmt->execute([$shiftId]);
    return array_map(function ($p) {
        return [
            'id' => (int)$p['id'], 'station_id' => (int)$p['station_id'], 'station_name' => $p['station_name'],
            'code' => $p['code'], 'cust_no' => $p['cust_no'], 'name' => $p['name'], 'area' => $p['area'],
            'addr' => $p['addr'], 'kind_tail' => $p['kind_tail'], 'ec_center' => (int)$p['ec_center'] === 1,
            'machine_no' => $p['machine_no'], 'lat' => (float)$p['lat'], 'lng' => (float)$p['lng'],
            'zones' => json_decode($p['zones_json'], true) ?: [],
            'key_label' => key_label_for($p),
            'has_key' => (int)($p['has_key'] ?? 1),
            'lock_contract' => (int)($p['lock_contract'] ?? 0),
            'sr' => $p['sr'] ?? 'armed',
            'night_disarm' => (int)($p['night_disarm'] ?? 0),
            'alarm_count' => (int)$p['alarm_count'],
            'last_alarm_at' => $p['last_alarm_at'] ? (int)$p['last_alarm_at'] : null,
            'active_case_id' => $p['active_case_id'] ? (int)$p['active_case_id'] : null,
            'active_type_label' => $p['active_type_label'], 'active_state' => $p['active_state'], 'active_zone' => $p['active_zone'],
        ];
    }, $stmt->fetchAll());
}

// 物件詳細: ゾーンごとの状態（発報中／発報履歴）＋ この勤務の発報履歴。
// 予防派遣は発報ではないため、発報履歴・ゾーン状態の集計には含めない
function property_detail_data(PDO $pdo, array $prop, int $now): array
{
    $zones = json_decode($prop['zones_json'], true) ?: [];
    $stmt = $pdo->prepare('SELECT * FROM cases WHERE property_id = ? AND type != \'patrol\' ORDER BY id DESC LIMIT 100');
    $stmt->execute([$prop['id']]);
    $rows = $stmt->fetchAll();
    $zoneStates = [];
    foreach ($zones as $z) {
        $zoneStates[$z['name']] = ['name' => $z['name'], 'sensor' => $z['sensor'] ?? '', 'active' => false, 'count' => 0, 'last_at' => null];
    }
    $history = [];
    foreach ($rows as $c) {
        $full = get_case($pdo, (int)$c['id']);
        $history[] = case_summary($full, $now) + [
            'record_result' => $c['record_result'],
            'report' => !empty($c['report_json']) ? json_decode($c['report_json'], true) : null,
            'closed_at' => $c['closed_at'] ? (int)$c['closed_at'] : null,
        ];
        $zn = $c['zone_name'];
        if (isset($zoneStates[$zn])) {
            $zoneStates[$zn]['count']++;
            if ($zoneStates[$zn]['last_at'] === null) {
                $zoneStates[$zn]['last_at'] = (int)$c['created_at'];
            }
            if ($c['state'] !== 'closed') {
                $zoneStates[$zn]['active'] = true;
            }
        }
        if (!empty($c['double_zone_name']) && isset($zoneStates[$c['double_zone_name']]) && (int)$c['is_double'] === 1) {
            if ($c['state'] !== 'closed') {
                $zoneStates[$c['double_zone_name']]['active'] = true;
            }
        }
    }
    return [
        'property' => [
            'id' => (int)$prop['id'], 'station_id' => (int)$prop['station_id'],
            'code' => $prop['code'], 'cust_no' => $prop['cust_no'], 'name' => $prop['name'], 'area' => $prop['area'],
            'addr' => $prop['addr'], 'kind_tail' => $prop['kind_tail'], 'ec_center' => (int)$prop['ec_center'] === 1,
            'machine_no' => $prop['machine_no'], 'lat' => (float)$prop['lat'], 'lng' => (float)$prop['lng'],
            'key_label' => key_label_for($prop),
            'has_key' => (int)($prop['has_key'] ?? 1),
            'sr' => $prop['sr'] ?? 'armed',
            'night_disarm' => (int)($prop['night_disarm'] ?? 0),
            'ec_name' => cust_info(['prop_code' => $prop['code'], 'ec_center' => $prop['ec_center'], 'kind_tail' => $prop['kind_tail']])['ec_name'],
            'ec_phone' => cust_info(['prop_code' => $prop['code'], 'ec_center' => $prop['ec_center'], 'kind_tail' => $prop['kind_tail']])['ec_phone'],
        ],
        'zone_states' => array_values($zoneStates),
        'history' => $history,
        // 鍵の貸出記録（この物件・この勤務分。発報の有無にかかわらず残す。ブルーの指示）
        'key_loans' => fetch_property_key_loans($pdo, $prop),
    ];
}

/* 物件ごとの鍵の貸出記録（新しい順） */
function fetch_property_key_loans(PDO $pdo, array $prop): array
{
    $stmt = $pdo->prepare('SELECT * FROM key_loans WHERE shift_id = ? AND property_id = ? ORDER BY id DESC LIMIT 100');
    $stmt->execute([$prop['shift_id'], $prop['id']]);
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'key_label' => $r['key_label'], 'borrower' => $r['borrower'],
        'unit_label' => $r['unit_label'], 'out_at' => (int)$r['out_at'],
        'back_at' => $r['back_at'] ? (int)$r['back_at'] : null,
    ], $stmt->fetchAll());
}

/* ---------- 全体フィード（信号履歴・隊員報告・端末連絡） ---------- */

function fetch_signals_feed(PDO $pdo, int $shiftId, int $limit = 200): array
{
    $stmt = $pdo->prepare(
        'SELECT s.at, s.actor, s.text, c.reception_no, c.type_label, p.name AS prop_name '
        . 'FROM signals s JOIN cases c ON c.id = s.case_id JOIN properties p ON p.id = c.property_id '
        . 'WHERE s.shift_id = ? ORDER BY s.id DESC LIMIT ' . (int)$limit
    );
    $stmt->execute([$shiftId]);
    return array_map(fn($r) => [
        'at' => (int)$r['at'], 'actor' => $r['actor'], 'text' => $r['text'],
        'reception_no' => (int)$r['reception_no'], 'type_label' => $r['type_label'], 'prop_name' => $r['prop_name'],
    ], $stmt->fetchAll());
}

function fetch_reports_feed(PDO $pdo, int $shiftId, int $now, int $limit = 80): array
{
    $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.report_json IS NOT NULL AND c.state IN ('reported','closed') ORDER BY c.id DESC LIMIT " . (int)$limit);
    $stmt->execute([$shiftId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        $c = get_case($pdo, (int)$cid);
        if (!$c) {
            continue;
        }
        $rep = case_report($c);
        if (!empty($rep['draft'])) {
            continue; // 端末の下書き（ゾーン点検の途中経過）は報告フィードに出さない
        }
        $out[] = case_summary($c, $now) + ['report' => $rep, 'record_result' => $c['record_result']];
    }
    return $out;
}

function fetch_key_loans(PDO $pdo, int $shiftId, int $limit = 100): array
{
    $stmt = $pdo->prepare('SELECT kl.*, p.name AS prop_name, s.name AS station_name FROM key_loans kl '
        . 'JOIN properties p ON p.id = kl.property_id LEFT JOIN stations s ON s.id = kl.station_id '
        . 'WHERE kl.shift_id = ? ORDER BY (kl.back_at IS NULL) DESC, kl.id DESC LIMIT ' . (int)$limit);
    $stmt->execute([$shiftId]);
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'property_id' => (int)$r['property_id'], 'prop_name' => $r['prop_name'],
        'station_name' => $r['station_name'], 'key_label' => $r['key_label'], 'borrower' => $r['borrower'],
        'unit_label' => $r['unit_label'], 'out_at' => (int)$r['out_at'],
        'back_at' => $r['back_at'] ? (int)$r['back_at'] : null,
    ], $stmt->fetchAll());
}

/* ---------- 勤務記録サマリ ---------- */

function shift_summary_data(PDO $pdo, array $shift): array
{
    $sid = (int)$shift['id'];
    $q = function (string $sql) use ($pdo, $sid) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sid]);
        return $stmt->fetchAll();
    };
    $totals = $q('SELECT COUNT(*) AS total, SUM(state = \'closed\') AS closed, SUM(type = \'patrol\') AS patrol FROM cases WHERE shift_id = ?')[0];
    $byResult = [];
    foreach ($q('SELECT record_result, COUNT(*) AS n FROM cases WHERE shift_id = ? AND record_result IS NOT NULL GROUP BY record_result') as $r) {
        $byResult[$r['record_result']] = (int)$r['n'];
    }
    $byType = [];
    foreach ($q('SELECT type_label, COUNT(*) AS n FROM cases WHERE shift_id = ? GROUP BY type_label') as $r) {
        $byType[$r['type_label']] = (int)$r['n'];
    }
    $byOwner = [];
    foreach ($q("SELECT owner_name, COUNT(*) AS n FROM cases WHERE shift_id = ? AND owner_name != '' GROUP BY owner_name ORDER BY n DESC") as $r) {
        $byOwner[] = ['name' => $r['owner_name'], 'count' => (int)$r['n']];
    }
    $avgRow = $q("SELECT AVG(closed_at - created_at) AS avg_sec, COUNT(*) AS n FROM cases WHERE shift_id = ? AND state = 'closed' AND type != 'patrol'")[0];
    $end = $shift['ended_at'] ? (int)$shift['ended_at'] : time();
    return [
        'shift_id' => $sid, 'mode' => $shift['mode'] ?? 'normal',
        'started_at' => (int)$shift['started_at'], 'ended_at' => $shift['ended_at'] ? (int)$shift['ended_at'] : null,
        'duration_sec' => $end - (int)$shift['started_at'],
        'total' => (int)$totals['total'], 'closed' => (int)$totals['closed'], 'patrol' => (int)$totals['patrol'],
        'by_result' => $byResult, 'by_type' => $byType, 'by_owner' => $byOwner,
        'avg_handling_sec' => $avgRow['avg_sec'] !== null ? (int)round((float)$avgRow['avg_sec']) : null,
        'avg_count' => (int)$avgRow['n'],
        'calls110' => (int)$q('SELECT COUNT(*) AS n FROM cases WHERE shift_id = ? AND called110 = 1')[0]['n'],
        'calls119' => (int)$q('SELECT COUNT(*) AS n FROM cases WHERE shift_id = ? AND called119 = 1')[0]['n'],
        'key_loans_out' => (int)$q('SELECT COUNT(*) AS n FROM key_loans WHERE shift_id = ? AND back_at IS NULL')[0]['n'],
        'lock_open' => (int)$q("SELECT COUNT(*) AS n FROM lock_duties WHERE shift_id = ? AND state = 'unlocked'")[0]['n'],
        'lock_undone' => (int)$q("SELECT COUNT(*) AS n FROM lock_duties WHERE shift_id = ? AND state IN ('pending','sent')")[0]['n'],
        'key_loans_total' => (int)$q('SELECT COUNT(*) AS n FROM key_loans WHERE shift_id = ?')[0]['n'],
    ];
}

function fetch_stations(PDO $pdo, int $shiftId): array
{
    $stmt = $pdo->prepare('SELECT s.*, (SELECT COUNT(*) FROM properties p WHERE p.station_id = s.id) AS prop_count, '
        . '(SELECT COUNT(*) FROM units u WHERE u.station_id = s.id AND u.status != \'offduty\') AS unit_count, '
        . '(SELECT COUNT(*) FROM units u WHERE u.station_id = s.id AND u.status = \'standby\') AS standby_count '
        . 'FROM stations s WHERE s.shift_id = ? ORDER BY s.id');
    $stmt->execute([$shiftId]);
    return array_map(fn($s) => [
        'id' => (int)$s['id'], 'area' => $s['area'], 'city' => $s['city'], 'name' => $s['name'],
        'lat' => (float)$s['lat'], 'lng' => (float)$s['lng'],
        'prop_count' => (int)$s['prop_count'], 'unit_count' => (int)$s['unit_count'], 'standby_count' => (int)$s['standby_count'],
    ], $stmt->fetchAll());
}
