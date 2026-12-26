<?php
// 案件の処理: 出動・移動、道路ルート、電話、隊員からの入電、交通事故、NPC隊員の報告生成。

/* ---------- 出動・移動 ---------- */

// 移動所要秒数: 30km/h 前提（距離 × 120秒/km）、最小60秒
function eta_seconds(float $distKm): int
{
    return max(60, (int)round($distKm * 120));
}

function unit_pos(array $u, int $now): array
{
    if (($u['status'] ?? '') === 'accident' && $u['move_start'] && $u['move_eta']) {
        /* 交通事故（正本 unitCurrentPos の accident と同じ）: 事故後しばらくは事故地点に
           留まり（進み具合 0.66 まで）、残りの時間で待機所へ直線で戻る。
           事故発生から30分（busy_until）を目安に待機所へ復帰する全体の流れを位置でも表す */
        $p = ($now - (int)$u['move_start']) / max(1, (int)$u['move_eta']);
        $p = max(0.0, min(1.0, $p));
        if ($p < 0.66) {
            return [(float)$u['from_lat'], (float)$u['from_lng'], $p];
        }
        $rf = ($p - 0.66) / 0.34;
        [$lat, $lng] = pos_along_route([[(float)$u['from_lat'], (float)$u['from_lng']], [(float)$u['to_lat'], (float)$u['to_lng']]], $rf);
        return [$lat, $lng, $p];
    }
    /* 人間隊員の移動中: 新しい実GPS（3分以内）があれば、進捗は時間ではなく
       実距離から出す（ブルーの指示）。位置も実GPSそのものにする。
       道路ルートがあれば経路沿いの進み具合、無ければ出発点→目的地の直線距離で計算する */
    if (in_array($u['status'], ['enroute', 'returning'], true) && ($u['kind'] ?? '') === 'human'
        && !empty($u['gps_at']) && ($now - (int)$u['gps_at']) <= 180
        && $u['gps_lat'] !== null && $u['gps_lng'] !== null && $u['from_lat'] !== null && $u['to_lat'] !== null) {
        $gpsPos = [(float)$u['gps_lat'], (float)$u['gps_lng']];
        $routeG = !empty($u['route_json']) ? (json_decode((string)$u['route_json'], true) ?: null) : null;
        if ($routeG && count($routeG) >= 2) {
            $pg = frac_along_route($routeG, $gpsPos);
        } else {
            $totalG = haversine_km((float)$u['from_lat'], (float)$u['from_lng'], (float)$u['to_lat'], (float)$u['to_lng']);
            $remainG = haversine_km($gpsPos[0], $gpsPos[1], (float)$u['to_lat'], (float)$u['to_lng']);
            $pg = $totalG > 0 ? 1 - $remainG / $totalG : 1.0;
        }
        return [$gpsPos[0], $gpsPos[1], max(0.0, min(1.0, $pg))];
    }
    if (in_array($u['status'], ['enroute', 'returning', 'dutyout'], true) && $u['move_start'] && $u['move_eta']) {
        $p = ($now - (int)$u['move_start']) / max(1, (int)$u['move_eta']);
        $p = max(0.0, min(1.0, $p));
        $route = !empty($u['route_json']) ? (json_decode((string)$u['route_json'], true) ?: null) : null;
        if ($route && count($route) >= 2) {
            // 道路ルートが取れている移動は、その経路上を進む（正本の動態と同じ）
            [$lat, $lng] = pos_along_route($route, $p);
            return [$lat, $lng, $p];
        }
        return [
            (float)$u['from_lat'] + ((float)$u['to_lat'] - (float)$u['from_lat']) * $p,
            (float)$u['from_lng'] + ((float)$u['to_lng'] - (float)$u['from_lng']) * $p,
            $p,
        ];
    }
    if (in_array($u['status'], ['onscene', 'searching', 'reported'], true)) {
        return [(float)$u['to_lat'], (float)$u['to_lng'], 1.0];
    }
    // 人間隊員の待機中は、端末から送られた実GPS（3分以内）があればそちらを現在地とする
    if (($u['kind'] ?? '') === 'human' && !empty($u['gps_at']) && ($now - (int)$u['gps_at']) <= 180
        && $u['gps_lat'] !== null && $u['gps_lng'] !== null) {
        return [(float)$u['gps_lat'], (float)$u['gps_lng'], 1.0];
    }
    if (($u['status'] ?? '') === 'keyout') {
        /* 鍵出納中（メッセージ確認待ちの時間を含む）は、まだ出発点（待機所）にいる。
           行き先（to_）の座標を返すと、出納中の隊員が現場にいるように見えてしまう */
        return [(float)($u['from_lat'] ?? $u['to_lat'] ?? 0), (float)($u['from_lng'] ?? $u['to_lng'] ?? 0), 0.0];
    }
    return [(float)($u['to_lat'] ?? 0), (float)($u['to_lng'] ?? 0), 1.0];
}

/* ---------- 道路ルート（OSRM） ----------
   正本では画面（ブラウザ）が OSRM から経路を取得し、その場の表示と現着予定の
   再計算に使う。PHP版は世界をサーバー側に1つ持ち、管制卓・隊員端末で共有する
   構成のため、経路の取得自体は正本と同じく画面側ブラウザが行い、取得結果を
   API（route_report）でサーバーへ報告して routes テーブルに保持する。
   以後の出動指令は保持済みの道路ルートがあればその実時間で ETA を出し、
   移動中の隊は経路上を進む。取得できなかったペアは fail として保持し、
   直線（従来の距離ベース概算）にフォールバックする（再取得はしない）。 */

function get_route(PDO $pdo, int $shiftId, int $stationId, int $propertyId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM routes WHERE shift_id = ? AND station_id = ? AND property_id = ?');
    $stmt->execute([$shiftId, $stationId, $propertyId]);
    $r = $stmt->fetch();
    return $r ?: null;
}

/* 経路座標の間引き（保持・転送サイズの上限。正本は全点を使うが、PHP版は
   サーバー保持のため最大200点に間引く。形状の再現には十分な密度） */
function thin_route_coords(array $coords): array
{
    $n = count($coords);
    if ($n <= 200) {
        return array_values($coords);
    }
    $out = [];
    $step = ($n - 1) / 199;
    for ($i = 0; $i < 200; $i++) {
        $out[] = $coords[(int)round($i * $step)];
    }
    return $out;
}

/* 画面側から報告された取得結果を保持し、道路ルートが取れた場合は、そのペアで
   移動中の隊の現着予定と移動所要時間を道路の実時間へ再計算する
   （正本 recalcActiveEtaForRoute と同じ考え方: 現在位置を保ち、道路ルート上で
   最も近い地点から、残り距離の割合×道路の実時間で進み直す） */
