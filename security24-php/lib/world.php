<?php
// 世界の生成と進行、状態の組み立て。進行ロジックはここに一元化し、
// cron/tick.php と api.php の双方から同じ関数を使う。

/* ---------- 小物 ---------- */

function pick(array $arr)
{
    return $arr[array_rand($arr)];
}

function haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
}

/* 座標列の上を frac（0〜1）の位置まで進んだ地点。区間距離（ハバーサイン）で按分する
   （正本 admin.html の posAlongRoute と同じ） */
function pos_along_route(array $coords, float $frac): array
{
    $n = count($coords);
    if ($n === 0) {
        return [0.0, 0.0];
    }
    if ($n === 1 || $frac <= 0) {
        return [(float)$coords[0][0], (float)$coords[0][1]];
    }
    if ($frac >= 1) {
        return [(float)$coords[$n - 1][0], (float)$coords[$n - 1][1]];
    }
    $segs = [];
    $total = 0.0;
    for ($i = 0; $i < $n - 1; $i++) {
        $d = haversine_km((float)$coords[$i][0], (float)$coords[$i][1], (float)$coords[$i + 1][0], (float)$coords[$i + 1][1]);
        $segs[] = $d;
        $total += $d;
    }
    if ($total <= 0) {
        return [(float)$coords[0][0], (float)$coords[0][1]];
    }
    $target = $total * $frac;
    foreach ($segs as $j => $seg) {
        if ($target <= $seg || $j === count($segs) - 1) {
            $f = $seg > 0 ? max(0.0, min(1.0, $target / $seg)) : 0.0;
            return [
                (float)$coords[$j][0] + ((float)$coords[$j + 1][0] - (float)$coords[$j][0]) * $f,
                (float)$coords[$j][1] + ((float)$coords[$j + 1][1] - (float)$coords[$j][1]) * $f,
            ];
        }
        $target -= $seg;
    }
    return [(float)$coords[$n - 1][0], (float)$coords[$n - 1][1]];
}

/* 任意の地点 pos に最も近い、座標列上の進み具合（0〜1）。正本の fracAlongRoute と同じ */
function frac_along_route(array $coords, array $pos): float
{
    $n = count($coords);
    if ($n < 2) {
        return 0.0;
    }
    $segs = [];
    $total = 0.0;
    for ($i = 0; $i < $n - 1; $i++) {
        $d = haversine_km((float)$coords[$i][0], (float)$coords[$i][1], (float)$coords[$i + 1][0], (float)$coords[$i + 1][1]);
        $segs[] = $d;
        $total += $d;
    }
    if ($total <= 0) {
        return 0.0;
    }
    $kx = cos(deg2rad((float)$pos[0])) * 111.32;
    $ky = 110.57;
    $px = (float)$pos[1] * $kx;
    $py = (float)$pos[0] * $ky;
    $best = PHP_FLOAT_MAX;
    $bestDist = 0.0;
    $acc = 0.0;
    for ($j = 0; $j < $n - 1; $j++) {
        $ax = (float)$coords[$j][1] * $kx;
        $ay = (float)$coords[$j][0] * $ky;
        $bx = (float)$coords[$j + 1][1] * $kx;
        $by = (float)$coords[$j + 1][0] * $ky;
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $len2 = $dx * $dx + $dy * $dy;
        $t = $len2 > 0 ? (($px - $ax) * $dx + ($py - $ay) * $dy) / $len2 : 0.0;
        $t = max(0.0, min(1.0, $t));
        $qx = $ax + $dx * $t;
        $qy = $ay + $dy * $t;
        $dd = ($px - $qx) ** 2 + ($py - $qy) ** 2;
        if ($dd < $best) {
            $best = $dd;
            $bestDist = $acc + $segs[$j] * $t;
        }
        $acc += $segs[$j];
    }
    return max(0.0, min(1.0, $bestDist / $total));
}

// 物件座標: エリア代表点 + 物件コードから決まる小さなずらし（レガシー版 coordFor と同じ方式）
function coord_for(string $area, string $code): array
{
    $c = AREA_COORDS[$area] ?? [36.2, 138.25];
    $h = 0;
    $len = strlen($code);
    for ($i = 0; $i < $len; $i++) {
        $h = ($h * 31 + ord($code[$i])) & 0xFFFFFFFF;
    }
    $isWard = strpos($area, '東京・') === 0 && !in_array(explode('・', $area)[1] ?? '', ['八王子', '立川', '町田'], true);
    $spread = $isWard ? 0.022 : 0.06;
    $j1 = (($h % 100) / 100 - 0.5) * $spread;
    $j2 = ((($h >> 8) % 100) / 100 - 0.5) * $spread;
    return [$c[0] + $j1, $c[1] + $j2];
}

function city_of(string $area): string
{
    $p = explode('・', $area);
    return $p[1] ?? $area;
}

function active_shift(PDO $pdo): ?array
{
    $s = $pdo->query("SELECT * FROM shifts WHERE status = 'active' ORDER BY id DESC LIMIT 1")->fetch();
    return $s ?: null;
}

/* その物件で対応中の（未完了の）最新案件。手動の鍵出納などを案件の信号履歴へ
   紐づけるために使う。無ければ null */
