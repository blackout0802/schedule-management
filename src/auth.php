<?php
// ログイン・セッション・CSRF対策。メールアドレス＋パスワード方式。

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = req_https();
    session_name('schedsess');
    ini_set('session.use_strict_mode', '1'); // サーバーが発行していないセッションIDは受け付けない
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function req_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function current_user(): ?array
{
    session_boot();
    $id = $_SESSION['uid'] ?? null;
    if (!$id) {
        $id = family_remember_login(); // 家族のアカウント: この端末でログインしたままなら、そのまま入る
        if (!$id) {
            return null;
        }
    }
    try {
        $u = row('SELECT id,name,email,role,slack_id,active,must_change_password,family_of, SUBSTR(password_hash, 8, 22) AS pwv FROM users WHERE id = ?', [$id]);
    } catch (PDOException $e) { // 更新した直後で、family_of の列がまだ無いとき
        $u = row('SELECT id,name,email,role,slack_id,active,must_change_password, SUBSTR(password_hash, 8, 22) AS pwv FROM users WHERE id = ?', [$id]);
    }
    if (!$u || (int)$u['active'] !== 1) {
        return null;
    }
    // パスワードを変えた・リセットされたら、ほかの端末のログインは終わる（この版より前のログインには、印が無いので、そのまま使えて、印を付ける）
    if (isset($_SESSION['pwv']) && !hash_equals((string)$_SESSION['pwv'], (string)$u['pwv'])) {
        return null;
    }
    $_SESSION['pwv'] = (string)$u['pwv'];
    // Hub で止められた・外された人は、5分ごとに Hub に聞いて、ログインを終える（src/sso.php の sso_hub_revoked。Hub の docs/DESIGN.md の 11）
    if (isset($_SESSION['hub_t'])) {
        require_once __DIR__ . '/sso.php';
        if (sso_hub_revoked()) {
            $_SESSION = [];
            return null;
        }
    }
    if (time() - (int)($_SESSION['seen'] ?? 0) >= 600) { // 最後に使った日時は、10分に1回だけ記録する（毎回は書かない）
        $_SESSION['seen'] = time();
        try {
            q('UPDATE users SET last_seen_at = ? WHERE id = ?', [now_str(), $u['id']]);
        } catch (Throwable $t) {
            // 列がまだ無い（更新直後）ときは、記録せずに続ける
        }
    }
    return $u;
}

function is_admin(array $u): bool
{
    return $u['role'] === 'admin';
}

/* ログイン失敗の回数制限（15分のあいだに）:
     同じメールアドレス・同じ接続元で、8回失敗 → その接続元は、そのメールアドレスを試せない
     同じ接続元で、30回失敗 → その接続元は、どのメールアドレスも試せない
     同じメールアドレスで、接続元を問わず、60回失敗 → 誰も試せない（複数の接続元から攻撃されたとき）
   他人が、わざと間違えて、本人を締め出せないように、「8回」は、その接続元だけに効かせる */
const LOGIN_MAX_PER_EMAIL = 8;
const LOGIN_MAX_PER_EMAIL_ANY = 60;
const LOGIN_MAX_PER_IP = 30;
const LOGIN_WINDOW_SEC = 900;

function client_ip(): string
{
    // リバースプロキシの内側にある（接続元が全員、同じ番号に見える）ときだけ、config.php の trust_forwarded_for を true にする
    if (cfg('trust_forwarded_for', false) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return substr($ip, 0, 45);
        }
    }
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function login_locked(string $email): bool
{
    try {
        $since = date('Y-m-d H:i:s', time() - LOGIN_WINDOW_SEC);
        $ip = client_ip();
        $e = row('SELECT COUNT(*) AS c FROM login_fails WHERE email = ? AND ip = ? AND failed_at >= ?', [$email, $ip, $since]);
        $a = row('SELECT COUNT(*) AS c FROM login_fails WHERE email = ? AND failed_at >= ?', [$email, $since]);
        $i = row('SELECT COUNT(*) AS c FROM login_fails WHERE ip = ? AND failed_at >= ?', [$ip, $since]);
        return (int)$e['c'] >= LOGIN_MAX_PER_EMAIL || (int)$a['c'] >= LOGIN_MAX_PER_EMAIL_ANY || (int)$i['c'] >= LOGIN_MAX_PER_IP;
    } catch (Throwable $t) {
        return false; // 記録用のテーブルがまだ無い（更新直後）ときは、制限なしで続ける
    }
}

function login_record_fail(string $email): void
{
    try {
        q('INSERT INTO login_fails (email, ip, failed_at) VALUES (?,?,?)', [substr($email, 0, 190), client_ip(), now_str()]);
        q('DELETE FROM login_fails WHERE failed_at < ?', [date('Y-m-d H:i:s', time() - 86400)]);
    } catch (Throwable $t) {
        // 記録できなくても、ログインの判定そのものは続ける
    }
}