function save_route(PDO $pdo, int $shiftId, int $stationId, int $propertyId, string $status, ?float $km, ?int $mins, ?array $coords): void
{
    $now = time();
    $coordsJson = null;
    if ($status === 'ok' && $coords && count($coords) >= 2) {
        $coordsJson = json_encode(thin_route_coords($coords));
    } else {
        $status = 'fail';
        $km = null;
        $mins = null;
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->prepare('INSERT INTO routes (shift_id, station_id, property_id, status, km, mins, coords_json, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON CONFLICT(shift_id, station_id, property_id) DO UPDATE SET status = excluded.status, km = excluded.km, mins = excluded.mins, coords_json = excluded.coords_json, updated_at = excluded.updated_at')
            ->execute([$shiftId, $stationId, $propertyId, $status, $km, $mins, $coordsJson, $now]);
    } else {
        $pdo->prepare('INSERT INTO routes (shift_id, station_id, property_id, status, km, mins, coords_json, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE status = VALUES(status), km = VALUES(km), mins = VALUES(mins), coords_json = VALUES(coords_json), updated_at = VALUES(updated_at)')
            ->execute([$shiftId, $stationId, $propertyId, $status, $km, $mins, $coordsJson, $now]);
    }
    if ($status !== 'ok' || !$coordsJson || !$mins) {
        return;
    }
    $roadCoords = json_decode($coordsJson, true) ?: [];
    if (count($roadCoords) < 2) {
        return;
    }
    $spd = world_speed($pdo);
    $roadSec = scaled_sec($mins * 60, $spd);
    $stStmt = $pdo->prepare('SELECT lat, lng FROM stations WHERE id = ?');
    $stStmt->execute([$stationId]);
    $stRow = $stStmt->fetch() ?: ['lat' => 0, 'lng' => 0];
    $stmt = $pdo->prepare("SELECT * FROM units WHERE shift_id = ? AND station_id = ? AND status = 'enroute' AND case_id IN "
        . '(SELECT id FROM cases WHERE property_id = ?)');
    $stmt->execute([$shiftId, $stationId, $propertyId]);
    foreach ($stmt->fetchAll() as $u) {
        if (empty($u['move_start']) || empty($u['move_eta'])) {
            continue;
        }
        // 帰投中から転戦した隊（現在地起点で出動した隊）は、待機所起点の再計算の
        // 対象にしない（from が待機所と一致する移動だけを再計算する）
        if (abs((float)$u['from_lat'] - (float)$stRow['lat']) > 0.000001 || abs((float)$u['from_lng'] - (float)$stRow['lng']) > 0.000001) {
            continue;
        }
        $elapsed = $now - (int)$u['move_start'];
        if ($elapsed < 0) {
            continue;
        }
        $oldFrac = $elapsed / max(1, (int)$u['move_eta']);
        if ($oldFrac >= 1) {
            continue; // 既に物件へ到達している隊は再計算しない
        }
        $curPos = [
            (float)$u['from_lat'] + ((float)$u['to_lat'] - (float)$u['from_lat']) * $oldFrac,
            (float)$u['from_lng'] + ((float)$u['to_lng'] - (float)$u['from_lng']) * $oldFrac,
        ];
        $newFrac = frac_along_route($roadCoords, $curPos);
        $remaining = max(15, (int)round((1 - $newFrac) * $roadSec));
        $pdo->prepare("UPDATE units SET move_eta = ?, route_json = ?, route_kind = 'road' WHERE id = ?")
            ->execute([$elapsed + $remaining, $coordsJson, $u['id']]);
    }
}

function dispatch_unit(PDO $pdo, array $case, array $unit, string $actor): void
{
    $now = time();
    $spd = world_speed($pdo);
    $st = $pdo->prepare('SELECT * FROM stations WHERE id = ?');
    $st->execute([$unit['station_id']]);
    $station = $st->fetch();
    /* 帰投中の隊は別現場へ転戦できる（ブルーの確認）。その場合は待機所ではなく
       現在地から向かい、待機所起点の道路ルートは使わない。旧案件には転戦を記録する */
    $redirect = ($unit['status'] ?? '') === 'returning';
    $fromLat = (float)$station['lat'];
    $fromLng = (float)$station['lng'];
    if ($redirect) {
        if (!empty($unit['case_id'])) {
            $old = get_case($pdo, (int)$unit['case_id']);
            if ($old) {
                add_signal($pdo, $old, $actor, '別案件へ転戦 ― ' . $unit['label']);
            }
        }
        /* 鍵のある物件への転戦は、一度帰投（帰所）させる（ブルーの指示）。
           隊員は帰投を続け、帰着した時点で arrive_station が通常の出動フローへ
           つなぐ。鍵のない物件への転戦だけ、現在地から直接向かう */
        if ((int)($case['prop_has_key'] ?? 1) === 1) {
            meta_set($pdo, 'chain_' . (int)$unit['id'], (string)(int)$case['id']);
            $pdo->prepare("UPDATE cases SET state = 'dispatched', unit_id = ?, dispatched_at = ? WHERE id = ?")
                ->execute([$unit['id'], $now, $case['id']]);
            return;
        }
        [$fromLat, $fromLng] = unit_pos($unit, $now);
    }
    $route = $redirect ? null : get_route($pdo, (int)$case['shift_id'], (int)$unit['station_id'], (int)$case['property_id']);
    $routeJson = null;
    $routeKind = 'line';
    if ($route && $route['status'] === 'ok' && !empty($route['mins'])) {
        // 道路ルートが取れているペアは、その実距離・実時間を使う（正本 dispKm/dispEta）
        $eta = scaled_sec((int)$route['mins'] * 60, $spd);
        $routeJson = $route['coords_json'];
        $routeKind = 'road';
    } else {
        $dist = haversine_km($fromLat, $fromLng, (float)$case['prop_lat'], (float)$case['prop_lng']);
        $eta = scaled_sec(eta_seconds($dist), $spd);
    }
    /* 出発までの順序（ブルーの指示）: 出動指令 → メッセージ確認 → 鍵の出納 → 出発。
       指令直後の隊員は「鍵出納中」の枠に入るが、メッセージ確認が済むまでは
       出納も出発も進まない。確認済みの案件はその場で出納へ進む。
       予防派遣は発報とは独立した派遣（正本）: 人間隊員は出納の手順を持たず、
       鍵が要る場合は端末で手動で借りる（交通事故の判定だけは出発時に行う）。
       NPC隊員の予防派遣は従来どおり自動で出納する（ブルーの指示） */
    $pdo->prepare("UPDATE units SET status = 'keyout', case_id = ?, from_lat = ?, from_lng = ?, to_lat = ?, to_lng = ?, move_start = ?, move_eta = ?, route_json = ?, route_kind = ? WHERE id = ?")
        ->execute([$case['id'], $fromLat, $fromLng, $case['prop_lat'], $case['prop_lng'], $now, $eta, $routeJson, $routeKind, $unit['id']]);
    $pdo->prepare("UPDATE cases SET state = 'dispatched', unit_id = ?, dispatched_at = ? WHERE id = ?")
        ->execute([$unit['id'], $now, $case['id']]);
    add_signal($pdo, $case, $actor, '出動指令 ― ' . $unit['label']);
    if (($case['type'] ?? '') === 'patrol') {
        if (($unit['kind'] ?? '') === 'npc') {
            // NPC隊員の予防派遣は自動で出納する。交通事故の判定は出納時に行う
            if (!empty($case['msg_viewed'])) {
                schedule_key_checkout($pdo, $unit);
            }
        } else {
            roll_accident($pdo, $case, $eta, $now);
        }
    } elseif (!empty($case['msg_viewed'])) {
        schedule_key_checkout($pdo, $unit);
    }
}

/* NPC隊員の帰投開始の予定を立てる（現場報告の承認後に呼ぶ）。
   承認と同時に帰投するのではなく、隊員が自分の端末で帰投ボタンを押す
   までのラグ（15〜45秒を速度で割った実効秒数）を置く。人間隊員は端末の
   「帰投する」を自分で押すため対象外。予定は world_meta の ret_<隊員ID> */
function schedule_unit_return(PDO $pdo, array $unit): void
{
    $key = 'ret_' . (int)$unit['id'];
    if (meta_get($pdo, $key, '')) {
        return; // 既に予定済み
    }
    $at = time() + scaled_sec(random_int(15, 45), world_speed($pdo));
    meta_set($pdo, $key, (string)$at);
}