function active_case_for_property(PDO $pdo, int $shiftId, int $propertyId): ?array
{
    $stmt = $pdo->prepare("SELECT id FROM cases WHERE shift_id = ? AND property_id = ? AND state != 'closed' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$shiftId, $propertyId]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : get_case($pdo, (int)$id);
}

function add_signal(PDO $pdo, array $case, string $actor, string $text): void
{
    $stmt = $pdo->prepare('INSERT INTO signals (shift_id, case_id, at, actor, text) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$case['shift_id'], $case['id'], time(), $actor, $text]);
    bump_state_rev($pdo);
}

/* ---------- 差分ポーリング用の世界リビジョン ----------
   案件・信号など state 応答に載る内容が変わるたびに +1 する単調カウンタ。
   クライアントは前回の rev を送り、一致すればサーバーは重い一覧読みを
   せず軽量応答（隊員の位置だけ）で済ませる。加算は単一SQLで原子的行う */
function state_rev(PDO $pdo): int
{
    return (int)(meta_get($pdo, 'state_rev', '0') ?? '0');
}

function bump_state_rev(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        meta_set($pdo, 'state_rev', (string)(state_rev($pdo) + 1));
        return;
    }
    $pdo->prepare("INSERT INTO world_meta (k, v) VALUES ('state_rev', '1') "
        . 'ON DUPLICATE KEY UPDATE v = CAST(v AS UNSIGNED) + 1')->execute();
}

function get_case(PDO $pdo, int $caseId): ?array
{
    $stmt = $pdo->prepare('SELECT c.*, p.name AS prop_name, p.area AS prop_area, p.addr AS prop_addr, '
        . 'p.cust_no, p.code AS prop_code, p.machine_no, p.ec_center, p.kind_tail, p.lat AS prop_lat, p.lng AS prop_lng, '
        . 'p.station_id AS prop_station_id, p.has_key AS prop_has_key, p.zones_json FROM cases c JOIN properties p ON p.id = c.property_id WHERE c.id = ?');
    $stmt->execute([$caseId]);
    $c = $stmt->fetch();
    return $c ?: null;
}

/* ---------- 顧客情報（緊急連絡先） ----------
   正本 admin.html の custInfo と同じ考え方: 物件コードから決定的に導く。
   緊急連絡先が防災センターになるのは、公共施設系（ec_center 印、または種別が
   集会所・会館）の物件だけ（正本の ecIsCenter と同じ）。 */
function cust_info(array $c): array
{
    $code = (string)($c['prop_code'] ?? '');
    $h = 0;
    $len = strlen($code);
    for ($i = 0; $i < $len; $i++) {
        $h = ($h * 31 + ord($code[$i])) & 0xFFFFFFFF;
    }
    $pickH = function (array $arr, int $salt) use ($h) {
        return $arr[(($h >> $salt) & 0x7FFFFFFF) % count($arr)];
    };
    $center = !empty($c['ec_center']) || in_array($c['kind_tail'] ?? '', ['集会所', '会館'], true);
    $ecPhone = '0' . (70 + (($h >> 4) % 3) * 10) . '-' . (1000 + (($h >> 3) % 9000)) . '-' . (1000 + (($h >> 11) % 9000));
    return [
        'ec_name' => $center ? '防災センター（24時間常駐）' : $pickH(CUST_EC_NAMES, 13),
        'ec_phone' => $ecPhone,
        'ec_center' => $center,
        'ec_short' => $center ? '防災センター' : explode('（', $pickH(CUST_EC_NAMES, 13))[0],
    ];
}

/* ---------- 勤務開始（世界の生成） ---------- */

function start_shift(PDO $pdo, string $startedBy, string $mode = 'normal'): int
{
    $cfg = app_config();
    $now = time();
    if ($mode !== 'training') {
        $mode = 'normal';
    }
    if (active_shift($pdo)) {
        throw new RuntimeException('既に進行中の勤務があります。');
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO shifts (status, started_at, started_by, mode, next_reception_no) VALUES ('active', ?, ?, ?, ?)")
            ->execute([$now, $startedBy, $mode, (int)($cfg['reception_start'] ?? 650000001)]);
        $shiftId = (int)$pdo->lastInsertId();

        // 対象エリア: 通常=全80エリア / 訓練=東京23エリアのみ（レガシー版の訓練モードと同じ）
        $targetAreas = array_keys(AREA_COORDS);
        if ($mode === 'training') {
            $targetAreas = array_values(array_filter($targetAreas, function ($a) {
                return strpos($a, '東京・') === 0 && !in_array(city_of($a), ['八王子', '立川', '町田'], true);
            }));
        }

        // 待機所（対象エリアごとに1か所）
        $insSt = $pdo->prepare('INSERT INTO stations (shift_id, area, city, name, lat, lng) VALUES (?, ?, ?, ?, ?, ?)');
        $stationByArea = [];
        foreach ($targetAreas as $area) {
            $ll = AREA_COORDS[$area];
            $city = city_of($area);
            $insSt->execute([$shiftId, $area, $city, $city . '待機所', $ll[0], $ll[1]]);
            $stationByArea[$area] = (int)$pdo->lastInsertId();
        }

        // 物件500件: エリアをシャッフルして順に割り当てる（全エリアに行き渡る）
        $count = (int)($cfg['property_count'] ?? 500);
        $areas = $targetAreas;
        shuffle($areas);
        $usedNames = [];
        $usedCodes = [];
        $usedCust = [];
        $insP = $pdo->prepare('INSERT INTO properties (shift_id, station_id, code, cust_no, name, area, addr, kind_tail, ec_center, machine_no, lat, lng, zones_json, has_key, arm_at, sr, arm_clock, arm_lag, arm_next, arm_close, lock_contract) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $propCountByArea = [];
        for ($i = 0; $i < $count; $i++) {
            $area = $areas[$i % count($areas)];
            $city = city_of($area);
            $kind = pick(GEN_KINDS);
            $name = null;
            for ($t = 0; $t < 16 && !$name; $t++) {
                $cand = (random_int(0, 99) < 45 ? $city : '') . pick(GEN_TOWNS) . $kind['tail'];
                if (!isset($usedNames[$cand])) {
                    $name = $cand;
                }
            }
            if (!$name) {
                $name = $city . GEN_TOWNS[$i % count(GEN_TOWNS)] . $kind['tail'] . '第' . ($i + 1) . '棟';
            }
            $usedNames[$name] = true;
            do {
                $code = (string)random_int(10000, 99999);
            } while (isset($usedCodes[$code]));
            $usedCodes[$code] = true;
            do {
                $cust = (string)random_int(10000000, 99999999);
            } while (isset($usedCust[$cust]));
            $usedCust[$cust] = true;
            $custNo = substr($cust, 0, 4) . '-' . substr($cust, 4);
            [$lat, $lng] = coord_for($area, $code);
            $zones = [];
            foreach (array_slice(ZONE_SETS[$kind['zs']], 0, (int)($kind['zn'] ?? 6)) as $zi => $zn) {
                $zones[] = ['name' => $zn, 'sensor' => SENSOR_KIND[$zi % count(SENSOR_KIND)]];
            }
            $addr = $city . pick(GEN_TOWNS) . random_int(1, 20) . '-' . random_int(1, 30) . '-' . random_int(1, 20);
            // 警戒開始は勤務開始起点ではなく、物件の退勤・閉店時刻（実時刻）に紐づける
            // （ブルーの指示）。10%は24h常時一部警戒。それ以外は終了時刻を17:00–23:59から
            // 物件ごとに引き、勤務開始時点でその時刻を過ぎている（または朝の解除前）物件は
            // 警戒済み、まだの物件は終了時刻に警戒開始する。arm_at は終了時刻から導出した
            // 勤務開始起点のゲーム分で、進行判定は従来どおり arm_at で行う
            if (random_int(1, 100) <= 10) {
                $armAt = -1;
                $armClock = null;
                $armLag = 0;
                $armNext = null;
                $srInit = 'part';
            } else {
                $armClock = random_int(17 * 60, 23 * 60 + 59);
                $startTod = (int)date('H') * 60 + (int)date('i');
                $srInit = ($startTod >= $armClock || $startTod < 420) ? 'armed' : 'off';
                // 日次サイクル（ブルーの決定）: 次回警戒開始の絶対時刻を持つ。
                // 終了時刻は毎日同じで、遅れは日ごとに引き直す（25%で10〜120分）。
                // 朝に解除された物件も、その日の終了時刻に再び警戒開始する
                $armLag = random_int(1, 100) <= 25 ? random_int(10, 120) : 0;
                $todayClose = strtotime(date('Y-m-d')) + $armClock * 60;
                $baseClose = $todayClose <= time() ? $todayClose + 86400 : $todayClose;
                // セットミス（5%）: その日のセット自体を忘れ、警戒開始は翌日の終了時刻へ
                $armNext = $baseClose + (random_int(1, 100) <= 5 ? 86400 : 0) + $armLag * 60;
                $armAt = $srInit === 'armed' ? 0 : max(0, (int)(($armNext - time()) / 60));
            }
            $insP->execute([
                $shiftId, $stationByArea[$area], $code, $custNo, $name, $area, $addr,
                $kind['tail'], !empty($kind['center']) ? 1 : 0,
                'S' . random_int(600000, 699999), $lat, $lng, json_encode($zones, JSON_UNESCAPED_UNICODE),
                // 鍵の有無は物件ごとに分ける（ブルーの指示）。物件コードから決定的に決め、約4分の1を鍵なしとする
                (abs(crc32($code)) % 4 === 0) ? 0 : 1,
                $armAt, $srInit, $armClock, $armLag, $armNext, $srInit === 'part' ? null : $baseClose,
                // 施解錠契約はセンサー数（ゾーン数）の少ない物件に付ける（ブルーの決定）
                count($zones) <= 3 ? 1 : 0,
            ]);
            $propCountByArea[$area] = ($propCountByArea[$area] ?? 0) + 1;
        }

        // 隊員: 待機所ごとに最低2名、物件の多いエリアは2〜3名（常勤隊員=NPC）。
        // 最低2名はブルーの指示（2026-12-24）: 1名だけの待機所では、その隊が
        // 出払うと管内が空になり、遠方からの応援指令（宮古の悲劇）を招くため
        $insU = $pdo->prepare('INSERT INTO units (shift_id, station_id, label, slot, kind, status, to_lat, to_lng) VALUES (?, ?, ?, ?, \'npc\', \'standby\', ?, ?)');
        foreach ($stationByArea as $area => $stationId) {
            $n = $propCountByArea[$area] ?? 0;
            $cnt = $n <= 6 ? 2 : random_int(2, 3);
            $city = city_of($area);
            for ($slot = 1; $slot <= $cnt; $slot++) {
                $insU->execute([$shiftId, $stationId, $city . $slot, $slot, AREA_COORDS[$area][0], AREA_COORDS[$area][1]]);
            }
        }
        $pdo->commit();
        return $shiftId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* レコードの保存期間は最大1年間（全体共通。ブルーの指示）。
   終了から1年を超えた勤務のレコードは、子レコードごと削除する。
   実施中の勤務は対象にしない。tick から1日に1回だけ呼ばれる */
function purge_old_records(PDO $pdo, int $now): void
{
    $cutoff = $now - 365 * 86400;
    $stmt = $pdo->prepare("SELECT id FROM shifts WHERE status = 'ended' AND ended_at IS NOT NULL AND ended_at < ?");
    $stmt->execute([$cutoff]);
    $tables = ['signals', 'console_calls', 'key_loans', 'term_messages', 'routes', 'cases', 'units', 'properties'];
    foreach ($stmt->fetchAll() as $row) {
        $sid = (int)$row['id'];
        foreach ($tables as $t) {
            $pdo->prepare("DELETE FROM {$t} WHERE shift_id = ?")->execute([$sid]);
        }
        $pdo->prepare('DELETE FROM shifts WHERE id = ?')->execute([$sid]);
    }
}

function end_shift(PDO $pdo): void
{
    $shift = active_shift($pdo);
    if (!$shift) {
        return;
    }
    $pdo->prepare("UPDATE shifts SET status = 'ended', ended_at = ? WHERE id = ?")->execute([time(), $shift['id']]);
    $pdo->prepare("UPDATE units SET status = 'offduty', case_id = NULL WHERE shift_id = ?")->execute([$shift['id']]);
    // 勤務終了と同時にログイン情報（users）は全て抹消する（ブルーの提案）。
    // 次の勤務では管制・端末とも登録からやり直す。セッションが残っていても
    // users の行が無いため current_user() が null を返し、ログイン画面へ戻る
    $pdo->exec('DELETE FROM users');
}

/* ---------- 発報生成 ---------- */

function create_alarm(PDO $pdo, array $shift): ?array
{
    // 未処理案件のない物件から選ぶ（乱数関数はドライバで切り替える）。
    // 発報するのは警戒中・一部警戒の物件だけ（正本と同じ。解除中の物件は発報しない）
    $randFn = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'RAND()' : 'RANDOM()';
    $stmt = $pdo->prepare('SELECT p.* FROM properties p WHERE p.shift_id = ? AND p.sr IN (\'armed\', \'part\') AND NOT EXISTS '
        . '(SELECT 1 FROM cases c WHERE c.property_id = p.id AND c.state != \'closed\' AND c.type != \'set\') ORDER BY ' . $randFn . ' LIMIT 1');
    $stmt->execute([$shift['id']]);
    $prop = $stmt->fetch();
    if (!$prop) {
        return null;
    }

    // 種別をウェイト抽選
    $total = array_sum(array_column(SIG_TYPES, 'w'));
    $r = random_int(1, $total);
    $type = 'intrusion';
    foreach (SIG_TYPES as $k => $v) {
        $r -= $v['w'];
        if ($r <= 0) {
            $type = $k;
            break;
        }
    }
    $zones = json_decode($prop['zones_json'], true) ?: [];
    $zoneIdx = $zones ? random_int(0, count($zones) - 1) : 0;
    $detail = pick(DETAIL_TEXTS[$type] ?? ['']);
    $now = time();

    // 事前連絡（設備異常の一部）: 時間帯が発報を含む形で作る
    $notice = null;
    $covers = 0;
    if ($type === 'facility' && random_int(1, 100) <= 30) {
        $t = FACILITY_NOTICES[$detail] ?? FACILITY_NOTICE_DEFAULT;
        $start = $now - random_int(10, 60) * 60;
        $end = $start + random_int(90, 240) * 60;
        $notice = ['title' => $t['title'], 'from' => $t['from'], 'body' => $t['body'],
                   'window' => date('H:i', $start) . '–' . date('H:i', $end)];
        $covers = ($now >= $start && $now <= $end) ? 1 : 0;
    }
    // 誤操作発報はランダム発報には混ぜない（正本の確定仕様）。誤操作は警戒開始・
    // 解除の操作が起きた物件でだけ、操作のたびに確率判定して発生させる（arm_process）
    $isMisop = 0;
    // 二重警報（1割の案件で、数分後にもう1ゾーンが追加発報する）
    $doubleAt = random_int(1, 100) <= 10 ? $now + scaled_sec(random_int(120, 360), world_speed($pdo)) : null;

    $pdo->beginTransaction();
    try {
        $no = alloc_reception_no($pdo, (int)$shift['id']);
        $ins = $pdo->prepare('INSERT INTO cases (shift_id, reception_no, property_id, type, type_label, detail, zone_name, zone_idx, '
            . 'is_misop, prior_notice_json, notice_covers, double_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([
            $shift['id'], $no, $prop['id'], $type, SIG_TYPES[$type]['label'], $detail,
            $zones[$zoneIdx]['name'] ?? '', $zoneIdx, $isMisop,
            $notice ? json_encode($notice, JSON_UNESCAPED_UNICODE) : null, $covers, $doubleAt, $now,
        ]);
        $caseId = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $case = get_case($pdo, $caseId);
    add_signal($pdo, $case, '', '発報 ― ' . $case['type_label'] . '（' . $case['zone_name'] . '）');
    if ($notice) {
        add_signal($pdo, $case, '', '事前連絡あり ― ' . $notice['title'] . '（' . $notice['window'] . '）');
    }
    return $case;
}

/* ---------- 警戒開始・解除（正本 minuteEvents のサーバー側移植） ---------- */

/* 特定の物件に案件を作る（誤操作発報・セット忘れ・一時解除後の侵入用）。
   ランダム発報（create_alarm）とは別経路で、種別と誤操作フラグを指定する */
function create_case_for_property(PDO $pdo, array $shift, array $prop, string $type, int $isMisop, string $detailOverride = ''): ?array
{
    $zones = json_decode($prop['zones_json'], true) ?: [];
    $zoneIdx = $zones ? random_int(0, count($zones) - 1) : 0;
    $detail = $detailOverride !== '' ? $detailOverride : pick(DETAIL_TEXTS[$type] ?? ['']);
    $now = time();
    $label = $type === 'set' ? '未セット' : (SIG_TYPES[$type]['label'] ?? $type);
    $pdo->beginTransaction();
    try {
        $no = alloc_reception_no($pdo, (int)$shift['id']);
        $ins = $pdo->prepare('INSERT INTO cases (shift_id, reception_no, property_id, type, type_label, detail, zone_name, zone_idx, '
            . 'is_misop, prior_notice_json, notice_covers, double_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 0, NULL, ?)');
        $ins->execute([
            $shift['id'], $no, $prop['id'], $type, $label, $detail,
            $type === 'set' ? '' : ($zones[$zoneIdx]['name'] ?? ''), $type === 'set' ? 0 : $zoneIdx, $isMisop, $now,
        ]);
        $caseId = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $case = get_case($pdo, $caseId);
    if ($case) {
        add_signal($pdo, $case, '', '発報 ― ' . $case['type_label'] . ($case['zone_name'] ? '（' . $case['zone_name'] . '）' : ''));
    }
    return $case;
}

/* 警戒開始・解除の操作に伴う発報（誤操作／一時解除後の侵入）の予定を積む。
   予定は world_meta の op_alarms に保持し、arm_process が時刻で消化する */
function schedule_op_alarm(PDO $pdo, int $propertyId, int $isMisop, int $at): void
{
    $ops = json_decode((string)(meta_get($pdo, 'op_alarms', '[]') ?? '[]'), true) ?: [];
    $ops[] = ['at' => $at, 'property_id' => $propertyId, 'misop' => $isMisop];
    meta_set($pdo, 'op_alarms', json_encode($ops, JSON_UNESCAPED_UNICODE));
}

/* 警戒開始・解除の進行。時刻は勤務開始からのゲーム分（実経過×速度）で判定する。
   正本は分単位で判定するため、確率ものは前回処理からの経過ゲーム分で換算する */
function arm_process(PDO $pdo, array $shift, int $now): void
{
    $spd = world_speed($pdo);
    $m = (int)floor(($now - (int)$shift['started_at']) * $spd / 60);
    if ($m < 0) {
        $m = 0;
    }
    $lastKey = 'arm_last_m_' . (int)$shift['id'];
    $lastM = (int)(meta_get($pdo, $lastKey, '0') ?? '0');
    $dm = max(0, $m - $lastM);
    meta_set($pdo, $lastKey, (string)$m);
    $randFn = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'RAND()' : 'RANDOM()';
    $roll = static function (float $perMinute) use ($dm): bool {
        if ($dm <= 0) {
            return false;
        }
        $chance = 1.0 - pow(1.0 - $perMinute, $dm);
        return random_int(1, 1000000) <= (int)round($chance * 1000000);
    };

    // 操作に伴う発報の予定を消化する（対応中の案件がある物件には重ねない）
    $ops = json_decode((string)(meta_get($pdo, 'op_alarms', '[]') ?? '[]'), true) ?: [];
    if ($ops) {
        $remain = [];
        foreach ($ops as $op) {
            if ($now < (int)($op['at'] ?? 0)) {
                $remain[] = $op;
                continue;
            }
            $pStmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
            $pStmt->execute([(int)$op['property_id']]);
            $prop = $pStmt->fetch();
            if (!$prop) {
                continue;
            }
            // 操作に伴う発報は警戒状態を問わない（朝の解除直後の誤操作など。
            // ランダム発報の「警戒中・一部警戒だけ」という制限とは別）
            $openStmt = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE property_id = ? AND state != 'closed' AND type != 'set'");
            $openStmt->execute([$prop['id']]);
            if ((int)$openStmt->fetchColumn() > 0) {
                continue;
            }
            create_case_for_property($pdo, $shift, $prop, 'intrusion', (int)($op['misop'] ?? 0));
        }
        meta_set($pdo, 'op_alarms', json_encode($remain, JSON_UNESCAPED_UNICODE));
    }

    // 日次サイクルの初期化（移行前の勤務の物件は arm_next が無いので、ここで補う）
    $stmt = $pdo->prepare('SELECT * FROM properties WHERE shift_id = ? AND arm_clock IS NOT NULL AND arm_next IS NULL');
    $stmt->execute([$shift['id']]);
    foreach ($stmt->fetchAll() as $prop) {
        $lag = random_int(1, 100) <= 25 ? random_int(10, 120) : 0;
        $tc = strtotime(date('Y-m-d', $now)) + (int)$prop['arm_clock'] * 60;
        $base = $tc <= $now ? $tc + 86400 : $tc;
        $next = $base + (random_int(1, 100) <= 5 ? 86400 : 0) + $lag * 60;
        $pdo->prepare('UPDATE properties SET arm_next = ?, arm_lag = ?, arm_close = ? WHERE id = ?')
            ->execute([$next, $lag, $base, $prop['id']]);
    }

    // 警戒開始（次回警戒開始の絶対時刻 arm_next を過ぎた解除中の物件）。
    // 朝に解除された物件も、その日の終了時刻に再び警戒開始する（日次サイクル）
    $stmt = $pdo->prepare("SELECT * FROM properties WHERE shift_id = ? AND sr = 'off' AND arm_next IS NOT NULL AND arm_next <= ?");
    $stmt->execute([$shift['id'], $now]);
    foreach ($stmt->fetchAll() as $prop) {
        // 警戒開始したら、翌日の終了時刻＋新しい遅れで次回を予約する。
        // セットミス（5%）なら、その日のセットは無く警戒開始はさらに翌日になる。
        // 次回の終了時刻は保留中の終了時刻（arm_close）から日次で進める。
        // arm_next から逆算すると、電話連絡で警戒開始を早めた物件では
        // arm_next 自体が早めた時刻に置き換わっており、終了時刻がずれてしまう
        if (!empty($prop['arm_close'])) {
            $nextClose = (int)$prop['arm_close'];
            while ($nextClose <= $now) {
                $nextClose += 86400;
            }
        } else {
            $nextClose = (int)$prop['arm_next'] - (int)($prop['arm_lag'] ?? 0) * 60 + 86400;
        }
        $newLag = random_int(1, 100) <= 25 ? random_int(10, 120) : 0;
        $next = $nextClose + (random_int(1, 100) <= 5 ? 86400 : 0) + $newLag * 60;
        $pdo->prepare("UPDATE properties SET sr = 'armed', night_disarm = 0, arm_next = ?, arm_lag = ?, arm_close = ? WHERE id = ?")
            ->execute([$next, $newLag, $nextClose, $prop['id']]);
        // セット忘れ案件があれば自動解消する（正本と同じ）
        $sStmt = $pdo->prepare("SELECT * FROM cases WHERE property_id = ? AND type = 'set' AND state != 'closed' ORDER BY id LIMIT 1");
        $sStmt->execute([$prop['id']]);
        $setCase = $sStmt->fetch();
        if ($setCase) {
            $pdo->prepare("UPDATE cases SET state = 'closed', closed_at = ?, record_result = '警戒開始を確認' WHERE id = ?")
                ->execute([$now, $setCase['id']]);
            $full = get_case($pdo, (int)$setCase['id']);
            if ($full) {
                add_signal($pdo, $full, (string)($full['owner_name'] ?? ''), 'セット忘れ自動解消 ― 警戒開始を確認');
            }
        }
        // 退勤時のセット操作に伴う誤操作（操作のたびに20%。正本 MISOP_PROB）
        if (random_int(1, 100) <= 20) {
            schedule_op_alarm($pdo, (int)$prop['id'], 1, $now + scaled_sec(random_int(20, 50), $spd));
        }
    }

    // 未セット判定（物件ごと・日ごと。ブルーの提案）: その日の終了時刻
    // （arm_next から遅れを引いた時刻）から一定時間（30分）経っても警戒開始して
    // いなければ、未セット案件を立てる。警戒開始されれば自動で解消する
    $stmt = $pdo->prepare("SELECT * FROM properties WHERE shift_id = ? AND sr = 'off' AND arm_next IS NOT NULL AND arm_close IS NOT NULL");
    $stmt->execute([$shift['id']]);
    foreach ($stmt->fetchAll() as $prop) {
        // 基準は保留中の終了時刻（arm_close）。セットミスで翌日に回った物件は
        // 一晩中ずっと未セットの判定内に入る
        if ($now < (int)$prop['arm_close'] + 1800 || $now >= (int)$prop['arm_next']) {
            continue;
        }
        $chk = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE property_id = ? AND type = 'set' AND state != 'closed'");
        $chk->execute([$prop['id']]);
        if ((int)$chk->fetchColumn() === 0) {
            create_case_for_property($pdo, $shift, $prop, 'set', 0, date('H:i', $now) . '時点 未セット');
        }
    }

    // 朝の解除（通常モードは実時刻 7:00–9:30、訓練モードは開始から420分以降。正本の近似）
    $morning = false;
    if (($shift['mode'] ?? 'normal') === 'training') {
        $morning = $m >= 420;
    } else {
        $hm = (int)date('H', $now) * 60 + (int)date('i', $now);
        $morning = $hm >= 420 && $hm < 570;
    }
    if ($morning && $roll(0.10)) {
        $stmt = $pdo->prepare("SELECT * FROM properties WHERE shift_id = ? AND sr = 'armed' ORDER BY {$randFn} LIMIT 1");
        $stmt->execute([$shift['id']]);
        $prop = $stmt->fetch();
        if ($prop) {
            if (random_int(1, 100) <= 15) {
                // 解除ミス（ブルーの追加）: 解除し忘れて警戒がかかったままになり、
                // 中にいる人の動きで少し遅れて侵入警報が上がる（誤操作として判明する）
                schedule_op_alarm($pdo, (int)$prop['id'], 1, $now + scaled_sec(random_int(300, 1800), $spd));
            } else {
                // 朝に解除されても、その日の終了時刻に再び警戒開始する（日次サイクル）
                $pdo->prepare("UPDATE properties SET sr = 'off' WHERE id = ?")->execute([$prop['id']]);
                // 出勤時の解除操作に伴う誤操作（警戒開始と同じ20%）
                if (random_int(1, 100) <= 20) {
                    schedule_op_alarm($pdo, (int)$prop['id'], 1, $now + scaled_sec(random_int(20, 50), $spd));
                }
            }
        }
    }

    // 深夜の一時解除（開始30分後から 1.2%/分。警戒状態は変えず、物件に印だけ付ける）
    if ($m > 30 && $roll(0.012)) {
        $stmt = $pdo->prepare("SELECT * FROM properties WHERE shift_id = ? AND sr = 'armed' AND night_disarm = 0 ORDER BY {$randFn} LIMIT 1");
        $stmt->execute([$shift['id']]);
        $prop = $stmt->fetch();
        if ($prop) {
            $pdo->prepare('UPDATE properties SET night_disarm = 1 WHERE id = ?')->execute([$prop['id']]);
            if (random_int(1, 100) <= 35) {
                schedule_op_alarm($pdo, (int)$prop['id'], 0, $now + scaled_sec(random_int(20, 50), $spd));
            }
        }
    }
}

/* ---------- 地震連動（正本 admin.html「地震情報」の節のサーバー側移植） ----------
   正本ではブラウザが P2P地震情報API を5分ごとに取得し、表示と連動を行っていた。
   PHP版では世界の進行がサーバー側にあるため、取得もサーバー側（tick）で行う。
   震度1以上・震源座標が判明している新しい地震について、発生から1時間以内なら
   「波」を開始する。波の継続中は、震源周辺の物件で地震に伴う種別（停電・機器故障・
   設備異常・火災・侵入）の発報が追加で起きる。範囲・件数・継続時間は震度ごとの
   段階表による。この連動は画面には表示しない（正本と同じ）。
   波と既読の地震ID・最終取得時刻は world_meta に保持する（波は qw_<地震ID> の行） */

function quake_tier(int $scale): ?array
{
    // [最大震度コード, 影響半径km, 追加発報の上限件数, 継続時間（ゲーム内分）]（正本 quakeTier と同一）
    $table = [
        [70, 420, 20, 180], [60, 340, 16, 150], [55, 280, 13, 120], [50, 220, 10, 90],
        [45, 170, 7, 60], [40, 120, 5, 45], [30, 80, 3, 30], [20, 50, 2, 20], [10, 30, 1, 10],
    ];
    foreach ($table as $row) {
        if ($scale >= $row[0]) {
            return ['radius' => $row[1], 'count' => $row[2], 'durationMin' => $row[3]];
        }
    }
    return null;
}

function quake_fetch_and_update(PDO $pdo, int $now): void
{
    $last = (int)(meta_get($pdo, 'quake_last_fetch', '0') ?? 0);
    if ($now - $last < 300) { // 取得は5分に1回まで（正本と同じ間隔）
        return;
    }
    meta_set($pdo, 'quake_last_fetch', (string)$now);
    $ctx = stream_context_create([
        'http' => ['timeout' => 5, 'header' => "User-Agent: SECURITY24-PHP\r\n"],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $raw = @file_get_contents('https://api.p2pquake.net/v2/history?codes=551&limit=10', false, $ctx);
    if ($raw === false) {
        return; // 接続できない場合は連動も起きないだけ（正本と同じ）
    }
    $list = json_decode($raw, true);
    if (!is_array($list) || !$list) {
        return;
    }
    $infos = [];
    foreach ($list as $it) {
        if (!is_array($it) || empty($it['id'])) {
            continue;
        }
        $eq = $it['earthquake'] ?? [];
        $hypo = is_array($eq) ? ($eq['hypocenter'] ?? []) : [];
        // 震源座標は妥当な範囲の数値だけを採用する（正本 quakeInfoFromItem と同じ）
        $lat = (isset($hypo['latitude']) && is_numeric($hypo['latitude']) && $hypo['latitude'] >= -90 && $hypo['latitude'] <= 90) ? (float)$hypo['latitude'] : null;
        $lng = (isset($hypo['longitude']) && is_numeric($hypo['longitude']) && $hypo['longitude'] >= -180 && $hypo['longitude'] <= 180) ? (float)$hypo['longitude'] : null;
        $timeStr = (string)($eq['time'] ?? $it['time'] ?? '');
        $timeMs = null;
        if ($timeStr !== '') {
            $ts = strtotime(str_replace('/', '-', $timeStr));
            if ($ts !== false) {
                $timeMs = $ts * 1000;
            }
        }
        $infos[] = ['id' => (string)$it['id'], 'maxScale' => (int)($eq['maxScale'] ?? 0),
                    'lat' => $lat, 'lng' => $lng, 'timeMs' => $timeMs];
    }
    if (!$infos) {
        return;
    }
    $seenRaw = meta_get($pdo, 'quake_seen');
    $first = $seenRaw === null; // 初回取得時は最新の1件だけを対象にし、残りは既読にする（正本と同じ）
    $seen = $first ? [] : (json_decode((string)$seenRaw, true) ?: []);
    foreach ($infos as $i => $q) {
        if (in_array($q['id'], $seen, true)) {
            continue;
        }
        $seen[] = $q['id'];
        if (!$first || $i === 0) {
            quake_maybe_trigger($pdo, $q, $now);
        }
    }
    meta_set($pdo, 'quake_seen', json_encode(array_slice($seen, -8)));
}

function quake_maybe_trigger(PDO $pdo, array $info, int $now): void
{
    if ($info['maxScale'] < 10 || $info['lat'] === null || $info['lng'] === null) {
        return;
    }
    $tier = quake_tier($info['maxScale']);
    if (!$tier) {
        return;
    }
    if ($info['timeMs'] !== null) {
        if ($now * 1000 - $info['timeMs'] > 60 * 60000) {
            return; // 発生から1時間を超えた地震は対象にしない
        }
        if ($info['timeMs'] - $now * 1000 > 10 * 60000) {
            return; // 未来時刻の異常値も対象にしない
        }
    }
    $spd = world_speed($pdo);
    $wave = [
        'lat' => $info['lat'], 'lng' => $info['lng'], 'scale' => $info['maxScale'],
        'radius' => $tier['radius'], 'total' => $tier['count'], 'remaining' => $tier['count'],
        'dur' => $tier['durationMin'],
        'expires' => $now + scaled_sec($tier['durationMin'] * 60, $spd),
        'next' => $now + scaled_sec(random_int(30, 120), $spd),
    ];
    meta_set($pdo, 'qw_' . preg_replace('/[^A-Za-z0-9_]/', '_', $info['id']), json_encode($wave));
}

function quake_process_waves(PDO $pdo, array $shift, int $now): void
{
    $spd = world_speed($pdo);
    $stmt = $pdo->query("SELECT k, v FROM world_meta WHERE k LIKE 'qw\\_%'");
    foreach ($stmt->fetchAll() as $row) {
        $w = json_decode((string)$row['v'], true);
        if (!is_array($w) || (int)($w['remaining'] ?? 0) <= 0 || $now >= (int)($w['expires'] ?? 0)) {
            $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute([$row['k']]);
            continue;
        }
        if ($now < (int)($w['next'] ?? 0)) {
            continue;
        }
        if (spawn_quake_alarm($pdo, $shift, $w)) {
            $w['remaining'] = (int)$w['remaining'] - 1;
            // 発生間隔は「継続時間 ÷ 上限件数」を目安にばらつかせる（正本 processQuakeWaves と同じ）
            $spacingGameSec = max(60, (int)round(((int)$w['dur'] * 60) / max(1, (int)$w['total'])));
            $w['next'] = $now + scaled_sec((int)round($spacingGameSec * (0.6 + mt_rand(0, 800) / 1000.0)), $spd);
            if ($w['remaining'] <= 0) {
                $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute([$row['k']]);
            } else {
                meta_set($pdo, (string)$row['k'], json_encode($w));
            }
        } else {
            // 対象物件が無い・混み合っている場合は1ゲーム分後に再試行する
            $w['next'] = $now + scaled_sec(60, $spd);
            meta_set($pdo, (string)$row['k'], json_encode($w));
        }
    }
}

/* 波から追加発報を1件発生させる。対象は影響半径内・未処理案件のない物件で、
   震源に近い物件ほど選ばれやすくする。種別は地震に伴って起こりうるものに限る
   （停電・機器故障・設備異常・火災・侵入。セット忘れと非常通報は対象にしない） */
function spawn_quake_alarm(PDO $pdo, array $shift, array $w): bool
{
    // 未対応の発報が溜まっている場合は追加しない（正本の activeOwn 上限の考え方）
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE shift_id = ? AND state = 'new'");
    $stmt->execute([$shift['id']]);
    if ((int)$stmt->fetchColumn() >= 8) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT p.* FROM properties p WHERE p.shift_id = ? AND p.sr IN (\'armed\', \'part\') AND NOT EXISTS '
        . '(SELECT 1 FROM cases c WHERE c.property_id = p.id AND c.state != \'closed\' AND c.type != \'set\')');
    $stmt->execute([$shift['id']]);
    $pool = [];
    foreach ($stmt->fetchAll() as $p) {
        $d = haversine_km((float)$p['lat'], (float)$p['lng'], (float)$w['lat'], (float)$w['lng']);
        if ($d <= (float)$w['radius']) {
            $pool[] = ['p' => $p, 'd' => $d];
        }
    }
    if (!$pool) {
        return false;
    }
    $totalW = 0.0;
    $weights = [];
    foreach ($pool as $e) {
        $x = 1 / (1 + $e['d'] / 60);
        $weights[] = $x;
        $totalW += $x;
    }
    $r = mt_rand(0, 1000000) / 1000000.0 * $totalW;
    $idx = 0;
    while ($idx < count($pool) - 1 && $r > $weights[$idx]) {
        $r -= $weights[$idx];
        $idx++;
    }
    $prop = $pool[$idx]['p'];
    $roll = random_int(1, 100);
    $type = $roll <= 30 ? 'power' : ($roll <= 55 ? 'trouble' : ($roll <= 80 ? 'facility' : ($roll <= 90 ? 'fire' : 'intrusion')));
    create_quake_case($pdo, $shift, $prop, $type);
    return true;
}

/* 地震起因の発報を1件作る（create_alarm と同じ作りで、種別と事前連絡の確率だけ地震用にする） */
function create_quake_case(PDO $pdo, array $shift, array $prop, string $type): void
{
    $zones = json_decode($prop['zones_json'], true) ?: [];
    $zoneIdx = $zones ? random_int(0, count($zones) - 1) : 0;
    // 停電信号はゾーンに紐付けない（正本は zoneIdx=-1）
    $zoneName = $type === 'power' ? '' : ($zones[$zoneIdx]['name'] ?? '');
    $detail = pick(DETAIL_TEXTS[$type] ?? ['']);
    $now = time();
    // 地震起因の設備異常に事前連絡が付くことは基本的にない（正本: 10%）
    $notice = null;
    $covers = 0;
    if ($type === 'facility' && random_int(1, 100) <= 10) {
        $t = FACILITY_NOTICES[$detail] ?? FACILITY_NOTICE_DEFAULT;
        $start = $now - random_int(10, 60) * 60;
        $end = $start + random_int(90, 240) * 60;
        $notice = ['title' => $t['title'], 'from' => $t['from'], 'body' => $t['body'],
                   'window' => date('H:i', $start) . '–' . date('H:i', $end)];
        $covers = ($now >= $start && $now <= $end) ? 1 : 0;
    }
    $pdo->beginTransaction();
    try {
        $no = alloc_reception_no($pdo, (int)$shift['id']);
        $ins = $pdo->prepare('INSERT INTO cases (shift_id, reception_no, property_id, type, type_label, detail, zone_name, zone_idx, '
            . 'is_misop, prior_notice_json, notice_covers, double_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([
            $shift['id'], $no, $prop['id'], $type, SIG_TYPES[$type]['label'], $detail,
            $zoneName, $zoneIdx, 0,
            $notice ? json_encode($notice, JSON_UNESCAPED_UNICODE) : null, $covers, null, $now,
        ]);
        $caseId = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $case = get_case($pdo, $caseId);
    add_signal($pdo, $case, '', '発報 ― ' . $case['type_label'] . ($zoneName !== '' ? '（' . $zoneName . '）' : ''));
    if ($notice) {
        add_signal($pdo, $case, '', '事前連絡あり ― ' . $notice['title'] . '（' . $notice['window'] . '）');
    }
}

/* 受付番号の採番: 勤務行のカウンタを1文で原子的に進めて割り当てる。
   呼び出し側が持っている勤務行の写し（next_reception_no）から読むと、
   1回の世界進行で複数の案件を作ったときに同じ番号が重複してしまうため、
   必ずこの関数で採番すること（LAST_INSERT_ID の式で採番と取得を分離しない） */
function alloc_reception_no(PDO $pdo, int $shiftId): int
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->prepare('UPDATE shifts SET next_reception_no = LAST_INSERT_ID(next_reception_no + 1) WHERE id = ?')
            ->execute([$shiftId]);
        return (int)$pdo->lastInsertId() - 1;
    }
    $pdo->prepare('UPDATE shifts SET next_reception_no = next_reception_no + 1 WHERE id = ?')->execute([$shiftId]);
    $stmt = $pdo->prepare('SELECT next_reception_no FROM shifts WHERE id = ?');
    $stmt->execute([$shiftId]);
    return (int)$stmt->fetchColumn() - 1;
}

/* ---------- メタ情報（遅延tickの最終実行時刻など） ---------- */

function meta_get(PDO $pdo, string $key, ?string $default = null): ?string
{
    $stmt = $pdo->prepare('SELECT v FROM world_meta WHERE k = ?');
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function meta_set(PDO $pdo, string $key, string $value): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        // テスト用SQLiteでの互換（本番は MySQL 前提）
        $pdo->prepare('INSERT INTO world_meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')
            ->execute([$key, $value]);
        return;
    }
    // VALUES(v) 記法は MySQL 8.0.20 以降非推奨（将来削除）のため、値を束縛して渡す
    $pdo->prepare('INSERT INTO world_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = ?')
        ->execute([$key, $value, $value]);
}

/* ---------- 世界の速度・一時停止（訓練モード等） ---------- */

// 世界の進行速度（1/2/4/8倍）。world_meta に保持し、管制コンソールから変更する。
function world_speed(PDO $pdo): int
{
    $s = (int)(meta_get($pdo, 'world_speed', '1') ?? 1);
    return in_array($s, [1, 2, 4, 8], true) ? $s : 1;
}

// 一時停止中か（停止中は advance_world が時刻だけ進めて何も進行させない）
function world_paused(PDO $pdo): bool
{
    return meta_get($pdo, 'world_paused', '0') === '1';
}

// 基準秒数を速度で割った実効秒数（最小5秒）
function scaled_sec(int $sec, int $spd): int
{
    return max(5, (int)round($sec / max(1, $spd)));
}

// 警備鍵の識別子（レガシー版と同じ K-XXXX 形式。物件コードから決定的に作る）。
// 鍵の有無は物件ごと（ブルーの指示）: 鍵のない物件は空文字を返す
function key_label_for(array $prop): string
{
    if (isset($prop['has_key']) && (int)$prop['has_key'] === 0) {
        return '';
    }
    return 'K-' . substr((string)$prop['code'], -4);
}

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
       出納も出発も進まない。確認済みの案件（予防派遣など）はその場で出納へ進む */
    $pdo->prepare("UPDATE units SET status = 'keyout', case_id = ?, from_lat = ?, from_lng = ?, to_lat = ?, to_lng = ?, move_start = ?, move_eta = ?, route_json = ?, route_kind = ? WHERE id = ?")
        ->execute([$case['id'], $fromLat, $fromLng, $case['prop_lat'], $case['prop_lng'], $now, $eta, $routeJson, $routeKind, $unit['id']]);
    $pdo->prepare("UPDATE cases SET state = 'dispatched', unit_id = ?, dispatched_at = ? WHERE id = ?")
        ->execute([$unit['id'], $now, $case['id']]);
    add_signal($pdo, $case, $actor, '出動指令 ― ' . $unit['label']);
    if (!empty($case['msg_viewed'])) {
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
    $propStmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
    $propStmt->execute([$case['property_id']]);
    $prop = $propStmt->fetch();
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
    // 交通事故の判定は出動のたびに独立に行う（正本 scheduleAccident）
    $eta = (int)($unit['move_eta'] ?? 0);
    $accidentAt = null;
    if ($eta > 0 && random_int(1, 100) <= 3) { // 正本 ACCIDENT_PROB = 0.03
        $offset = max(24, (int)round($eta * (0.3 + mt_rand(0, 4000) / 10000.0)));
        if ($offset < $eta - 18) {
            $accidentAt = $departAt + $offset;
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
            $stmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
            $stmt->execute([$u['id']]);
            $u2 = $stmt->fetch();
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
    $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
    $stmt->execute([(int)$case['property_id']]);
    $prop = $stmt->fetch();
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
        $rep = !empty($case['report_json']) ? (json_decode($case['report_json'], true) ?: []) : [];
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
    $rep = !empty($case['report_json']) ? (json_decode($case['report_json'], true) ?: []) : [];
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
    $draft = !empty($case['report_json']) ? (json_decode($case['report_json'], true) ?: []) : [];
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
    }
    if ($call === '119' && !(int)$case['called119']) {
        $pdo->prepare("UPDATE cases SET called119 = 1, called119_by = ? WHERE id = ?")->execute([$unit['label'] . '（現場から）', $case['id']]);
        add_signal($pdo, $case, $unit['label'], '119番通報 ― ' . $unit['label'] . '（現場から）');
    }
    // 報告送信後の入電は必須（ブルーの指示）。報告そのものはシステム通知が原則で、
    // 電話は確認依頼のみ。概要を言うかどうかは隊員の気分次第（push_officer_call 側で抽選）
    $fresh = get_case($pdo, (int)$case['id']);
    if ($fresh) {
        push_officer_call($pdo, $fresh, $unit, 'report');
    }
}

/* ---------- 世界の進行（経過時間ベース） ----------
   cron（2分間隔）からも API リクエスト時（遅延tick）からも同じ関数を使う。
   進行はすべて「前回実行からの経過秒数」と絶対時刻で計算するため、
   実行間隔が変わっても破綻しない。$force=false のときは15秒未満の再実行を抑止する。 */

function advance_world(PDO $pdo, bool $force = false): void
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $locked = false;
    if ($driver === 'mysql') {
        $lockStmt = $pdo->query("SELECT GET_LOCK('s24_advance', 0)");
        $got = $lockStmt->fetchColumn();
        $lockStmt->closeCursor();
        if ($got === null || $got === false) {
            app_log('advance_world: GET_LOCK がエラーを返しました');
            return;
        }
        if (!$got) {
            return; // 他のリクエストが進行中
        }
        $locked = true;
    }
    try {
        $now = time();
        // world_meta が無い旧環境向けの安全策（通常はスキーマに含まれる）
        $pdo->exec('CREATE TABLE IF NOT EXISTS world_meta (k VARCHAR(64) NOT NULL, v VARCHAR(255) NOT NULL, PRIMARY KEY (k))');
        $lastRaw = meta_get($pdo, 'last_advance_at');
        if ($lastRaw === null) {
            // 初回は時計を初期化するだけ（dt=0）。行が無いまま現在時刻を既定値にすると
            // スロットルに引っかかり続けて時計が始まらないため、必ずここで作る。
            meta_set($pdo, 'last_advance_at', (string)$now);
            return;
        }
        $last = (int)$lastRaw;
        if (!$force && $now - $last < 15) {
            return;
        }
        $dt = max(0, $now - $last);
        meta_set($pdo, 'last_advance_at', (string)$now);

        $shift = active_shift($pdo);
        if (!$shift) {
            return;
        }
        // 一時停止中は時刻だけ進めて世界を止める（再開時に停止時間が跳ばないように）
        if (world_paused($pdo)) {
            return;
        }
        $spd = world_speed($pdo);
        $cfg = app_config();

        try {
            // 1) 発報生成: 経過時間 × 発生率（/分）× 速度 で期待値を出し、端数は確率で処理
            $rate = (float)($cfg['alarm_rate_per_min'] ?? 0.6);
            $expected = $dt * $spd * $rate / 60.0;
            $n = (int)floor($expected);
            if (random_int(0, 9999) / 10000 < ($expected - $n)) {
                $n++;
            }
            for ($i = 0; $i < $n; $i++) {
                create_alarm($pdo, $shift);
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 1', $e);
        }
        try {
            // 1.5) 地震連動（正本の地震情報の節）: 実データの取得（5分に1回）と波の進行
            quake_fetch_and_update($pdo, $now);
            quake_process_waves($pdo, $shift, $now);
        } catch (Throwable $e) {
            app_log_throwable('advance step 1.5', $e);
        }
        try {
            // 1.6) レコードの保存期間は最大1年間（全体共通）: 1日に1回、古い勤務を掃除する
            $lastPurge = (int)(meta_get($pdo, 'last_purge_at', '0') ?? '0');
            if ($now - $lastPurge >= 86400) {
                meta_set($pdo, 'last_purge_at', (string)$now);
                purge_old_records($pdo, $now);
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 1.6', $e);
        }
        try {
            // 1.7) 警戒開始・解除（正本の armAt 方式）: 警戒開始、セット忘れ、朝の解除、
            //      深夜の一時解除、操作に伴う誤操作発報
            arm_process($pdo, $shift, $now);
        } catch (Throwable $e) {
            app_log_throwable('advance step 1.7', $e);
        }
        try {
            // 2) 電話の進行（接続→通話中→結論の反映の二段階。不通は接続時刻で確定）
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.call_state = 'calling' AND c.call_result_at <= ?");
            $stmt->execute([$shift['id'], $now]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if ($c) {
                    connect_ec_call($pdo, $c);
                }
            }
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.call_state = 'talking' AND c.call_reveal_at IS NOT NULL AND c.call_reveal_at <= ?");
            $stmt->execute([$shift['id'], $now]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if ($c) {
                    reveal_ec_call($pdo, $c);
                }
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 2', $e);
        }
        try {
            // 2.5) 不通後の折り返し入電（予定が来た分だけ発火）
            fire_ec_callbacks($pdo, $shift);
        } catch (Throwable $e) {
            app_log_throwable('advance step 2.5', $e);
        }
        try {
            // 2.6) NPC管制員: 緊急連絡先への電話で誤操作が判明した案件の後処理。
            //      隊員が現着前なら出動を取りやめて誤報として処理完了する。
            //      現着後（arrived 以降）はそのまま完走させる
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.owner_kind = 'npc' AND c.misop_revealed = 1 AND c.record_result IS NULL AND c.state IN ('claimed', 'dispatched')");
            $stmt->execute([$shift['id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if (!$c) {
                    continue;
                }
                $actor = (string)$c['owner_name'];
                if (!empty($c['unit_id'])) {
                    $uid = (int)$c['unit_id'];
                    // 帰投中の隊への転戦予約だった場合は、予約を取り消すだけにする
                    // （隊員は前の案件から帰投中であり、その帰投はそのまま続く）
                    if ((int)(meta_get($pdo, 'chain_' . $uid, '0') ?? '0') === (int)$c['id']) {
                        $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute(['chain_' . $uid]);
                    } else {
                        $uStmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
                        $uStmt->execute([$uid]);
                        $u = $uStmt->fetch();
                        if ($u && in_array($u['status'], ['keyout', 'enroute'], true) && (int)($u['case_id'] ?? 0) === (int)$c['id']) {
                            send_unit_returning($pdo, $c, $actor, '退却 ― ' . $actor);
                        }
                    }
                }
                $pdo->prepare("UPDATE cases SET record_result = '誤報', record_summary = ?, state = 'closed', closed_at = ?, unit_id = NULL WHERE id = ?")
                    ->execute(['緊急連絡先への電話で誤操作が判明したため、出動を取りやめて誤報として処理。', $now, $c['id']]);
                $c = get_case($pdo, (int)$cid);
                add_signal($pdo, $c, $actor, '異常有無：誤報');
                add_signal($pdo, $c, $actor, '処理完了');
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 2.6', $e);
        }
        try {
            // 3) 二重警報の追加発報
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.is_double = 0 AND c.double_at IS NOT NULL AND c.double_at <= ? AND c.state != 'closed'");
            $stmt->execute([$shift['id'], $now]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if (!$c) {
                    continue;
                }
                $zones = json_decode($c['zones_json'], true) ?: [];
                $others = array_filter($zones, fn($z) => $z['name'] !== $c['zone_name']);
                $z2 = $others ? pick(array_values($others)) : null;
                $pdo->prepare('UPDATE cases SET is_double = 1, silenced = 0, double_zone_name = ? WHERE id = ?')
                    ->execute([$z2['name'] ?? $c['zone_name'], $cid]);
                add_signal($pdo, $c, '', '二重警報 ― ' . ($z2['name'] ?? $c['zone_name']) . ' 追加発報');
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 3', $e);
        }
        try {
            // 4) NPC管制員による受信確認（正本の猶予4〜8秒の中間値6秒＝速度で割り戻した
            //    実効秒数 経過後、キャパに空きのある管制員へ）
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.state = 'new' AND c.type != 'patrol' AND c.created_at <= ? ORDER BY c.id");
            $stmt->execute([$shift['id'], $now - scaled_sec(6, $spd)]);
            $newIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if ($newIds) {
                $counts = [];
                // 未セット案件はキャパに数えない（ブルーの指摘 2026-12-24）: 未セットは
                // 警戒開始まで解消せず長時間残るため、数えるとNPC管制員の枠を塞いで
                // 通常の発報を受け付けられなくなる（140件滞留の一因だった）
                $q = $pdo->prepare("SELECT owner_name, COUNT(*) AS n FROM cases WHERE shift_id = ? AND owner_kind = 'npc' AND state != 'closed' AND type != 'set' GROUP BY owner_name");
                $q->execute([$shift['id']]);
                foreach ($q->fetchAll() as $row) {
                    $counts[$row['owner_name']] = (int)$row['n'];
                }
                $rr = (int)(meta_get($pdo, 'claim_rr', '0') ?? 0);
                foreach ($newIds as $cid) {
                    for ($t = 0; $t < count(OTHER_OPS); $t++) {
                        $op = OTHER_OPS[($rr + $t) % count(OTHER_OPS)];
                        $label = $op['name'] . '（' . $op['id'] . '）';
                        if (($counts[$label] ?? 0) < $op['cap']) {
                            $pdo->prepare("UPDATE cases SET state = 'claimed', owner_kind = 'npc', owner_name = ?, claimed_at = ? WHERE id = ? AND state = 'new'")
                                ->execute([$label, $now, $cid]);
                            $c = get_case($pdo, (int)$cid);
                            add_signal($pdo, $c, $label, '受信確認 ― 管制員 ' . $op['name']);
                            // NPC管制員も緊急連絡先へ電話する（ブルーの指示 2026-12-23）。
                            // 事前連絡の時間帯内の案件は電話せず誤報処理する（手順5）。
                            // 指令は電話の結果を待たず並行して進める（正本の原則どおり）。
                            // 電話の進行・折り返しはこの卓の中で完結させる
                            if ((int)($c['notice_covers'] ?? 0) !== 1 && ($c['call_state'] ?? 'none') === 'none') {
                                start_ec_call($pdo, $c, $label);
                            }
                            $counts[$label] = ($counts[$label] ?? 0) + 1;
                            $rr++;
                            break;
                        }
                    }
                }
                meta_set($pdo, 'claim_rr', (string)$rr);
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 4', $e);
        }
        try {
            // 5) NPC管制員の案件への出動指令（物件の待機所→近隣の順に空きNPC隊員）。
            //    未セット案件は原則出動の対象ではないが、緊急連絡先への電話が不通
            //    だった場合と、「退館済みでセットできない」と回答があった場合は
            //    出動してよい（ブルーの指示 2026-12-24）
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.state = 'claimed' AND c.owner_kind = 'npc' AND c.unit_id IS NULL AND (c.type != 'set' OR (c.call_state = 'done' AND (c.call_outcome LIKE '電話不通%' OR c.call_outcome LIKE '%セットできないとの回答')))");
            $stmt->execute([$shift['id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if (!$c) {
                    continue;
                }
                // 受信確認から処理まで少し間を空ける（ブルーの指示 2026-12-23）。
                // 案件ごとに5〜20秒（速度で割った実効秒数）。出動指令・事前連絡の
                // 誤報処理のどちらにも効かせる
                $dispatchDelay = scaled_sec(5 + ((int)$c['id'] * 7) % 16, $spd);
                if ($now < (int)($c['claimed_at'] ?? 0) + $dispatchDelay) {
                    continue;
                }
                // 事前連絡の時間帯内の発報は出動させず、誤報として処理する（正本の
                // 判断をNPC管制員にも適用。ブルーの指示 2026-12-23）
                if ((int)($c['notice_covers'] ?? 0) === 1) {
                    $notice = !empty($c['prior_notice_json']) ? json_decode($c['prior_notice_json'], true) : null;
                    $summary = '事前連絡（' . ($notice['title'] ?? '工事・点検') . '／' . ($notice['window'] ?? '') . '）の時間帯内の発報のため、出動なしで誤報として処理。';
                    $pdo->prepare("UPDATE cases SET record_result = '誤報', record_summary = ?, state = 'closed', closed_at = ? WHERE id = ?")
                        ->execute([$summary, $now, $c['id']]);
                    add_signal($pdo, $c, $c['owner_name'], '異常有無：誤報');
                    add_signal($pdo, $c, $c['owner_name'], '処理完了');
                    continue;
                }
                $dist = null;
                $unit = find_free_npc_unit($pdo, $c, $dist);
                if ($unit) {
                    // 30km超の隊しかいない場合は指令を保留する（ブルーの指示
                    // 2026-12-23、昨夜の宮古→盛岡85km指令を受けて）。受信確認から
                    // 10分（速度で割った実効秒数）待っても近くの隊が空かなければ、
                    // 遠くても最寄りの隊を出す。人間の手動指令には適用しない
                    if ($dist !== null && $dist > 30.0 && $now < (int)($c['claimed_at'] ?? 0) + scaled_sec(600, $spd)) {
                        continue;
                    }
                    dispatch_unit($pdo, $c, $unit, $c['owner_name']);
                }
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 5', $e);
        }
        try {
            // 5.5) 交通事故: 事故予定時刻を過ぎた出動中案件を確認する（正本 checkAccidents）。
            //    出動中でなくなった案件の事故予定は取り消す。道路ルート取得などで現着予定が
            //    事故予定より先に来た場合は事故にしない
            $pdo->prepare("UPDATE cases SET accident_at = NULL WHERE shift_id = ? AND accident_at IS NOT NULL AND state != 'dispatched'")
                ->execute([$shift['id']]);
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.state = 'dispatched' AND c.accident_at IS NOT NULL AND c.accident_at <= ?");
            $stmt->execute([$shift['id'], $now]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if (!$c || empty($c['unit_id'])) {
                    continue;
                }
                $uq = $pdo->prepare('SELECT move_start, move_eta FROM units WHERE id = ?');
                $uq->execute([$c['unit_id']]);
                $uu = $uq->fetch();
                if ($uu && $uu['move_start'] && $uu['move_eta'] && $now >= (int)$uu['move_start'] + (int)$uu['move_eta']) {
                    $pdo->prepare('UPDATE cases SET accident_at = NULL WHERE id = ?')->execute([$cid]);
                    continue; // 現着予定を過ぎている隊は事故にしない
                }
                trigger_accident($pdo, $c);
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 5.5', $e);
        }
        try {
            // 5.9) 施解錠リスト（計画業務）: 朝の生成、NPC管制員の送付、隊員の出向処理
            ensure_lock_list($pdo, $shift, $now);
            npc_send_lock_duties($pdo, $shift, $now);
            run_lock_duties($pdo, $shift, $now);
        } catch (Throwable $e) {
            app_log_throwable('advance step 5.9', $e);
        }
        try {
            // 6) 隊員の移動・検索・報告の進行（絶対時刻ベース）
            $stmt = $pdo->prepare("SELECT * FROM units WHERE shift_id = ? AND status IN ('keyout','enroute','searching','returning','accident')");
            $stmt->execute([$shift['id']]);
            foreach ($stmt->fetchAll() as $u) {
                if ($u['status'] === 'keyout') {
                    $kc = $u['case_id'] ? get_case($pdo, (int)$u['case_id']) : null;
                    if ($kc && empty($kc['msg_viewed'])) {
                        /* メッセージ確認が済むまでは出納も出発も進まない（ブルーの指示）。
                           NPC隊員は人間らしいラグ（案件ごとに8〜32秒）で自動で確認する。
                           人間隊員は端末で「発報メッセージを表示」を押すまで待つ */
                        if ($u['kind'] === 'npc') {
                            $confirmAt = (int)$kc['dispatched_at'] + scaled_sec(8 + ((int)$kc['id'] * 7) % 25, $spd);
                            if ($now >= $confirmAt) {
                                $pdo->prepare('UPDATE cases SET msg_viewed = 1 WHERE id = ?')->execute([$kc['id']]);
                                $kc['msg_viewed'] = 1;
                                schedule_key_checkout($pdo, $u);
                            }
                        }
                    } elseif ($kc) {
                        // 確認済み: まず出納の予定時刻が来たら出納し、その後の出発予定で出発する
                        $kco = meta_get($pdo, 'kco_' . (int)$u['id']);
                        if ($kco !== null && $now >= (int)$kco) {
                            perform_key_checkout($pdo, $kc, $u);
                        } elseif ($kco === null && $now >= (int)$u['move_start']) {
                            $pdo->prepare("UPDATE units SET status = 'enroute' WHERE id = ?")->execute([$u['id']]);
                            add_signal($pdo, $kc, $u['label'], '出発 ― ' . $u['label']);
                        }
                    }
                } elseif ($u['status'] === 'enroute' && $u['kind'] === 'npc' && $now >= (int)$u['move_start'] + (int)$u['move_eta']) {
                    $c = $u['case_id'] ? get_case($pdo, (int)$u['case_id']) : null;
                    /* 点検（検索）の所要と、報告作成の所要は分ける（ブルーの指示: 報告の作成は
                       時間をかけさせる）。報告予定 = 点検終了 ＋ 作成時間（30〜90秒）。
                       点検の所要は物件の規模（ゾーン数）に応じて決める（ブルーの指示）:
                       1ゾーンあたり45〜75秒、下限180秒（もう少し伸ばす調整済み） */
                    $zoneCount = max(1, count(json_decode($c['zones_json'] ?? '[]', true) ?: []));
                    $searchEnd = $now + scaled_sec(max(180, $zoneCount * random_int(45, 75)), $spd);
                    $pdo->prepare("UPDATE units SET status = 'searching', search_end = ?, report_at = ? WHERE id = ?")
                        ->execute([$searchEnd, $searchEnd + scaled_sec(random_int(30, 90), $spd), $u['id']]);
                    if ($c) {
                        $pdo->prepare("UPDATE cases SET state = 'searching', arrived_at = ?, search_at = ? WHERE id = ?")->execute([$now, $now, $c['id']]);
                        add_signal($pdo, $c, $u['label'], '現着 ― ' . $u['label']);
                        // 自分の案件は現着のタイミングで隊員から入電が入る（正本 pushIncoming）
                        push_officer_call($pdo, $c, $u, 'arrive');
                        // 検索のライブ感: 結果とゾーンごとの点検結果をこの時点で計画しておく
                        $fresh = get_case($pdo, (int)$c['id']);
                        if ($fresh) {
                            npc_plan_search($pdo, $fresh, $u);
                        }
                    }
                } elseif ($u['status'] === 'searching' && $u['kind'] === 'npc' && $u['search_end'] && $now < (int)$u['search_end']) {
                    // 検索の経過に合わせてゾーンを1つずつ点検済みにしていく（コンソールの点検状況に出る）
                    $c = $u['case_id'] ? get_case($pdo, (int)$u['case_id']) : null;
                    if ($c && $c['state'] === 'searching') {
                        npc_progress_search($pdo, $c, $u, $now);
                    }
                } elseif ($u['status'] === 'searching' && $u['kind'] === 'npc' && $u['search_end'] && $now >= (int)$u['search_end']) {
                    $c = $u['case_id'] ? get_case($pdo, (int)$u['case_id']) : null;
                    if ($c && $c['state'] === 'searching') {
                        // 点検は終わっているので、ゾーンの点検結果を全て確定させる
                        npc_progress_search($pdo, $c, $u, $now);
                        /* 報告は現着入電を開くのを待つ（ブルーの指示）。点検が終わっていても、
                           着信中の隊員入電（現着入電）が残っている間は報告を作成し始めない。
                           入電が完了したら、answer_call が報告予定を作成時間ぶん後ろへずらし、
                           そこから作成時間をかけて報告が送られる。入電が無い案件は待たない */
                        $ring = $pdo->prepare("SELECT COUNT(*) FROM console_calls WHERE case_id = ? AND kind = 'unit' AND state = 'ringing'");
                        $ring->execute([$c['id']]);
                        if ((int)$ring->fetchColumn() === 0 && $u['report_at'] && $now >= (int)$u['report_at']) {
                            npc_make_report($pdo, $c, $u);
                        }
                    } else {
                        $pdo->prepare("UPDATE units SET status = 'onscene' WHERE id = ?")->execute([$u['id']]);
                    }
                } elseif ($u['status'] === 'returning' && $u['kind'] === 'npc' && $now >= (int)$u['move_start'] + (int)$u['move_eta']) {
                    // 人間隊員の帰所は自動で完了させない。端末の「帰所完了」ボタンで確定する（現着と同じ手動フロー。ブルーの指示）。
                    // 鍵のある物件への転戦が予約されていれば、帰着からそのまま出動フローへつなぐ
                    arrive_station($pdo, $u);
                } elseif ($u['status'] === 'accident' && $u['busy_until'] && $now >= (int)$u['busy_until']) {
                    // 交通事故の処理が終わり、待機所へ復帰して待機を再開する
                    $pdo->prepare("UPDATE units SET status = 'standby', case_id = NULL, route_json = NULL, route_kind = NULL, busy_until = NULL WHERE id = ?")->execute([$u['id']]);
                    // 復帰時に、出納した鍵も返納済みにする。事故の発生時点で
                    // units.case_id は外れているため案件からは辿れない。その隊が
                    // 持っている貸出中の鍵は当該分だけなので、隊員名で返納する
                    $pdo->prepare('UPDATE key_loans SET back_at = ? WHERE shift_id = ? AND unit_label = ? AND back_at IS NULL')
                        ->execute([$now, (int)$u['shift_id'], (string)$u['label']]);
                }
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 6', $e);
        }
        try {
            // 7) NPC管制員: 報告済み案件の管制記録と処理完了（報告から60秒後）
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.state = 'reported' AND c.owner_kind = 'npc'");
            $stmt->execute([$shift['id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if (!$c || empty($c['report_json'])) {
                    continue;
                }
                $rep = json_decode($c['report_json'], true) ?: [];
                if ($now < (int)($rep['at'] ?? 0) + scaled_sec(60, $spd)) {
                    continue;
                }
                // NPC管制員も、人間管制員と同じく現場報告を確認して承認してから処理する
                if (empty($c['report_approved_at'])) {
                    $pdo->prepare('UPDATE cases SET report_approved_at = ?, report_approved_by = ? WHERE id = ?')
                        ->execute([$now, $c['owner_name'], $cid]);
                    $c = get_case($pdo, (int)$cid);
                    add_signal($pdo, $c, $c['owner_name'], '現場報告を承認 ― ' . $c['owner_name']);
                }
                $pdo->prepare('UPDATE cases SET record_result = ? WHERE id = ?')->execute([$rep['result'] ?? '異常なし', $cid]);
                $c = get_case($pdo, (int)$cid);
                add_signal($pdo, $c, $c['owner_name'], '異常有無：' . ($rep['result'] ?? ''));
                if (!empty($c['unit_id'])) {
                    // 帰投は管制員の指示ではなく隊員の操作として扱う（ブルーの
                    // 指示 2026-12-25）: NPC隊員はボタン押しのラグ付きで予定し、
                    // 処理完了とは切り離す。人間隊員は端末の帰投ボタンを待て
                    // ない（案件が閉じると押せなくなる）ため、その場で隊員名義
                    $uStmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
                    $uStmt->execute([$c['unit_id']]);
                    $uu = $uStmt->fetch();
                    if ($uu && $uu['status'] === 'reported') {
                        if ($uu['kind'] === 'npc') {
                            schedule_unit_return($pdo, $uu);
                        } else {
                            send_unit_returning($pdo, $c, $uu['label'], '帰投 ― ' . $uu['label']);
                        }
                    }
                }
                $pdo->prepare("UPDATE cases SET state = 'closed', closed_at = ? WHERE id = ?")->execute([$now, $cid]);
                add_signal($pdo, $c, $c['owner_name'], '処理完了');
                officer_arm_on_close($pdo, $c);
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 7', $e);
        }
        try {
            // 7.5) 人間管制員の案件: 現場報告が承認されたら、NPC隊員の帰投を
            //      予定する（即時ではなく、隊員が帰投ボタンを押すまでのラグを
            //      置く。実際の帰投開始は手順7.6。処理完了は人間管制員が手動）
            $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.state = 'reported' AND c.owner_kind = 'human' AND c.report_approved_at IS NOT NULL");
            $stmt->execute([$shift['id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $c = get_case($pdo, (int)$cid);
                if (!$c || empty($c['unit_id'])) {
                    continue;
                }
                $uStmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
                $uStmt->execute([$c['unit_id']]);
                $uu = $uStmt->fetch();
                if ($uu && $uu['kind'] === 'npc' && $uu['status'] === 'reported') {
                    schedule_unit_return($pdo, $uu);
                }
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 7.5', $e);
        }
        try {
            // 7.6) NPC隊員の帰投開始: 承認後に予定された時刻が来たら、隊員が
            //      自分の操作で帰投を始める（信号は隊員名義。管制員の指示では
            //      ない）。案件の処理完了とは切り離されているため、案件が
            //      閉じた後でも帰投は始まる
            $stmt = $pdo->query("SELECT k, v FROM world_meta WHERE k LIKE 'ret_%'");
            foreach ($stmt->fetchAll() as $row) {
                $suffix = substr((string)$row['k'], 4);
                if (!ctype_digit($suffix)) {
                    continue;
                }
                if ($now < (int)$row['v']) {
                    continue;
                }
                $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute([$row['k']]);
                $uStmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
                $uStmt->execute([(int)$suffix]);
                $uu = $uStmt->fetch();
                if (!$uu || $uu['status'] !== 'reported' || empty($uu['case_id'])) {
                    continue;
                }
                $rc = get_case($pdo, (int)$uu['case_id']);
                if ($rc) {
                    send_unit_returning($pdo, $rc, $uu['label'], '帰投 ― ' . $uu['label']);
                }
            }
        } catch (Throwable $e) {
            app_log_throwable('advance step 7.6', $e);
        }
    } finally {
        if ($locked) {
            $relStmt = $pdo->query("SELECT RELEASE_LOCK('s24_advance')");
            $relStmt->closeCursor();
        }
    }
}

function find_free_npc_unit(PDO $pdo, array $case, ?float &$trueDist = null): ?array
{
    // 待機中だけでなく帰投中の隊も候補にする（帰投中でも別現場へ呼べる。ブルーの確認）
    $stmt = $pdo->prepare("SELECT u.*, s.lat AS s_lat, s.lng AS s_lng FROM units u JOIN stations s ON s.id = u.station_id "
        . "WHERE u.shift_id = ? AND u.kind = 'npc' AND u.status IN ('standby','returning')");
    $stmt->execute([$case['shift_id']]);
    $best = null;
    $bestD = PHP_FLOAT_MAX;
    $bestTrueD = null;
    foreach ($stmt->fetchAll() as $u) {
        // 鍵のある物件への転戦で帰所中の隊は、別の案件には回さない
        if (meta_get($pdo, 'chain_' . (int)$u['id'], '')) {
            continue;
        }
        if ($u['status'] === 'returning') {
            // 帰投中の隊は現在地からの距離で比べる
            [$ulat, $ulng] = unit_pos($u, time());
            $d = haversine_km($ulat, $ulng, (float)$case['prop_lat'], (float)$case['prop_lng']);
            $rawD = $d;
        } else {
            $rawD = haversine_km((float)$u['s_lat'], (float)$u['s_lng'], (float)$case['prop_lat'], (float)$case['prop_lng']);
            $d = $rawD;
            if ((int)$u['station_id'] === (int)($case['prop_station_id'] ?? -1)) {
                $d -= 10000; // 物件の待機所の隊員を強く優先
            }
        }
        if ($d < $bestD) {
            $bestD = $d;
            $best = $u;
            $bestTrueD = $rawD;
        }
    }
    $trueDist = $bestTrueD;
    return $best;
}

/* ---------- 隊員（人間）のユニット確保 ---------- */

function ensure_officer_unit(PDO $pdo, array $user): ?array
{
    $shift = active_shift($pdo);
    if (!$shift) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT * FROM units WHERE shift_id = ? AND kind = 'human' AND user_id = ? AND status != 'offduty'");
    $stmt->execute([$shift['id'], $user['id']]);
    $u = $stmt->fetch();
    if ($u) {
        return $u;
    }
    // ユーザーの所属待機所（現在の勤務の待機所であること）
    $stmt = $pdo->prepare('SELECT * FROM stations WHERE id = ? AND shift_id = ?');
    $stmt->execute([$user['station_id'], $shift['id']]);
    $station = $stmt->fetch();
    if (!$station) {
        return null;
    }
    $used = $pdo->prepare('SELECT slot FROM units WHERE station_id = ? AND shift_id = ?');
    $used->execute([$station['id'], $shift['id']]);
    $slots = array_map('intval', $used->fetchAll(PDO::FETCH_COLUMN));
    $slot = 1;
    while (in_array($slot, $slots, true)) {
        $slot++;
    }
    $label = $station['city'] . $slot;
    $pdo->prepare("INSERT INTO units (shift_id, station_id, label, slot, kind, user_id, status, to_lat, to_lng) VALUES (?, ?, ?, ?, 'human', ?, 'standby', ?, ?)")
        ->execute([$shift['id'], $station['id'], $label, $slot, $user['id'], $station['lat'], $station['lng']]);
    $stmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
    $stmt->execute([(int)$pdo->lastInsertId()]);
    return $stmt->fetch() ?: null;
}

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
        $stmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
        $stmt->execute([$c['unit_id']]);
        $u = $stmt->fetch();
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
    $propStmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
    $propStmt->execute([(int)$duty['property_id']]);
    $prop = $propStmt->fetch();
    if (!$prop) {
        return;
    }
    $travel = max(60, (int)round(haversine_km((float)$u['s_lat'], (float)$u['s_lng'], (float)$prop['lat'], (float)$prop['lng']) * 120));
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
        } else {
            $pdo->prepare("UPDATE lock_duties SET state = 'done', lock_unit = ?, lock_done_at = ? WHERE id = ?")
                ->execute([(string)$u['label'], $now, (int)$d['id']]);
        }
        bump_state_rev($pdo);
    }
    $travel = max(60, (int)round(haversine_km((float)$u['to_lat'], (float)$u['to_lng'], (float)$u['from_lat'], (float)$u['from_lng']) * 120));
    $pdo->prepare("UPDATE units SET status = 'returning', from_lat = ?, from_lng = ?, to_lat = ?, to_lng = ?, move_start = ?, move_eta = ?, search_end = NULL WHERE id = ?")
        ->execute([(float)$u['to_lat'], (float)$u['to_lng'], (float)$u['from_lat'], (float)$u['from_lng'], $now, $travel, (int)$u['id']]);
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
        'unlock_unit' => $d['unlock_unit'], 'lock_unit' => $d['lock_unit'],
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
function fetch_calls(PDO $pdo, int $shiftId, int $userId): array
{
    $stmt = $pdo->prepare(
        "SELECT cc.* FROM console_calls cc JOIN cases c ON c.id = cc.case_id "
        . "WHERE cc.shift_id = ? AND cc.state != 'closed' AND cc.kind != 'customer' "
        . "AND c.owner_kind = 'human' AND c.owner_user_id = ? "
        . "ORDER BY cc.id DESC LIMIT 20"
    );
    $stmt->execute([$shiftId, $userId]);
    return array_map(function ($r) {
        $answered = $r['state'] === 'done';
        return [
            'id' => (int)$r['id'], 'case_id' => $r['case_id'] ? (int)$r['case_id'] : null,
            'kind' => $r['kind'] ?? '',
            'from_label' => $r['from_label'], 'prop_name' => $r['prop_name'],
            'state' => $r['state'], 'method' => $r['method'],
            'created_at' => (int)$r['created_at'], 'answered_at' => $r['answered_at'] ? (int)$r['answered_at'] : null,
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
        . '(SELECT COUNT(*) FROM cases c WHERE c.property_id = p.id) AS alarm_count, '
        . '(SELECT MAX(c.created_at) FROM cases c WHERE c.property_id = p.id) AS last_alarm_at, '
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

// 物件詳細: ゾーンごとの状態（発報中／発報履歴）＋ この勤務の発報履歴
function property_detail_data(PDO $pdo, array $prop, int $now): array
{
    $zones = json_decode($prop['zones_json'], true) ?: [];
    $stmt = $pdo->prepare('SELECT * FROM cases WHERE property_id = ? ORDER BY id DESC LIMIT 100');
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
        $rep = json_decode($c['report_json'], true) ?: [];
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