/** @return ?array ユーザー。失敗なら null（$locked が true なら、回数制限で試せなかった。$portal が true なら、パスワードは正しいが、Hub から入る人（portal_only）） */
function login_attempt(string $email, string $password, ?bool &$locked = null, ?bool &$portal = null): ?array
{
    $email = strtolower(trim($email));
    $locked = false;
    $portal = false;
    if (login_locked($email)) {
        $locked = true;
        usleep(300000);
        return null;
    }
    $u = row('SELECT * FROM users WHERE email = ?', [$email]);
    if (!$u || (int)$u['active'] !== 1 || !password_verify($password, $u['password_hash'])) {
        login_record_fail($email);
        usleep(700000); // 失敗時は少し待たせる
        return null;
    }
    try {
        q('DELETE FROM login_fails WHERE email = ?', [$email]);
    } catch (Throwable $t) {
        // 何もしない
    }
    require_once __DIR__ . '/sso.php';
    if (portal_only($u)) { // パスワードが正しいときだけ知らせる（ほかの人が、Hub を使う人かどうかを探れない）
        $portal = true;
        return null;
    }
    login_start($u);
    family_remember_issue($u); // 家族のアカウントは、この端末でログインしたままにする（社員は Hub から入るので、しない）
    return $u;
}

/** ログインした状態にする（パスワードのログインと、Hub から入るとき（src/sso.php）の両方で使う） */
function login_start(array $u): void
{
    try { // 管理者の「利用状況」に出す、最後にログインした日時
        q('UPDATE users SET last_login_at = ?, last_seen_at = ? WHERE id = ?', [now_str(), now_str(), $u['id']]);
    } catch (Throwable $t) {
        // 列がまだ無い（更新直後）ときは、記録せずに続ける
    }
    session_boot();
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['pwv'] = substr((string)$u['password_hash'], 7, 22);
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
}

