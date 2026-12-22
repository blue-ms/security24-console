<?php
// 認証（最低限のログイン）。管制・端末は系統を分け、どちらも
// ID（管制員 OP-XXX / 隊員 SP-XXX、自分で決める）＋パスワードだけでログインする。
// 初回は登録を兼ねる。名前（と隊員の所属待機所）はログイン後の設定画面
// （profile.php）で登録し、未登録の間は各画面へ進めない。
// 勤務を終了すると（end_shift）ログイン情報（users）は全て抹消されるため、
// 勤務のたびに登録からやり直す前提の設計である。
// 「ログイン状態を保存」を選ぶと、セッションCookieに30日の有効期間を持たせる。
// ※試作レベルの認証であり、本格運用では強化すること（README参照）。

// ログイン保持の適用／解除。セッション確立（ID再生成）の後に呼ぶこと。
function apply_remember(bool $remember): void
{
    if ($remember) {
        $opt = ['expires' => time() + REMEMBER_LIFETIME, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax'];
        setcookie(REMEMBER_COOKIE, '1', $opt);
        setcookie(session_name(), session_id(), $opt);
    } else {
        $opt = ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax'];
        setcookie(REMEMBER_COOKIE, '', $opt);
    }
}

function current_user(): ?array
{
    start_app_session();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $u = $stmt->fetch();
    return $u ?: null;
}

function require_role(string $role): array
{
    $u = current_user();
    if (!$u || $u['role'] !== $role) {
        header('Location: login.php?role=' . $role);
        exit;
    }
    return $u;
}

function login_controller(string $operatorId, string $password, bool $remember = false): array
{
    // NPC管制員（OTHER_OPS）のIDは人間が使えない（表示ラベルまで完全一致して
    // 見分けがつかなくなるため。ブルーの指示でログイン・登録の両方を弾く）
    foreach (OTHER_OPS as $op) {
        if ($op['id'] === $operatorId) {
            throw new RuntimeException('そのIDは使用できません。');
        }
    }
    $pdo = db();
    $stmt = $pdo->prepare("SELECT * FROM users WHERE role = 'controller' AND operator_id = ?");
    $stmt->execute([$operatorId]);
    $u = $stmt->fetch();
    if ($u) {
        if (!password_verify($password, $u['pass_hash'])) {
            throw new RuntimeException('パスワードが違います。');
        }
    } else {
        $stmt = $pdo->prepare("INSERT INTO users (role, operator_id, name, pass_hash, created_at) VALUES ('controller', ?, NULL, ?, ?)");
        $stmt->execute([$operatorId, password_hash($password, PASSWORD_DEFAULT), time()]);
        $u = ['id' => (int)$pdo->lastInsertId(), 'role' => 'controller', 'operator_id' => $operatorId, 'name' => null, 'station_id' => null];
    }
    start_app_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$u['id'];
    apply_remember($remember);
    return $u;
}

// 名前（と隊員は所属待機所）まで設定済みか。未設定なら設定画面へ誘導する
function profile_complete(array $u): bool
{
    if (trim((string)($u['name'] ?? '')) === '') {
        return false;
    }
    if (($u['role'] ?? '') === 'officer' && empty($u['station_id'])) {
        return false;
    }
    return true;
}

// 設定画面（profile.php）からの名前・所属待機所の保存
function update_profile(array $user, string $name, ?int $stationId): array
{
    $pdo = db();
    if (($user['role'] ?? '') === 'officer') {
        $pdo->prepare('UPDATE users SET name = ?, station_id = ? WHERE id = ?')->execute([$name, $stationId, $user['id']]);
        $user['station_id'] = $stationId;
    } else {
        $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $user['id']]);
    }
    $user['name'] = $name;
    return $user;
}

// 隊員は SP-XXX（自分で決める）＋パスワードでログインする。初回は登録を兼ねる。
// 氏名でのログインと、システムによる SP 番号の発行は廃止した（系統分離のため）。
// 所属待機所はログインでは扱わず、設定画面（profile.php）で選ぶ。
function login_officer(string $spId, string $password, bool $remember = false): array
{
    $pdo = db();
    $stmt = $pdo->prepare("SELECT * FROM users WHERE role = 'officer' AND operator_id = ?");
    $stmt->execute([$spId]);
    $u = $stmt->fetch();
    if ($u) {
        if (!password_verify($password, $u['pass_hash'])) {
            throw new RuntimeException('パスワードが違います。');
        }
    } else {
        $stmt = $pdo->prepare("INSERT INTO users (role, operator_id, name, station_id, pass_hash, created_at) VALUES ('officer', ?, NULL, NULL, ?, ?)");
        $stmt->execute([$spId, password_hash($password, PASSWORD_DEFAULT), time()]);
        $u = ['id' => (int)$pdo->lastInsertId(), 'role' => 'officer', 'operator_id' => $spId, 'name' => null, 'station_id' => null];
    }
    start_app_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$u['id'];
    apply_remember($remember);
    return $u;
}

function logout_user(): void
{
    start_app_session();
    $_SESSION = [];
    session_destroy();
    apply_remember(false);
}

// 管制員の表示名「名字（OP-番号）」
function controller_label(array $u): string
{
    return $u['name'] . '（' . $u['operator_id'] . '）';
}

// 隊員の表示名「氏名（SP-番号）」。ID未発行なら氏名のみ
function officer_label(array $u): string
{
    return !empty($u['operator_id']) ? $u['name'] . '（' . $u['operator_id'] . '）' : $u['name'];
}
