<?php
// 隊員のAPIアクション（public/api.php から分割）。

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
            $prop = get_property($pdo, (int)((int)($_POST['property_id'] ?? 0)));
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
                // 確認→出納→出発の順で、それぞれにラグがある。ブルーの指示。
                // 予防派遣は出納の手順を持たないため対象外）
                if ($unit && ($unit['status'] ?? '') === 'keyout' && ($case['state'] ?? '') === 'dispatched' && ($case['type'] ?? '') !== 'patrol') {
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
            $rep = case_report($case);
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
            // 通報後は到着した隊と合流して対応し、終わってから帰投する
            schedule_emergency_response($pdo, $case, $now, $num);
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
            $rep = case_report($case);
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
                // 通報後は到着した隊と合流して対応し、終わってから帰投する
                schedule_emergency_response($pdo, $case, $now, '110');
            }
            if ($call === '119' && !(int)$case['called119']) {
                $pdo->prepare('UPDATE cases SET called119 = 1, called119_by = ? WHERE id = ?')->execute([$unit['label'] . '（現場から）', $case['id']]);
                add_signal($pdo, $case, $unit['label'], '119番通報 ― ' . $unit['label'] . '（現場から）');
                schedule_emergency_response($pdo, $case, $now, '119');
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
            if (emergency_pending($pdo, (int)$case['id'])) {
                throw new RuntimeException('緊急隊の対応が終わるまで帰投できません');
            }
            send_unit_returning($pdo, $case, $unit['label'], '帰投 ― ' . $unit['label']);
            json_out(['ok' => true]);
        }
        case 'return_home': { // 予防派遣: 報告後に自分の判断で帰投し、案件を閉じる
            if (!$case || $case['type'] !== 'patrol' || $case['state'] !== 'reported') {
                throw new RuntimeException('帰投できる状態ではありません');
            }
            if (emergency_pending($pdo, (int)$case['id'])) {
                throw new RuntimeException('緊急隊の対応が終わるまで帰投できません');
            }
            $rep = case_report($case);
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
