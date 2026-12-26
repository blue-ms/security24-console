<?php
// 世界の生成と進行（勤務・発報・警戒・地震・世界の進行）。
// 案件の処理は lib/cases.php、状態の組み立てと取得は lib/fetch.php。
// cron/tick.php と api.php の双方から同じ関数を使う。

/* ---------- 小物 ---------- */

function pick(array $arr)
{
    return $arr[array_rand($arr)];
}

/* 隊員1行の取得（無ければ null） */
function get_unit(PDO $pdo, int $unitId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM units WHERE id = ?');
    $stmt->execute([$unitId]);
    $u = $stmt->fetch();
    return $u ?: null;
}

/* 物件1行の取得（無ければ null） */
function get_property(PDO $pdo, int $propertyId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM properties WHERE id = ?');
    $stmt->execute([$propertyId]);
    $p = $stmt->fetch();
    return $p ?: null;
}

/* 案件の現場報告（report_json）を配列で返す（無い・壊れている場合は空配列） */
function case_report(array $case): array
{
    if (empty($case['report_json'])) {
        return [];
    }
    $rep = json_decode((string)$case['report_json'], true);
    return is_array($rep) ? $rep : [];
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
        $insP = $pdo->prepare('INSERT INTO properties (shift_id, station_id, code, cust_no, name, area, addr, kind_tail, ec_center, machine_no, lat, lng, zones_json, has_key, arm_at, sr, arm_clock, arm_lag, arm_next, arm_close, disarm_next, lock_contract) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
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
            $disarmNext = null;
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
                // 朝の解除時刻も物件ごとに引く（7:00–9:30。物件ごとの解除時刻方式）
                $disarmNext = next_disarm_at(time());
            }
            $insP->execute([
                $shiftId, $stationByArea[$area], $code, $custNo, $name, $area, $addr,
                $kind['tail'], !empty($kind['center']) ? 1 : 0,
                'S' . random_int(600000, 699999), $lat, $lng, json_encode($zones, JSON_UNESCAPED_UNICODE),
                // 鍵の有無は物件ごとに分ける（ブルーの指示）。物件コードから決定的に決め、約4分の1を鍵なしとする
                (abs(crc32($code)) % 4 === 0) ? 0 : 1,
                $armAt, $srInit, $armClock, $armLag, $armNext, $srInit === 'part' ? null : $baseClose, $disarmNext,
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

/* 朝の解除時刻は 7:00–9:30 から物件ごとに引く（ブルーの決定 2026-12-26:
   物件ごとの解除時刻方式。警戒開始の arm_next と対になる絶対時刻で持つ）。
   次に来る解除時刻の絶対時刻を返す */
function next_disarm_at(int $now): int
{
    $t = strtotime(date('Y-m-d', $now)) + random_int(420, 570) * 60;
    return $t <= $now ? $t + 86400 : $t;
}

/* 処理済みの解除時刻の翌朝の解除時刻（解除・解除ミスの後に予約し直す） */
function tomorrow_disarm_at(int $base): int
{
    return strtotime(date('Y-m-d', $base)) + 86400 + random_int(420, 570) * 60;
}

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
            $prop = get_property($pdo, (int)((int)$op['property_id']));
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

    // 解除時刻の初期化（移行前の勤務の物件は disarm_next が無いので、ここで補う）
    $stmt = $pdo->prepare('SELECT id FROM properties WHERE shift_id = ? AND arm_clock IS NOT NULL AND disarm_next IS NULL');
    $stmt->execute([$shift['id']]);
    foreach ($stmt->fetchAll() as $prop) {
        $pdo->prepare('UPDATE properties SET disarm_next = ? WHERE id = ?')
            ->execute([next_disarm_at($now), $prop['id']]);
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

    // 朝の解除（物件ごとの解除時刻方式。ブルーの決定 2026-12-26）:
    // 物件ごとに 7:00–9:30 から引いた解除時刻 disarm_next が来た物件から解除する。
    // 1回の進行で処理するのは古い順に10件まで（長時間の停止明けに誤操作発報が
    // 一斉に積まれるのを避ける。残りは次の進行で処理する）
    $stmt = $pdo->prepare("SELECT * FROM properties WHERE shift_id = ? AND sr = 'armed' AND disarm_next IS NOT NULL AND disarm_next <= ? ORDER BY disarm_next LIMIT 10");
    $stmt->execute([$shift['id'], $now]);
    foreach ($stmt->fetchAll() as $prop) {
        $nextDisarm = tomorrow_disarm_at((int)$prop['disarm_next']);
        if (random_int(1, 100) <= 15) {
            // 解除ミス（ブルーの追加）: 解除し忘れて警戒がかかったままになり、
            // 中にいる人の動きで少し遅れて侵入警報が上がる（誤操作として判明する）
            schedule_op_alarm($pdo, (int)$prop['id'], 1, $now + scaled_sec(random_int(300, 1800), $spd));
            $pdo->prepare('UPDATE properties SET disarm_next = ? WHERE id = ?')->execute([$nextDisarm, $prop['id']]);
        } else {
            // 朝に解除されても、その日の終了時刻に再び警戒開始する（日次サイクル）
            $pdo->prepare("UPDATE properties SET sr = 'off', disarm_next = ? WHERE id = ?")->execute([$nextDisarm, $prop['id']]);
            // 出勤時の解除操作に伴う誤操作（警戒開始と同じ20%）
            if (random_int(1, 100) <= 20) {
                schedule_op_alarm($pdo, (int)$prop['id'], 1, $now + scaled_sec(random_int(20, 50), $spd));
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

/* ---------- 世界の進行（経過時間ベース） ----------
   cron（2分間隔）からも API リクエスト時（遅延tick）からも同じ関数を使う。
   進行はすべて「前回実行からの経過秒数」と絶対時刻で計算するため、
   実行間隔が変わっても破綻しない。$force=false のときは15秒未満の再実行を抑止する。 */

function advance_step_1(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
}

function advance_step_1_5(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
    // 1.5) 地震連動（正本の地震情報の節）: 実データの取得（5分に1回）と波の進行
    quake_fetch_and_update($pdo, $now);
    quake_process_waves($pdo, $shift, $now);
}

function advance_step_1_6(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
    // 1.6) レコードの保存期間は最大1年間（全体共通）: 1日に1回、古い勤務を掃除する
    $lastPurge = (int)(meta_get($pdo, 'last_purge_at', '0') ?? '0');
    if ($now - $lastPurge >= 86400) {
        meta_set($pdo, 'last_purge_at', (string)$now);
        purge_old_records($pdo, $now);
    }
}

function advance_step_1_7(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
    // 1.7) 警戒開始・解除（正本の armAt 方式）: 警戒開始、セット忘れ、朝の解除、
    //      深夜の一時解除、操作に伴う誤操作発報
    arm_process($pdo, $shift, $now);
}

function advance_step_2(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
}

function advance_step_2_5(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
    // 2.5) 不通後の折り返し入電（予定が来た分だけ発火）
    fire_ec_callbacks($pdo, $shift);
}

function advance_step_2_6(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
                $u = get_unit($pdo, (int)($uid));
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
}

function advance_step_3(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
}

function advance_step_4(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
}

function advance_step_5(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
}

function advance_step_5_5(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
}

function advance_step_5_9(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
    // 5.9) 施解錠リスト（計画業務）: 朝の生成、NPC管制員の送付、隊員の出向処理、
    //      施錠完了の入電へのNPC管制員の応答
    ensure_lock_list($pdo, $shift, $now);
    npc_send_lock_duties($pdo, $shift, $now);
    run_lock_duties($pdo, $shift, $now);
    npc_answer_lock_calls($pdo, $shift, $now, $spd);
}

function advance_step_6(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
                        if (($kc['type'] ?? '') !== 'patrol') { // 予防派遣は出納の手順を持たない
                            schedule_key_checkout($pdo, $u);
                        }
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
}

function advance_step_7(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
    // 7) NPC管制員: 報告済み案件の管制記録と処理完了（報告から60秒後）
    $stmt = $pdo->prepare("SELECT c.id FROM cases c WHERE c.shift_id = ? AND c.state = 'reported' AND c.owner_kind = 'npc'");
    $stmt->execute([$shift['id']]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        $c = get_case($pdo, (int)$cid);
        if (!$c || empty($c['report_json'])) {
            continue;
        }
        $rep = case_report($c);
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
            $uu = get_unit($pdo, (int)($c['unit_id']));
            if ($uu && $uu['status'] === 'reported' && !emergency_pending($pdo, $cid)) {
                // 通報済みの案件は、緊急隊の対応が終わるまで帰投させない
                // （帰投の予定は手順7.7が対応終了時に立てる）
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
}

function advance_step_7_5(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
        $uu = get_unit($pdo, (int)($c['unit_id']));
        if ($uu && $uu['kind'] === 'npc' && $uu['status'] === 'reported' && !emergency_pending($pdo, (int)$cid)) {
            schedule_unit_return($pdo, $uu);
        }
    }
}

function advance_step_7_6(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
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
        $uu = get_unit($pdo, (int)((int)$suffix));
        if (!$uu || $uu['status'] !== 'reported' || empty($uu['case_id'])) {
            $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute([$row['k']]);
            continue;
        }
        if (emergency_pending($pdo, (int)$uu['case_id'])) {
            // 承認後に管制員が110/119を通報した案件は、緊急隊の対応が
            // 終わるまで帰投を保留する（予定キーは残し、対応終了後に進む）
            continue;
        }
        $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute([$row['k']]);
        $rc = get_case($pdo, (int)$uu['case_id']);
        if ($rc) {
            send_unit_returning($pdo, $rc, $uu['label'], '帰投 ― ' . $uu['label']);
        }
    }
}

function advance_step_7_7(PDO $pdo, array $shift, int $now, int $spd, array $cfg, int $dt): void
{
    // 7.7) 通報後の緊急隊対応（ブルーの指示 2026-12-26: 110に続き119も）:
    //      通報した隊員は、到着した隊（警察官／消防隊／救急隊）と合流し、
    //      共同対応が終わってから帰投する。到着予定が来たら合流の信号、
    //      対応終了予定が来たら終了の信号を残し、承認済みの案件はここで
    //      初めて帰投へ進める（NPC隊員は通常のラグ付き予定、人間隊員で
    //      NPC管制員の案件や既に閉じた案件は端末のボタンを押せないため、
    //      その場で隊員名義の帰投にする。人間管制員の案件の人間隊員は、
    //      対応終了後に自分のボタンで帰投する）
    $stmt = $pdo->query("SELECT k, v FROM world_meta WHERE k LIKE 'pol_%'");
    foreach ($stmt->fetchAll() as $row) {
        $suffix = substr((string)$row['k'], 4);
        // キーは pol_<案件ID>_<通報番号>（v0.38.x の pol_<案件ID> も読み続ける）
        if (!preg_match('/^(\d+)(?:_(?:110|119))?$/', $suffix, $mm)) {
            continue;
        }
        $c = get_case($pdo, (int)$mm[1]);
        if (!$c || (int)$c['shift_id'] !== (int)$shift['id']) {
            $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute([$row['k']]);
            continue;
        }
        $parts = explode('|', (string)$row['v']);
        $arrive = (int)($parts[0] ?? 0);
        $done = (int)($parts[1] ?? 0);
        $stage = (int)($parts[2] ?? 0);
        $crew = (string)($parts[3] ?? '警察官'); // v0.38.0 の3項目形式は警察として読む
        $service = (string)($parts[4] ?? '警察');
        $uu = !empty($c['unit_id']) ? get_unit($pdo, (int)$c['unit_id']) : null;
        $onScene = $uu && in_array($uu['status'], ['onscene', 'searching', 'reported'], true) && (int)($uu['case_id'] ?? 0) === (int)$c['id'];
        if ($stage === 0 && $now >= $arrive) {
            if ($onScene) {
                add_signal($pdo, $c, $uu['label'], $crew . 'と合流 ― ' . $uu['label']);
            }
            meta_set($pdo, $row['k'], $arrive . '|' . $done . '|1|' . $crew . '|' . $service);
            $stage = 1;
        }
        if ($stage === 1 && $now >= $done) {
            $pdo->prepare('DELETE FROM world_meta WHERE k = ?')->execute([$row['k']]);
            if ($onScene) {
                add_signal($pdo, $c, $uu['label'], $service . '対応が終了 ― ' . $uu['label']);
                // もう1隊の対応が残っている間は帰投させない（両方終わってから）
                if (!empty($c['report_approved_at']) && $uu['status'] === 'reported' && !emergency_pending($pdo, (int)$c['id'])) {
                    if ($uu['kind'] === 'npc') {
                        schedule_unit_return($pdo, $uu);
                    } elseif (($c['owner_kind'] ?? '') === 'npc' || $c['state'] === 'closed') {
                        // 人間隊員で、案件が既に閉じている場合も端末の帰投ボタンが
                        // 押せないため、その場で隊員名義の帰投にする
                        send_unit_returning($pdo, $c, $uu['label'], '帰投 ― ' . $uu['label']);
                    }
                }
            }
        }
    }
}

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
            advance_step_1($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 1', $e);
        }
        try {
            advance_step_1_5($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 1.5', $e);
        }
        try {
            advance_step_1_6($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 1.6', $e);
        }
        try {
            advance_step_1_7($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 1.7', $e);
        }
        try {
            advance_step_2($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 2', $e);
        }
        try {
            advance_step_2_5($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 2.5', $e);
        }
        try {
            advance_step_2_6($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 2.6', $e);
        }
        try {
            advance_step_3($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 3', $e);
        }
        try {
            advance_step_4($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 4', $e);
        }
        try {
            advance_step_5($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 5', $e);
        }
        try {
            advance_step_5_5($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 5.5', $e);
        }
        try {
            advance_step_5_9($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 5.9', $e);
        }
        try {
            advance_step_6($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 6', $e);
        }
        try {
            advance_step_7($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 7', $e);
        }
        try {
            advance_step_7_5($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 7.5', $e);
        }
        try {
            advance_step_7_6($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 7.6', $e);
        }
        try {
            advance_step_7_7($pdo, $shift, $now, $spd, $cfg, $dt);
        } catch (Throwable $e) {
            app_log_throwable('advance step 7.7', $e);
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
    return get_unit($pdo, (int)((int)$pdo->lastInsertId()));
}
