<?php
// 管制員のAPIアクション（public/api.php から分割）。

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
                $out['calls'] = fetch_calls($pdo, (int)$shift['id'], (int)$user['id'], $label);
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
            $prop = get_property($pdo, (int)((int)($_POST['property_id'] ?? 0)));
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
            // 廃止した物件・契約先からの入電（kind='customer'）は対象にしない。
            // 施解錠完了の入電（kind='lock'/'unlock'、案件なし）だけは例外で、
            // 全管制員の卓で鳴り、最初に出た管制員が取る（ブルーの指示 2026-12-26）
            $isLock = in_array($call['kind'] ?? '', ['lock', 'unlock'], true);
            $callCase = !empty($call['case_id']) ? get_case($pdo, (int)$call['case_id']) : null;
            if (($call['kind'] ?? '') === 'customer'
                || (!$isLock && (!$callCase
                    || $callCase['owner_kind'] !== 'human' || (int)$callCase['owner_user_id'] !== (int)$user['id']))) {
                throw new RuntimeException('自卓宛の入電ではありません');
            }
            $method = ($_POST['method'] ?? 'text') === 'voice' ? 'voice' : 'text';
            $upd = $pdo->prepare("UPDATE console_calls SET state = 'done', method = ?, answered_at = ?, answered_by = ? WHERE id = ? AND state = 'ringing'");
            $upd->execute([$method, $now, $label, $call['id']]);
            if ($upd->rowCount() === 0) {
                throw new RuntimeException('既に応答されました');
            }
            // 現着入電を開くのが遅れた場合、報告の作成は入電完了後に始める（ブルーの指示）。
            // 点検が既に終わっているNPC隊員は、ここから作成時間（30〜90秒）をかけて報告する
            if (($call['kind'] ?? '') === 'unit' && $callCase && !empty($callCase['unit_id'])) {
                $uu = get_unit($pdo, (int)($callCase['unit_id']));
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
                        $rep = case_report($c);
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
        case 'preventive': { // 管制員からの予防派遣: 隊員と行き先は管制員が選ぶ（事前選択なし）
            $shift = active_shift($pdo);
            if (!$shift) {
                throw new RuntimeException('勤務が開始されていません');
            }
            $unit = get_unit($pdo, (int)((int)($_POST['unit_id'] ?? 0)));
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
            $unit = get_unit($pdo, (int)((int)($_POST['unit_id'] ?? 0)));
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
            if ($num === '110' && !empty($case['unit_id'])) {
                // 現場の隊員が報告済みで待機している案件は、通報後に警察官と
                // 合流して対応し、終わってから帰投する流れに乗せる
                $uu = get_unit($pdo, (int)$case['unit_id']);
                if ($uu && $uu['status'] === 'reported') {
                    schedule_police_response($pdo, $case, $now);
                }
            }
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
            if (!empty($case['unit_id']) && !police_pending($pdo, (int)$case['id'])) {
                // 110番通報済みで警察対応が終わっていない案件は、処理完了しても
                // 隊員は帰投させない（帰投は手順7.7が対応終了時に進める）
                $uu = get_unit($pdo, (int)($case['unit_id']));
                if ($uu && $uu['status'] === 'reported' && $uu['kind'] === 'npc') {
                    // 報告済みのNPC隊員は、処理完了で強制帰投させず、隊員が
                    // 帰投ボタンを押すラグ付きの予定に任せる（隊員名義になる）
                    schedule_unit_return($pdo, $uu);
                } elseif ($uu && in_array($uu['status'], ['keyout', 'enroute', 'onscene', 'searching', 'reported'], true)) {
                    send_unit_returning($pdo, $case, $label, '帰投 ― ' . $label);
                }
            }
            $pdo->prepare("UPDATE cases SET state = 'closed', closed_at = ? WHERE id = ?")->execute([$now, $case['id']]);
            add_signal($pdo, $case, $label, '処理完了');
            officer_arm_on_close($pdo, $case);
            json_out(['ok' => true]);
        }
    }
    json_out(['ok' => false, 'error' => '不明なアクションです']);
}