/* 通報後の緊急隊対応の予定を立てる（現場報告時の隊員通報、管制員の通報
   操作、端末の通報ボタンで呼ぶ）。通報後は到着を待って合流し、共同対応が
   終わるまで隊員は帰投しない（ブルーの指示 2026-12-26: 110に続き119も）。
   予定は通報番号ごとに world_meta の pol_<案件ID>_<番号> に「到着予定|
   対応終了予定|段階（0=到着待ち 1=対応中）|隊の呼び名|対応の呼び名」で
   保持し、手順7.7が進める。110と119の両方が立てば2隊とも来て、両方の
   対応が終わるまで帰投しない（ブルーの指示 2026-12-26）。到着まで
   3〜8分、対応5〜15分（どちらも速度換算）。
   119の相手は火災警報なら消防隊、それ以外（倒れた人など）は救急隊 */
function schedule_emergency_response(PDO $pdo, array $case, int $now, string $num): void
{
    $key = 'pol_' . (int)$case['id'] . '_' . $num;
    if (meta_get($pdo, $key, '')) {
        return; // その番号は既に予定済み
    }
    if ($num === '119') {
        [$crew, $service] = (($case['type_label'] ?? '') === '火災警報') ? ['消防隊', '消防'] : ['救急隊', '救急'];
    } else {
        [$crew, $service] = ['警察官', '警察'];
    }
    $spd = world_speed($pdo);
    $arrive = $now + scaled_sec(random_int(180, 480), $spd);
    $done = $arrive + scaled_sec(random_int(300, 900), $spd);
    meta_set($pdo, $key, $arrive . '|' . $done . '|0|' . $crew . '|' . $service);
}

/* その案件で緊急隊の対応がまだ終わっていないか（どちらか1隊でも残れば継続中） */
function emergency_pending(PDO $pdo, int $caseId): bool
{
    return (bool)meta_get($pdo, 'pol_' . $caseId . '_110', '')
        || (bool)meta_get($pdo, 'pol_' . $caseId . '_119', '')
        || (bool)meta_get($pdo, 'pol_' . $caseId, ''); // v0.38.x の単一キー形式
}

/* 鍵の出納の予定を立てる（メッセージ確認が済んだ時点で呼ぶ）。
   出納は確認と同時ではない（ブルーの指摘）: 確認の後、出納までのラグ
   （20〜50秒を速度で割った実効秒数）があってから tick が実際に出納する。
   予定時刻は world_meta の kco_<隊員ID> に保持する */
function schedule_key_checkout(PDO $pdo, array $unit): void
{
    $at = time() + scaled_sec(random_int(20, 50), world_speed($pdo));
    meta_set($pdo, 'kco_' . (int)$unit['id'], (string)$at);
}

/* 鍵の出納の実施（予定時刻が来たら tick が呼ぶ）。貸出記録を作り、信号履歴に
   「鍵出納」を残し、出発予定（move_start）を出納後のラグ（10〜20秒）ぶん先に置く。
   交通事故の判定もこの時点で行い、事故時刻は出発後〜現着前の間に置く */