function logout(): void
{
    family_remember_forget();
    session_boot();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function csrf_token(): string
{
    session_boot();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_valid(?string $token): bool
{
    session_boot();
    return !empty($_SESSION['csrf']) && is_string($token) && hash_equals($_SESSION['csrf'], $token);
}

/** 一時パスワードを作る（読み間違えやすい 0 O 1 l I を除いた12文字） */
function make_temp_password(int $len = 12): string
{
    $chars = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $out;
}

/**
 * パスワードをリセットする。新しい一時パスワードを作って設定し、本人が次にログインしたとき変更してもらう。
 * ログインの失敗回数（ロック）も解除する。一時パスワードは、ここで1度だけ返す（保存しているのはハッシュだけ）。
 */
function reset_user_password(int $userId, ?string $password = null): string
{
    $u = row('SELECT id, email FROM users WHERE id = ?', [$userId]);
    if (!$u) {
        throw new RuntimeException('社員が見つかりません。');
    }
    $pw = $password ?? make_temp_password();
    if (mb_strlen($pw) < 8) {
        throw new RuntimeException('パスワードは8文字以上にしてください。');
    }
    q('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $userId]);
    q('DELETE FROM login_fails WHERE email = ?', [$u['email']]);
    return $pw;
}

/** $mustChange=true なら、最初のログイン時にパスワードの変更を求める（管理者が初期パスワードを決めて登録する場合） */
function create_user(string $name, string $email, string $password, string $role = 'member', ?string $slackId = null, bool $mustChange = false): int
{
    q('INSERT INTO users (name,email,password_hash,role,slack_id,active,must_change_password,created_at) VALUES (?,?,?,?,?,1,?,?)', [
        $name, strtolower(trim($email)), password_hash($password, PASSWORD_DEFAULT), $role, $slackId ?: null, $mustChange ? 1 : 0, now_str(),
    ]);
    return (int)db()->lastInsertId();
}

/* ---------- 家族のアカウント: この端末でログインしたままにする（v1.123.0） ----------
   家族は Hub のアカウントを持たないので、ログインの画面から Hub へ移ると入れない（2026-11-29 ユーザーの指摘）。
   そこで、家族のアカウントは、一度ログインした端末では、ログインなしで開けるようにする。
   - 合言葉（クッキー sched_fam）は 32バイトの乱数。データベースには sha256 のハッシュだけを置く（remember_tokens）。
   - 使えるのは、家族のアカウント・止められていない・パスワードがそのとき（pwv）のままのときだけ。
     パスワードを変えた・再発行された・家族を消した・止めたときは、その端末のログインも終わる。ログアウトでも消える。
   - 目印（クッキー sched_famdev）は、秘密ではない。ログインの画面で Hub へ自動で移らないためだけに使う（ログアウトしても残す） */
const FAMILY_REMEMBER_COOKIE = 'sched_fam';
const FAMILY_DEVICE_COOKIE = 'sched_famdev';
const FAMILY_REMEMBER_DAYS = 365;
const FAMILY_REMEMBER_MAX = 10; // 1人あたりの端末の数（古いものから消す）

function family_cookie_set(string $name, string $value, int $expires): void
{
    if (!headers_sent()) {
        setcookie($name, $value, ['expires' => $expires, 'path' => '/', 'secure' => req_https(), 'httponly' => true, 'samesite' => 'Lax']);
    }
    if ($expires > time()) {
        $_COOKIE[$name] = $value;
    } else {
        unset($_COOKIE[$name]);
    }
}

/** この端末が、家族のアカウントで使われている（ログインの画面で、Hub へ自動で移らない） */
function family_device(): bool
{
    return ($_COOKIE[FAMILY_DEVICE_COOKIE] ?? '') === '1' || isset($_COOKIE[FAMILY_REMEMBER_COOKIE]);
}

/** 家族のアカウントのとき、この端末でログインしたままにする合言葉を作って、クッキーに入れる */
function family_remember_issue(array $u): void
{
    if (($u['role'] ?? '') !== 'family') {
        return;
    }
    $exp = time() + FAMILY_REMEMBER_DAYS * 86400;
    family_cookie_set(FAMILY_DEVICE_COOKIE, '1', $exp);
    try {
        $hash = (string)row('SELECT password_hash FROM users WHERE id = ?', [(int)$u['id']])['password_hash'];
        $token = bin2hex(random_bytes(32));
        q('DELETE FROM remember_tokens WHERE expires_at < ?', [now_str()]);
        q('INSERT INTO remember_tokens (user_id, token_hash, pwv, created_at, last_used_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)',
            [(int)$u['id'], hash('sha256', $token), substr($hash, 7, 22), now_str(), now_str(), date('Y-m-d H:i:s', $exp)]);
        $keep = rows('SELECT id FROM remember_tokens WHERE user_id = ? ORDER BY id DESC', [(int)$u['id']]);
        foreach (array_slice($keep, FAMILY_REMEMBER_MAX) as $r) {
            q('DELETE FROM remember_tokens WHERE id = ?', [(int)$r['id']]);
        }
        family_cookie_set(FAMILY_REMEMBER_COOKIE, $token, $exp);
    } catch (Throwable $t) {
        // 表がまだ無い（更新の直後）ときは、ふつうのログインだけにする
    }
}

/** この端末の合言葉で入る。入れたら、ユーザーの番号を返す */
function family_remember_login(): ?int
{
    $token = (string)($_COOKIE[FAMILY_REMEMBER_COOKIE] ?? '');
    if ($token === '') {
        return null;
    }
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
        family_cookie_set(FAMILY_REMEMBER_COOKIE, '', time() - 3600);
        return null;
    }
    try {
        $t = row('SELECT * FROM remember_tokens WHERE token_hash = ?', [hash('sha256', $token)]);
        $u = $t ? row('SELECT * FROM users WHERE id = ?', [(int)$t['user_id']]) : null;
        $ok = $t && $u && (string)$t['expires_at'] > now_str() && (int)$u['active'] === 1 && $u['role'] === 'family'
            && hash_equals((string)$t['pwv'], substr((string)$u['password_hash'], 7, 22));
        if (!$ok) {
            if ($t) {
                q('DELETE FROM remember_tokens WHERE id = ?', [(int)$t['id']]);
            }
            family_cookie_set(FAMILY_REMEMBER_COOKIE, '', time() - 3600);
            return null;
        }
        login_start($u);
        q('UPDATE remember_tokens SET last_used_at = ? WHERE id = ?', [now_str(), (int)$t['id']]);
        return (int)$u['id'];
    } catch (Throwable $e) {
        return null; // 表がまだ無い（更新の直後）など。ふつうのログインへ
    }
}

/** この端末の合言葉を消す（ログアウト）。目印（sched_famdev）は残す */
function family_remember_forget(): void
{
    $token = (string)($_COOKIE[FAMILY_REMEMBER_COOKIE] ?? '');
    if ($token === '') {
        return;
    }
    try {
        q('DELETE FROM remember_tokens WHERE token_hash = ?', [hash('sha256', $token)]);
    } catch (Throwable $t) {
        // 表が無ければ、消すものも無い
    }
    family_cookie_set(FAMILY_REMEMBER_COOKIE, '', time() - 3600);
}