function perform_key_checkout(PDO $pdo, array $case, array $unit): void
{
    $now = time();
    $spd = world_speed($pdo);
    $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute(['kco_' . (int)$unit['id']]);
    $prop = get_property($pdo, (int)($case['property_id']));
    $hasKey = $prop ? (int)($prop['has_key'] ?? 1) === 1 : true;
    $keyLabel = $prop ? key_label_for($prop) : '';
    if ($hasKey) {
        // 端末で先に借りている場合は貸出記録を二重に作らない
        $chk = $pdo->prepare('SELECT COUNT(*) FROM key_loans WHERE shift_id = ? AND property_id = ? AND unit_label = ? AND back_at IS NULL');
        $chk->execute([$case['shift_id'], $case['property_id'], $unit['label']]);
        if ((int)$chk->fetchColumn() === 0) {
            $pdo->prepare('INSERT INTO key_loans (shift_id, station_id, property_id, key_label, borrower, unit_label, out_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$case['shift_id'], $unit['station_id'], $case['property_id'], $keyLabel, $unit['label'], $unit['label'], $now]);
        }
        add_signal($pdo, $case, $unit['label'], '鍵出納 ― ' . $unit['label'] . ($keyLabel ? '（' . $keyLabel . '）' : ''));
    } else {
        // 鍵のない物件は出納そのものが無い（貸出記録も作らない）。その事実だけ信号に残す
        add_signal($pdo, $case, $unit['label'], '鍵出納 ― ' . $unit['label'] . '（鍵なし）');
    }
    $departAt = $now + scaled_sec(random_int(10, 20), $spd);
    $pdo->prepare('UPDATE units SET move_start = ? WHERE id = ?')->execute([$departAt, $unit['id']]);
    roll_accident($pdo, $case, (int)($unit['move_eta'] ?? 0), $departAt);
}

/* 交通事故の判定（出動のたびに独立に行う。正本 scheduleAccident、確率3%）。
   事故時刻は出発後〜現着前の間に置く */
function roll_accident(PDO $pdo, array $case, int $eta, int $baseAt): void
{
    $accidentAt = null;
    if ($eta > 0 && random_int(1, 100) <= 3) { // 正本 ACCIDENT_PROB = 0.03
        $offset = max(24, (int)round($eta * (0.3 + mt_rand(0, 4000) / 10000.0)));
        if ($offset < $eta - 18) {
            $accidentAt = $baseAt + $offset;
        }
    }
    $pdo->prepare('UPDATE cases SET accident_at = ? WHERE id = ?')->execute([$accidentAt, $case['id']]);
}

/* 帰所の完了処理（待機へ戻し、案件に「帰所」を記録する）。
   NPC隊員は tick が到着時刻で自動完了し、人間隊員は端末の「帰所完了」ボタンで完了する */
function complete_unit_return(PDO $pdo, array $u): void
{
    $pdo->prepare("UPDATE units SET status = 'standby', case_id = NULL, duty_id = NULL, duty_phase = NULL, route_json = NULL, route_kind = NULL, busy_until = NULL WHERE id = ?")
        ->execute([$u['id']]);
    $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute(['kco_' . (int)$u['id']]);
    finish_return_records($pdo, $u);
}

/* 待機所への帰着処理。鍵のある物件への転戦が予約されている（chain_ メタ）場合は、
   帰所の完了処理を済ませてから、そのまま新しい案件の出動フローへ入る */
function arrive_station(PDO $pdo, array $u): void
{
    $chainId = (int)(meta_get($pdo, 'chain_' . (int)$u['id'], '0') ?? '0');
    if ($chainId > 0) {
        $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute(['chain_' . (int)$u['id']]);
        $nc = get_case($pdo, $chainId);
        complete_unit_return($pdo, $u);
        if ($nc && $nc['state'] === 'dispatched' && (int)($nc['unit_id'] ?? 0) === (int)$u['id']) {
            $u2 = get_unit($pdo, (int)($u['id']));
            if ($u2) {
                dispatch_unit($pdo, $nc, $u2, (string)($nc['owner_name'] ?? ''));
            }
        }
        return;
    }
    complete_unit_return($pdo, $u);
}

/* 帰所の記録処理（案件への「帰所」信号と、持っている鍵すべての返納） */
function finish_return_records(PDO $pdo, array $u): void
{
    if (!empty($u['case_id'])) {
        $c = get_case($pdo, (int)$u['case_id']);
        if ($c) {
            add_signal($pdo, $c, $u['label'], '帰所 ― ' . $u['label']);
        }
    }
    // 帰投後は鍵を返納する（ブルーの指示）。転戦で複数物件の鍵を持っている場合は
    // 全て返納し、それぞれの案件の履歴に「鍵返納」を残す
    $loanStmt = $pdo->prepare('SELECT id, property_id, key_label FROM key_loans WHERE shift_id = ? AND unit_label = ? AND back_at IS NULL');
    $loanStmt->execute([$u['shift_id'], $u['label']]);
    foreach ($loanStmt->fetchAll() as $loan) {
        $pdo->prepare('UPDATE key_loans SET back_at = ? WHERE id = ?')->execute([time(), $loan['id']]);
        $lcStmt = $pdo->prepare('SELECT id FROM cases WHERE property_id = ? AND unit_id = ? ORDER BY id DESC LIMIT 1');
        $lcStmt->execute([$loan['property_id'], $u['id']]);
        $lcId = $lcStmt->fetchColumn();
        if ($lcId !== false) {
            $lc = get_case($pdo, (int)$lcId);
            if ($lc) {
                add_signal($pdo, $lc, $u['label'], '鍵返納 ― ' . $u['label'] . ($loan['key_label'] ? '（' . $loan['key_label'] . '）' : ''));
            }
        }
    }
}

function send_unit_returning(PDO $pdo, array $case, string $actor, string $text): void
{
    if (empty($case['unit_id'])) {
        return;
    }
    $stmt = $pdo->prepare('SELECT u.*, s.lat AS s_lat, s.lng AS s_lng FROM units u JOIN stations s ON s.id = u.station_id WHERE u.id = ?');
    $stmt->execute([$case['unit_id']]);
    $u = $stmt->fetch();
    if (!$u) {
        return;
    }
    $now = time();
    [$lat, $lng] = unit_pos($u, $now);
    $routeJson = null;
    $routeKind = 'line';
    $eta = null;
    $route = !empty($u['route_json']) ? (json_decode((string)$u['route_json'], true) ?: null) : null;
    if ($route && count($route) >= 2 && ($u['route_kind'] ?? '') === 'road') {
        // 帰投は、来た道路ルートを現在位置から逆向きにたどる（正本の帰投の動態と同じ考え方）
        $cum = [0.0];
        $total = 0.0;
        for ($i = 1; $i < count($route); $i++) {
            $total += haversine_km((float)$route[$i - 1][0], (float)$route[$i - 1][1], (float)$route[$i][0], (float)$route[$i][1]);
            $cum[] = $total;
        }
        $curDist = frac_along_route($route, [$lat, $lng]) * $total;
        $back = [[$lat, $lng]];
        for ($i = count($route) - 1; $i >= 0; $i--) {
            if ($cum[$i] < $curDist - 1e-9) {
                $back[] = [(float)$route[$i][0], (float)$route[$i][1]];
            }
        }
        if (count($back) >= 2) {
            $routeJson = json_encode($back);
            $routeKind = 'road';
            $eta = scaled_sec(eta_seconds(max(0.1, $curDist)), world_speed($pdo));
        }
    }
    if ($eta === null) {
        $dist = haversine_km($lat, $lng, (float)$u['s_lat'], (float)$u['s_lng']);
        $eta = scaled_sec(eta_seconds($dist), world_speed($pdo));
    }
    $pdo->prepare("UPDATE units SET status = 'returning', from_lat = ?, from_lng = ?, to_lat = ?, to_lng = ?, move_start = ?, move_eta = ?, route_json = ?, route_kind = ? WHERE id = ?")
        ->execute([$lat, $lng, $u['s_lat'], $u['s_lng'], $now, $eta, $routeJson, $routeKind, $u['id']]);
    add_signal($pdo, $case, $actor, $text);
}

/* ---------- 電話（緊急連絡先への発信） ----------
   正本 admin.html と同じ二段階にする:
   第一段階（接続）: 応答した場合は相手の発話（読み上げ文）だけが始まり、
     履歴には「応答あり。通話中…」までしか残らない（ネタバレ防止）。
   第二段階（反映）: 発話が進み終える頃（発話長に応じ約5〜13秒）に、通話内容の
     全文・電話結果・誤操作の判明をまとめて信号履歴へ反映する。
   不通は会話自体が無いため、発信から1分（接続予定時刻）で確定する。
   応答の内訳も正本の decideCallOutcome と同じ:
     防災センターは昼夜を問わず必ず応答／誤操作は時間帯で判定せず不通30%・
     現地応答70%／通常は夜間（22時〜6時）不通50%・応答時は自宅、日中は
     不通25%・応答時は現地65%／自宅35%。 */

function ec_is_night(): bool
{
    $h = (int)date('G');
    return $h >= 22 || $h < 6;
}

/* 発信開始: 結果（応答の内訳と発話文）をこの時点で決め、接続予定時刻を設定する */
function start_ec_call(PDO $pdo, array $case, string $actor): void
{
    $now = time();
    $spd = world_speed($pdo);
    $ci = cust_info($case);
    $kind = 'noanswer';
    $line = '';
    $resultText = '';
    $setArm = 0; // 未セット案件で「これからセットする」と回答があった場合に立てる
    if (($case['type'] ?? '') === 'set') {
        // 未セット案件専用の電話文面（ブルーの指示 2026-12-24）: 異常の有無では
        // なく「警戒がセットされていない」旨の連絡と、それへの応答にする。
        // 応答の内訳は通常案件と同じ（防災センターは必ず応答／夜間は不通が
        // 多く応答時は自宅／日中は現地が多い）。防災センターと現地の応答は
        // 「これからセットする」ので、通話の反映時に警戒開始を早める
        if ($ci['ec_center']) {
            $kind = 'center';
            $line = pick(PHONE_LINES_SET_CENTER);
            $resultText = '応答あり — セットされていない旨を伝え、セットするとの回答';
            $setArm = 1;
            $connect = random_int(9, 30);
        } elseif (ec_is_night()) {
            if (random_int(1, 100) <= 50) {
                $kind = 'noanswer';
                $connect = 60;
            } else {
                $kind = 'home';
                $line = 'はい、' . $ci['ec_short'] . 'です。' . pick(PHONE_LINES_SET_HOME);
                $resultText = '応答あり — 退館済みで、今からではセットできないとの回答';
                $connect = random_int(12, 48);
            }
        } elseif (random_int(1, 100) <= 25) {
            $kind = 'noanswer';
            $connect = 60;
        } elseif (random_int(1, 100) <= 65) {
            $kind = 'site';
            $line = 'はい、' . $ci['ec_short'] . 'です。' . pick(PHONE_LINES_SET_SITE);
            $resultText = '応答あり — セットされていない旨を伝え、セットするとの回答';
            $setArm = 1;
            $connect = random_int(12, 48);
        } else {
            $kind = 'home';
            $line = 'はい、' . $ci['ec_short'] . 'です。' . pick(PHONE_LINES_SET_HOME);
            $resultText = '応答あり — 退館済みで、今からではセットできないとの回答';
            $connect = random_int(12, 48);
        }
    } elseif ($ci['ec_center']) {
        $kind = 'center';
        if ((int)$case['is_misop'] === 1 && (int)$case['misop_revealed'] !== 1) {
            $line = pick(PHONE_LINES_CENTER_MISOP);
        } else {
            $line = pick(PHONE_LINES_CENTER);
        }
        $resultText = '応答あり — 施設内を確認したが異常は見当たらないとの回答';
        $connect = random_int(9, 30); // 常駐窓口のため、やや早く（約9〜30秒）つながる
    } elseif ((int)$case['is_misop'] === 1 && (int)$case['misop_revealed'] !== 1) {
        // 誤操作は時間帯で判定しない（正本 startEcCall: 不通30%／現地応答70%）
        if (random_int(1, 100) <= 30) {
            $kind = 'noanswer';
            $connect = 60;
        } else {
            $kind = 'misop';
            $line = 'はい、' . $ci['ec_short'] . 'です。' . pick(PHONE_LINES_MISOP);
            $resultText = '応答あり';
            $connect = random_int(12, 48);
        }
    } else {
        $night = ec_is_night();
        if (random_int(1, 100) <= ($night ? 50 : 25)) {
            $kind = 'noanswer';
            $connect = 60; // 応答がない場合は1分ちょうどで自動切断
        } elseif ($night) {
            $kind = 'home';
            $line = 'はい、' . $ci['ec_short'] . 'です。' . pick(PHONE_LINES_HOME);
            $resultText = '応答あり';
            $connect = random_int(12, 48);
        } elseif (random_int(1, 100) <= 65) {
            $kind = 'site';
            $line = 'はい、' . $ci['ec_short'] . 'です。' . pick(PHONE_LINES_SITE);
            $resultText = '応答あり';
            $connect = random_int(12, 48);
        } else {
            $kind = 'home';
            $line = 'はい、' . $ci['ec_short'] . 'です。' . pick(PHONE_LINES_HOME);
            $resultText = '応答あり';
            $connect = random_int(12, 48);
        }
    }
    $pending = json_encode(['kind' => $kind, 'line' => $line, 'result' => $resultText, 'set_arm' => $setArm], JSON_UNESCAPED_UNICODE);
    $pdo->prepare("UPDATE cases SET call_state = 'calling', call_result_at = ?, call_line = ?, call_pending = ?, call_reveal_at = NULL, call_outcome = NULL WHERE id = ?")
        ->execute([$now + scaled_sec($connect, $spd), $line, $pending, $case['id']]);
    // 新しい発信をしたら、その物件への折り返し予定は取り消す（正本と同じ）
    cancel_ec_callback($pdo, (string)$case['prop_code']);
    add_signal($pdo, $case, $actor, '緊急連絡先へ発信 ― ' . $ci['ec_name'] . ' ' . $ci['ec_phone'] . '：呼び出し中…（1分以内に応答がなければ自動で切断）');
}

/* 第一段階（接続）: 応答した場合は「通話中」に入り、結論は保留する。
   不通はこの時点で確定させ、折り返しをランダムに予定する */
function connect_ec_call(PDO $pdo, array $case): void
{
    $now = time();
    $spd = world_speed($pdo);
    $ci = cust_info($case);
    $pend = json_decode((string)($case['call_pending'] ?? ''), true) ?: [];
    $kind = $pend['kind'] ?? 'noanswer';
    if ($kind === 'noanswer') {
        $pdo->prepare("UPDATE cases SET call_state = 'done', call_outcome = ?, call_line = NULL, call_pending = NULL WHERE id = ?")
            ->execute(['電話不通 — 発信から1分以内に応答がなく、自動で切断しました', $case['id']]);
        add_signal($pdo, $case, '', '緊急連絡先へ電話 ― ' . $ci['ec_name'] . '：電話不通。発信から1分以内に応答がなく、自動で切断しました。通話内容なし。');
        schedule_ec_callback($pdo, $case);
        return;
    }
    $line = (string)($pend['line'] ?? '');
    // 結論の反映は発話の長さに合わせ、読み上げが進み終える頃（約5〜13秒）にする
    $delay = min(12.0, max(5.0, mb_strlen($line) * 0.13)) + random_int(0, 150) / 100.0;
    $pdo->prepare("UPDATE cases SET call_state = 'talking', call_reveal_at = ? WHERE id = ?")
        ->execute([$now + scaled_sec((int)round($delay), $spd), $case['id']]);
    add_signal($pdo, $case, '', '緊急連絡先へ電話 ― ' . $ci['ec_name'] . '：応答あり。通話中…');
}

/* 第二段階（反映）: 通話内容の全文・電話結果・誤操作の判明をまとめて反映する */
function reveal_ec_call(PDO $pdo, array $case): void
{
    $ci = cust_info($case);
    $pend = json_decode((string)($case['call_pending'] ?? ''), true) ?: [];
    $line = (string)($pend['line'] ?? '');
    $resultText = (string)($pend['result'] ?? '応答あり');
    $isMisop = ($pend['kind'] ?? '') === 'misop' || (($pend['kind'] ?? '') === 'center' && (int)$case['is_misop'] === 1 && (int)$case['misop_revealed'] !== 1);
    if ($isMisop) {
        $pdo->prepare('UPDATE cases SET misop_revealed = 1 WHERE id = ?')->execute([$case['id']]);
    }
    $pdo->prepare("UPDATE cases SET call_state = 'done', call_outcome = ?, call_line = NULL, call_pending = NULL, call_reveal_at = NULL WHERE id = ?")
        ->execute([$resultText, $case['id']]);
    add_signal($pdo, $case, '', '緊急連絡先へ電話 ― ' . $ci['ec_name'] . '：応答あり。通話内容：「' . $line . '」');
    // 未セット案件で「これからセットする」との回答があった場合は、連絡先が
    // 実際にセットしに行くものとして警戒開始を数分後に早める。警戒が開始
    // すれば未セット案件は既存の仕組みで自動解消する（警戒開始を確認）
    if (($case['type'] ?? '') === 'set' && !empty($pend['set_arm'])) {
        $armAt = time() + scaled_sec(random_int(180, 600), world_speed($pdo));
        $pdo->prepare("UPDATE properties SET arm_next = ? WHERE id = ? AND sr = 'off' AND (arm_next IS NULL OR arm_next > ?)")
            ->execute([$armAt, (int)$case['property_id'], $armAt]);
    }
    if ($isMisop) {
        add_signal($pdo, $case, '', '誤操作判明 ― 在館中の本人による操作');
    }
}

/* 物件を今すぐ警戒状態にする（次回サイクルの予約も日次サイクルと同じ式で
   組み直す）。警戒開始の定期処理とは別に、現地で人がセットした場合に使う */
function arm_property_now(PDO $pdo, array $prop, int $now): void
{
    $closeBase = !empty($prop['arm_close']) ? (int)$prop['arm_close'] : $now;
    $nextClose = $closeBase + 86400;
    $newLag = random_int(1, 100) <= 25 ? random_int(10, 120) : 0;
    $next = $nextClose + (random_int(1, 100) <= 5 ? 86400 : 0) + $newLag * 60;
    $pdo->prepare("UPDATE properties SET sr = 'armed', night_disarm = 0, arm_next = ?, arm_lag = ?, arm_close = ? WHERE id = ?")
        ->execute([$next, $newLag, $nextClose, (int)$prop['id']]);
}

/* 未セット案件へ出動した案件が処理完了する時、出動隊員が現地で警戒を
   セットして帰るものとする（ブルーの指摘 2026-12-24）。物件がまだ
   未警戒（sr='off'）の場合だけセットする */
function officer_arm_on_close(PDO $pdo, array $case): void
{
    if (($case['type'] ?? '') !== 'set' || empty($case['report_json'])) {
        return;
    }
    $prop = get_property($pdo, (int)((int)$case['property_id']));
    if (!$prop || ($prop['sr'] ?? '') !== 'off') {
        return;
    }
    arm_property_now($pdo, $prop, time());
    // 実行者は出動した隊員（get_case は隊員名を持たないため、隊員IDから引く）
    $actor = '';
    if (!empty($case['unit_id'])) {
        $uStmt = $pdo->prepare('SELECT label FROM units WHERE id = ?');
        $uStmt->execute([(int)$case['unit_id']]);
        $actor = (string)($uStmt->fetchColumn() ?: '');
    }
    add_signal($pdo, $case, $actor, '現地で警戒をセット ― ' . (string)$case['prop_name']);
}

/* 不通後の折り返し予定（world_meta に JSON で保持。必ず来るものではなく35%だけ） */
function schedule_ec_callback(PDO $pdo, array $case): void
{
    if (random_int(1, 100) > 35) {
        return;
    }
    $ci = cust_info($case);
    $list = json_decode((string)(meta_get($pdo, 'ec_callbacks', '[]') ?? '[]'), true) ?: [];
    $list[] = [
        'at' => time() + scaled_sec(random_int(120, 600), world_speed($pdo)),
        'case_id' => (int)$case['id'],
        'prop_code' => (string)$case['prop_code'],
        'prop_name' => (string)$case['prop_name'],
        'ec_name' => $ci['ec_name'],
        'ec_center' => $ci['ec_center'] ? 1 : 0,
    ];
    meta_set($pdo, 'ec_callbacks', json_encode($list, JSON_UNESCAPED_UNICODE));
}

function cancel_ec_callback(PDO $pdo, string $propCode): void
{
    $raw = meta_get($pdo, 'ec_callbacks', '[]');
    if ($raw === null || $raw === '[]') {
        return;
    }
    $list = json_decode($raw, true) ?: [];
    $kept = array_values(array_filter($list, fn($e) => ($e['prop_code'] ?? '') !== $propCode));
    if (count($kept) !== count($list)) {
        meta_set($pdo, 'ec_callbacks', json_encode($kept, JSON_UNESCAPED_UNICODE));
    }
}

/* 折り返し予定の発火: 緊急連絡先本人からの入電として入電パネルへ出す（内容は応答まで出さない） */
function fire_ec_callbacks(PDO $pdo, array $shift): void
{
    $raw = meta_get($pdo, 'ec_callbacks', '[]');
    if ($raw === null || $raw === '[]') {
        return;
    }
    $list = json_decode($raw, true) ?: [];
    $now = time();
    $due = array_values(array_filter($list, fn($e) => (int)($e['at'] ?? 0) <= $now));
    if (!$due) {
        return;
    }
    $kept = array_values(array_filter($list, fn($e) => (int)($e['at'] ?? 0) > $now));
    meta_set($pdo, 'ec_callbacks', json_encode($kept, JSON_UNESCAPED_UNICODE));
    foreach ($due as $e) {
        $cbCase = !empty($e['case_id']) ? get_case($pdo, (int)$e['case_id']) : null;
        // 未セット案件の折り返しは専用文面にする（ブルーの指示 2026-12-24）
        $isSet = $cbCase && ($cbCase['type'] ?? '') === 'set';
        if (!empty($e['ec_center'])) {
            $text = pick($isSet ? CALLBACK_LINES_SET_CENTER : CALLBACK_LINES_CENTER);
        } elseif (!ec_is_night() && random_int(1, 100) <= 40) {
            $text = 'もしもし、' . explode('（', (string)$e['ec_name'])[0] . 'です。' . pick($isSet ? CALLBACK_LINES_SET_SITE : CALLBACK_LINES_SITE);
        } else {
            $text = 'もしもし、' . explode('（', (string)$e['ec_name'])[0] . 'です。' . pick($isSet ? CALLBACK_LINES_SET_HOME : CALLBACK_LINES_HOME);
        }
        if ($cbCase && ($cbCase['owner_kind'] ?? '') === 'npc') {
            // NPC管制員の案件の折り返しは、その卓の中で完結させる: 入電パネルには
            // 出さず、NPCが応答したものとして内容まで信号履歴に残す
            add_signal($pdo, $cbCase, '', '折り返し入電 ― ' . $e['ec_name'] . ' → ' . $e['prop_name'] . '：着信');
            add_signal($pdo, $cbCase, (string)$cbCase['owner_name'], '入電応答 ― ' . $e['ec_name'] . ' → ' . $e['prop_name'] . '：音声で確認。内容：「' . $text . '」');
            continue;
        }
        $pdo->prepare('INSERT INTO console_calls (shift_id, case_id, kind, from_label, prop_name, content, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$shift['id'], !empty($e['case_id']) ? (int)$e['case_id'] : null, 'callback', (string)$e['ec_name'], (string)$e['prop_name'], $text, $now]);
        if ($cbCase) {
            add_signal($pdo, $cbCase, '', '折り返し入電 ― ' . $e['ec_name'] . ' → ' . $e['prop_name'] . '：着信');
        }
    }
}

/* ---------- 隊員からの入電（現着／報告時の確認電話） ----------
   自分（人間管制員）の案件で、NPC隊員が現着したタイミングで入電が入る。
   報告はフォーム（システム）で送るのが原則のため、報告そのものは電話では来ない
   （通知は信号履歴と隊員報告フィードで届く）。報告送信後の確認依頼の電話は必須で、
   その際に概要を言うかどうかは隊員の気分次第（半々で抽選する）。
   着信時点では内容を出さず、発信者と物件だけを信号履歴に残す（本文は確認した時点で初めて記録する）。
   人間端末の隊員は本人が別端末で操作しているため、入電は作らない。 */
function push_officer_call(PDO $pdo, array $case, array $unit, string $when): void
{
    $isHuman = ($case['owner_kind'] ?? '') === 'human';
    $isNpc = ($case['owner_kind'] ?? '') === 'npc';
    // NPC管制員の案件では、報告送信後の入電だけをその卓の中で完結させる
    // （入電パネルには出さず、信号履歴に電話として残す。ブルーの指示 2026-12-23）
    if (!$isHuman && !($isNpc && $when === 'report')) {
        return;
    }
    $unitName = (string)$unit['label'];
    $propName = (string)$case['prop_name'];
    $isPatrol = ($case['type'] ?? '') === 'patrol';
    if ($when === 'arrive') {
        $text = pick($isPatrol ? PATROL_ARRIVE_CALLS : UNIT_ARRIVE_CALLS);
    } else {
        $rep = case_report($case);
        // 概要を言うかどうかは隊員の気分次第（半々）。言わない場合は確認依頼だけの文面を使う
        if (random_int(1, 100) <= 50) {
            $text = pick($isPatrol ? PATROL_REPORT_NOTIFY_CALLS : UNIT_REPORT_NOTIFY_CALLS);
            $text = strtr($text, [
                '{summary}' => rtrim((string)($rep['summary'] ?? ''), '。') . '。',
                '{result}' => (string)($rep['result'] ?? ''),
            ]);
        } else {
            $text = pick($isPatrol ? PATROL_REPORT_NOTIFY_CALLS_PLAIN : UNIT_REPORT_NOTIFY_CALLS_PLAIN);
        }
    }
    $text = strtr($text, ['{unit}' => $unitName, '{prop}' => $propName]);
    if ($isNpc) {
        add_signal($pdo, $case, (string)$case['owner_name'], '隊員から入電（電話） ' . $unitName . ' → ' . $case['prop_code'] . ' ' . $case['prop_name'] . '：「' . $text . '」');
        return;
    }
    $pdo->prepare('INSERT INTO console_calls (shift_id, case_id, kind, from_label, prop_name, content, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$case['shift_id'], $case['id'], 'unit', $unitName, $propName, $text, time()]);
    add_signal($pdo, $case, '', '隊員から入電 ― ' . $unitName . ' → ' . $propName . '：着信');
}

/* ---------- 交通事故 ----------
   正本 admin.html の交通事故と同じ: 出動中（移動中）の隊員が、ごく僅かな確率で
   交通事故を起こす。発生は出動指令のたびに独立に判定し（dispatch_unit 内、
   確率3%＝正本 ACCIDENT_PROB）、事故時刻は移動の途中に置く。
   事故が起きた隊は現地へ行けなくなるため、案件は受信確認済みへ戻して再指令
   できるようにし、予防派遣はその回を中止する。事故を起こした隊は事故処理の
   ため出動できなくなり、事故発生から30分を目安に待機所へ復帰して待機を
   再開する（busy_until = 事故時刻＋30分相当）。事故の連絡は隊員からの入電で
   入り（自分の案件のみ。他の管制員の案件では信号履歴にだけ残す）、経過は
   信号履歴・隊員報告・勤務記録に残る。 */

function accident_call_text(string $unitName, string $propName, string $detail): string
{
    /* 事故の第一報では復帰見込み（30分で復帰など）は述べない。復帰までの目安は
       待機所パネル・信号履歴など管制側の表示で扱い、隊員の入電文面には入れない */
    return pick([
        '管制、こちら' . $unitName . '。' . $propName . 'へ移動中に交通事故を起こしました。' . $detail . '。現地へは向かえません。事故処理を行います。',
        '管制、' . $unitName . 'です。移動中に交通事故を起こしました。' . $detail . '。このままでは現地確認に行けません。事故処理を行います。',
    ]);
}

/* 事故の入電: 自分（人間管制員）の案件では入電パネルへ出す。他の管制員の案件では
   その管制員の受領として信号履歴にだけ残す（正本 pushAccidentCall と同じ） */
function push_accident_call(PDO $pdo, array $case, array $unit, string $detail): void
{
    $callText = accident_call_text((string)$unit['label'], (string)$case['prop_name'], $detail);
    if (($case['owner_kind'] ?? '') === 'human') {
        $pdo->prepare('INSERT INTO console_calls (shift_id, case_id, kind, from_label, prop_name, content, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$case['shift_id'], $case['id'], 'accident', $unit['label'], (string)$case['prop_name'], $callText, time()]);
        add_signal($pdo, $case, '', '隊員から入電 ― ' . $unit['label'] . ' → ' . $case['prop_code'] . ' ' . $case['prop_name'] . '：着信');
    } elseif (($case['owner_kind'] ?? '') === 'npc') {
        add_signal($pdo, $case, (string)$case['owner_name'], '隊員から入電（電話） ' . $unit['label'] . ' → ' . $case['prop_code'] . ' ' . $case['prop_name'] . '：「' . $callText . '」');
    }
}

/* 事故の発生処理: 隊は事故対応中へ、案件は受信確認済みへ戻す（予防派遣は中止） */
function trigger_accident(PDO $pdo, array $case): void
{
    $now = time();
    if (empty($case['unit_id'])) {
        return;
    }
    $stmt = $pdo->prepare('SELECT u.*, s.name AS station_name, s.lat AS s_lat, s.lng AS s_lng FROM units u JOIN stations s ON s.id = u.station_id WHERE u.id = ?');
    $stmt->execute([$case['unit_id']]);
    $u = $stmt->fetch();
    if (!$u || $u['status'] !== 'enroute') {
        $pdo->prepare('UPDATE cases SET accident_at = NULL WHERE id = ?')->execute([$case['id']]);
        return;
    }
    $detail = pick(ACCIDENT_TEXTS);
    push_accident_call($pdo, $case, $u, $detail);
    // 事故を起こした隊を「事故対応中」にする: 事故地点の現在位置を控え、
    // 事故発生＋30分相当を復帰時刻（busy_until）として待機不可にする
    [$curLat, $curLng] = unit_pos($u, $now);
    $recovery = scaled_sec(30 * 60, world_speed($pdo));
    $busyUntil = $now + $recovery;
    $pdo->prepare("UPDATE units SET status = 'accident', case_id = NULL, from_lat = ?, from_lng = ?, to_lat = ?, to_lng = ?, move_start = ?, move_eta = ?, busy_until = ?, route_json = NULL, route_kind = 'line' WHERE id = ?")
        ->execute([$curLat, $curLng, $u['s_lat'], $u['s_lng'], $now, $recovery, $busyUntil, $u['id']]);
    $recoverClock = date('H:i', $busyUntil);
    if (($case['type'] ?? '') === 'patrol') {
        // 予防派遣の移動中の事故: その回の派遣は中止し、報告として記録する
        $report = ['result' => '交通事故', 'detail' => '', 'cause' => '',
                   'summary' => '移動中に交通事故（' . $detail . '）を起こしたため、予防派遣は中止した。',
                   'by' => $u['label'], 'at' => $now, 'zones' => []];
        $pdo->prepare("UPDATE cases SET accident = 1, accident_count = accident_count + 1, accident_at = NULL, unit_id = NULL, report_json = ?, state = 'closed', closed_at = ? WHERE id = ?")
            ->execute([json_encode($report, JSON_UNESCAPED_UNICODE), $now, $case['id']]);
        add_signal($pdo, $case, (string)($case['owner_name'] ?? ''),
            '交通事故 ' . $u['label'] . '（' . $u['station_name'] . '）→ ' . $case['prop_code'] . ' ' . $case['prop_name'] . '（予防派遣）：移動中に、隊員が' . $detail . '。予防派遣は中止した。' . $u['label'] . ' は事故発生から30分を目安に待機所へ復帰する（復帰予定 ' . $recoverClock . '）。');
        return;
    }
    $pdo->prepare("UPDATE cases SET accident = 1, accident_count = accident_count + 1, accident_at = NULL, double_at = NULL, state = 'claimed', unit_id = NULL, dispatched_at = NULL WHERE id = ?")
        ->execute([$case['id']]);
    $msg = '交通事故 ' . $u['label'] . '（' . $u['station_name'] . '）→ ' . $case['prop_code'] . ' ' . $case['prop_name']
        . '：出動中の移動で、隊員が' . $detail . '。隊員は現地へ向かえず、事故処理を行う。案件は受信確認済みの状態に戻し、再指令待ちとした。'
        . $u['label'] . ' は事故発生から30分を目安に待機所へ復帰する（復帰予定 ' . $recoverClock . '）。';
    add_signal($pdo, $case, ($case['owner_kind'] ?? '') === 'npc' ? (string)$case['owner_name'] : '', $msg);
}

/* ---------- NPC隊員の報告生成 ---------- */

/* NPC隊員の検索結果の抽選（従来は報告生成時に一括で決めていたものを、
   検索開始時に先に決めるための分離。戻り値: [result, detail, cause, summary, call]） */
function npc_roll_outcome(array $case): array
{
    $call = null; // '110' | '119' | null
    if ((int)$case['is_misop'] === 1) {
        $result = '誤報';
        $detail = '';
        $cause = pick(FALSE_CAUSE_OPTIONS);
        $summary = pick(NPC_REPORT_MISOP);
    } else {
        $roll = random_int(1, 100);
        if ($case['type'] === 'intrusion' && $roll <= 3 && (int)$case['is_double'] !== 1) {
            // 不審者との鉢合わせ（3%）。二重警報の案件では発生しない（正本と同じ）
            $result = '異常あり';
            $detail = '不審者と鉢合わせ';
            $cause = '第三者の行為（侵入・破壊等）';
            $summary = '検索中、不審者と鉢合わせた。身の安全を確保し、110番へ通報した。';
            $call = '110';
        } elseif ($roll <= 7) {
            // 病人・負傷者の発見は正本の共有ライフサイクルで 4%（鉢合わせ3%とは別枠）
            $result = '異常あり';
            $detail = '倒れた人を発見';
            $cause = '原因不明（現場で特定できず）';
            $summary = '検索中、倒れている人を発見。119番へ救急要請した。';
            $call = '119';
        } elseif ($roll <= 21) {
            $result = '異常あり';
            $pool = $case['type'] === 'patrol' ? PATROL_DETAIL_POOL : (DETAIL_POOLS[$case['type_label']] ?? DETAIL_POOLS['侵入警報']);
            $detail = pick($pool);
            $cause = pick(CAUSE_OPTIONS);
            $summary = $case['zone_name'] . '：' . $detail . '。現場を保存して待機しています。';
            if (in_array($detail, DETAIL_CALL110, true)) {
                $call = '110';
            } elseif (in_array($case['type_label'], DETAIL_CALL119_TYPES, true)) {
                $call = '119';
            }
        } elseif ($roll <= 36) {
            $result = '誤報';
            $detail = '';
            $cause = pick(FALSE_CAUSE_OPTIONS);
            $summary = $case['zone_name'] . 'を確認。異常の形跡はなく、誤報と判断しました。';
        } else {
            $result = '異常なし';
            $detail = '';
            $cause = '';
            $summary = pick(NPC_REPORT_OK);
        }
    }
    return [$result, $detail, $cause, $summary, $call];
}

/* NPC隊員の検索計画: 検索開始時に結果とゾーンごとの点検結果を先に決め、
   下書き（draft）として保存する。検索の経過に合わせて npc_progress_search が
   ゾーンを1つずつ「点検済み」にしていくため、コンソールの点検状況にも
   人間隊員と同じライブ感が出る（ブルーの指示）。計画は plan キーの中だけに置き、
   報告の確定までは result/summary 等の表示項目には出さない */
function npc_plan_search(PDO $pdo, array $case, array $unit): void
{
    [$result, $detail, $cause, $summary, $call] = npc_roll_outcome($case);
    $zones = json_decode($case['zones_json'] ?? '[]', true) ?: [];
    $alarmIdx = null;
    $doubleIdx = null;
    foreach ($zones as $i => $z) {
        if (($z['name'] ?? '') === $case['zone_name']) {
            $alarmIdx = $i;
        }
        if (!empty($case['double_zone_name']) && ($z['name'] ?? '') === $case['double_zone_name']) {
            $doubleIdx = $i;
        }
    }
    $zoneResults = [];
    foreach ($zones as $i => $z) {
        $zoneResults[(string)$i] = ['result' => '異常なし', 'detail' => '', 'cause' => ''];
    }
    if ($alarmIdx !== null && $result === '異常あり') {
        $zoneResults[(string)$alarmIdx] = ['result' => '異常あり', 'detail' => $detail, 'cause' => $cause];
    } elseif ($alarmIdx !== null && $result === '誤報') {
        $zoneResults[(string)$alarmIdx] = ['result' => '誤報', 'detail' => '', 'cause' => $cause];
    }
    // 点検の順序: 発報ゾーンは最後に回し、それ以外は物件の並び順（二重警報の追加ゾーンは発報ゾーンの直前）
    $order = [];
    foreach ($zones as $i => $z) {
        if ($i !== $alarmIdx && $i !== $doubleIdx) {
            $order[] = $i;
        }
    }
    if ($doubleIdx !== null && $doubleIdx !== $alarmIdx) {
        $order[] = $doubleIdx;
    }
    if ($alarmIdx !== null) {
        $order[] = $alarmIdx;
    }
    $draft = ['draft' => true, 'zones' => [],
              'plan' => ['result' => $result, 'detail' => $detail, 'cause' => $cause, 'summary' => $summary,
                         'call' => $call, 'zone_results' => $zoneResults, 'order' => $order]];
    $pdo->prepare('UPDATE cases SET report_json = ? WHERE id = ?')
        ->execute([json_encode($draft, JSON_UNESCAPED_UNICODE), $case['id']]);
    bump_state_rev($pdo);
}

/* NPC隊員の検索の経過: 検索開始（search_at）から点検終了（search_end）までの
   経過割合に応じて、計画したゾーンを順に点検済みにしていく。
   報告作成の時間は点検とは別に report_at 側で数える */
function npc_progress_search(PDO $pdo, array $case, array $unit, int $now): void
{
    $rep = case_report($case);
    if (empty($rep['draft']) || empty($rep['plan'])) {
        return;
    }
    $start = (int)($case['search_at'] ?? 0);
    $end = (int)($unit['search_end'] ?? 0);
    if (!$start || !$end || $end <= $start) {
        return;
    }
    $frac = max(0.0, min(1.0, ($now - $start) / ($end - $start)));
    $order = $rep['plan']['order'] ?? [];
    $n = count($order);
    if (!$n) {
        return;
    }
    $zones = $rep['zones'] ?? [];
    $changed = false;
    foreach ($order as $k => $idx) {
        if ($frac >= ($k + 1) / ($n + 1) && !isset($zones[(string)$idx])) {
            $zones[(string)$idx] = $rep['plan']['zone_results'][(string)$idx] ?? ['result' => '異常なし', 'detail' => '', 'cause' => ''];
            $changed = true;
        }
    }
    if ($changed) {
        $rep['zones'] = $zones;
        $pdo->prepare('UPDATE cases SET report_json = ? WHERE id = ?')
            ->execute([json_encode($rep, JSON_UNESCAPED_UNICODE), $case['id']]);
        bump_state_rev($pdo);
    }
}

function npc_make_report(PDO $pdo, array $case, array $unit): void
{
    $now = time();
    // 検索計画がある場合はその結果で確定する（ゾーンは全て点検済みの状態にする）
    $draft = case_report($case);
    if (!empty($draft['draft']) && !empty($draft['plan'])) {
        $plan = $draft['plan'];
        $result = $plan['result'];
        $detail = $plan['detail'];
        $cause = $plan['cause'];
        $summary = $plan['summary'];
        $call = $plan['call'];
        $zoneResults = $plan['zone_results'] ?? [];
    } else {
        [$result, $detail, $cause, $summary, $call] = npc_roll_outcome($case);
        $zoneResults = [];
    }
    $report = ['result' => $result, 'detail' => $detail, 'cause' => $cause, 'summary' => $summary,
               'by' => $unit['label'], 'at' => $now, 'zones' => $zoneResults];
    $pdo->prepare("UPDATE cases SET state = 'reported', report_json = ? WHERE id = ?")
        ->execute([json_encode($report, JSON_UNESCAPED_UNICODE), $case['id']]);
    $pdo->prepare("UPDATE units SET status = 'reported', report_at = ? WHERE id = ?")->execute([$now, $unit['id']]);
    add_signal($pdo, $case, $unit['label'], '現場報告 ― ' . $result . ($detail ? '（' . $detail . '）' : '') . '：' . $summary);
    // 二重警報の案件では現場の隊員は110番通報をしない（気付いた管制員が通常の
    // 110操作で行う。正本の分担）。119番は従来どおり
    if ($call === '110' && (int)$case['is_double'] === 1) {
        $call = null;
    }
    if ($call === '110' && !(int)$case['called110']) {
        $pdo->prepare("UPDATE cases SET called110 = 1, called110_by = ? WHERE id = ?")->execute([$unit['label'] . '（現場から）', $case['id']]);
        add_signal($pdo, $case, $unit['label'], '110番通報 ― ' . $unit['label'] . '（現場から）');
        // 通報後は到着した隊と合流して対応し、終わってから帰投する
        schedule_emergency_response($pdo, $case, $now, '110');
    }
    if ($call === '119' && !(int)$case['called119']) {
        $pdo->prepare("UPDATE cases SET called119 = 1, called119_by = ? WHERE id = ?")->execute([$unit['label'] . '（現場から）', $case['id']]);
        add_signal($pdo, $case, $unit['label'], '119番通報 ― ' . $unit['label'] . '（現場から）');
        schedule_emergency_response($pdo, $case, $now, '119');
    }
    // 報告送信後の入電は必須（ブルーの指示）。報告そのものはシステム通知が原則で、
    // 電話は確認依頼のみ。概要を言うかどうかは隊員の気分次第（push_officer_call 側で抽選）
    $fresh = get_case($pdo, (int)$case['id']);
    if ($fresh) {
        push_officer_call($pdo, $fresh, $unit, 'report');
    }
}
