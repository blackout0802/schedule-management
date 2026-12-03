<?php
// Hub から自動で入る（Hub の段階2）。決まりは、Hub（blackout0802/portal）の docs/DESIGN.md の 6。
// Hub が署名したチケット（Ed25519・60秒）を受け取り口 public/sso.php で確かめ、パスワードを聞かずにログインする。
// state（受け取り口で作り、この端末のセッションに覚えた合言葉）は1回だけ使える。チケットの使い回しと、ほかの人のチケットを送りつけるログインを防ぐ。
// PHP 7.4 でも動く書き方にする（CI の unit が 7.4 でも流れる）。

const SSO_STATE_SECONDS = 600; // Hub へ行って戻るまでの時間

// 受け取り口（public/sso.php）は bootstrap・auth・sso だけを読むので、一本化（sso_user_for）で使う変更の履歴（audit_log）をここで読む。
// v1.125.0 では読んでいなかったため、Hub から入ると名前・権限をそろえるところで止まり、だれも Hub から入れなかった（v1.125.1 で直した）
require_once __DIR__ . '/audit.php';

/** 設定（portal_url・portal_app_id・portal_pubkey）。テストでは $GLOBALS['SSO_CFG'] で上書きできる */
function sso_cfg(string $key): string
{
    return (string)($GLOBALS['SSO_CFG'][$key] ?? cfg($key, ''));
}

/** Hub から自動で入る仕組みを使えるか（Hub の URL と、確かめる鍵があり、PHP に sodium がある） */
function sso_on(): bool
{
    return function_exists('sodium_crypto_sign_verify_detached')
        && portal_url_ok()
        && strlen((string)base64_decode(sso_cfg('portal_pubkey'), true)) === 32;
}

/**
 * Hub の段階6: この人は、ふつうのログイン（パスワード）を使えず、Hub から入るか。
 * Hub から一度でも入った人（portal_linked_at）だけ。管理者は、Hub が止まったときのために、ふつうのログインも使える。
 * Hub の仕組みが使えない（sso_on が false）ときと、設定 portal_only が false のときは、だれも止めない（入れなくならないように）
 */
function portal_only(array $u): bool
{
    return (bool)($GLOBALS['SSO_CFG']['portal_only'] ?? cfg('portal_only', true)) && sso_on() && !is_admin($u) && ($u['role'] ?? '') !== 'family' && (string)($u['portal_linked_at'] ?? '') !== '';
}

/** http の Hub を許すか（手元の確かめ用の設定 portal_allow_http。テストでは $GLOBALS['SSO_CFG'] で上書きできる） */
function sso_allow_http(): bool
{
    return (bool)($GLOBALS['SSO_CFG']['portal_allow_http'] ?? cfg('portal_allow_http', false));
}

/** Hub の URL が正しい形か（http は手元の確かめ用 portal_allow_http のときだけ） */
function portal_url_ok(): bool
{
    return (bool)preg_match(sso_allow_http() ? '~^https?://[^\s"\'<>?#]+/$~' : '~^https://[^\s"\'<>?#]+/$~', sso_cfg('portal_url'));
}

/**
 * 上の帯の「アプリ」: Hub へ戻るリンクと、ほかのアプリへ移るリンク（設定 portal_apps）。このアプリ自身（portal_app_id）は除く。
 * 経理のアプリ（for = accounting）は、Hub で経理か管理者の人（users.portal_acc。Hub から入るたびに覚える）だけ。
 * リンクを出すだけで、開いた先では、それぞれのアプリと Hub が確かめる。Hub の URL が正しくなければ null（メニューごと出さない）。
 * 家族のアカウントは、Hub を使わないので null。（パスワード管理アプリの portal_nav と同じ決まり。直すときは両方とも）
 */
function portal_nav(array $u): ?array
{
    if (!portal_url_ok() || ($u['role'] ?? '') === 'family') {
        return null;
    }
    $re = sso_allow_http() ? '~^https?://[^\s"\'<>]+$~' : '~^https://[^\s"\'<>]+$~';
    $apps = [];
    foreach ((array)($GLOBALS['SSO_CFG']['portal_apps'] ?? cfg('portal_apps', [])) as $a) {
        if (!is_array($a) || !is_string($a['id'] ?? null) || !is_string($a['name'] ?? null) || $a['id'] === sso_cfg('portal_app_id')) {
            continue;
        }
        $acc = ($a['for'] ?? 'all') === 'accounting';
        if ($acc && (int)($u['portal_acc'] ?? 0) !== 1) {
            continue;
        }
        $href = (string)($a['sso'] ?? ($a['url'] ?? ''));
        if (!preg_match($re, $href)) {
            continue;
        }
        $apps[] = ['id' => $a['id'], 'name' => $a['name'], 'href' => $href, 'accounting' => $acc];
    }
    return ['portal' => sso_cfg('portal_url'), 'apps' => $apps];
}

/**
 * Hub のチケットを確かめて、中身を返す。正しくなければ null（理由は $why: invalid | expired）。
 * 形: v1.<中身 base64url>.<署名 base64url>。署名は Ed25519 で「portal-ticket-v1.<中身>」に。
 * （この関数は、パスワード管理アプリにも同じものがある。直すときは両方とも）
 */
function portal_ticket_verify(string $ticket, string $pubB64, string $aud, int $now, ?string &$why = null): ?array
{
    $why = 'invalid';
    $pk = base64_decode($pubB64, true);
    $p = explode('.', $ticket);
    if (!is_string($pk) || strlen($pk) !== 32 || strlen($ticket) > 4000 || count($p) !== 3 || $p[0] !== 'v1') {
        return null;
    }
    $sig = base64_decode(strtr($p[2], '-_', '+/'), true);
    if (!is_string($sig) || strlen($sig) !== 64) {
        return null;
    }
    try {
        if (!sodium_crypto_sign_verify_detached($sig, 'portal-ticket-v1.' . $p[1], $pk)) {
            return null;
        }
    } catch (Throwable $e) {
        return null;
    }
    $d = json_decode((string)base64_decode(strtr($p[1], '-_', '+/'), true), true);
    if (!is_array($d) || ($d['v'] ?? null) !== 1 || ($d['iss'] ?? null) !== 'portal' || ($d['aud'] ?? null) !== $aud
        || !is_int($d['iat'] ?? null) || !is_int($d['exp'] ?? null) || !is_string($d['email'] ?? null) || !is_string($d['state'] ?? null)) {
        return null;
    }
    if ($d['exp'] < $now || $d['iat'] > $now + 30 || $d['exp'] - $d['iat'] > 120) {
        $why = 'expired';
        return null;
    }
    $why = '';
    return $d;
}

/** 受け取り口（GET）: state を作ってセッションに覚え、Hub へ移る URL を返す */
function sso_start(): string
{
    session_boot();
    $state = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    $_SESSION['sso_state'] = ['v' => $state, 'at' => time()];
    return sso_cfg('portal_url') . 'sso.php?app=' . rawurlencode(sso_cfg('portal_app_id')) . '&state=' . rawurlencode($state);
}

/**
 * 受け取り口（POST）: チケットを確かめて、ログインする。
 * @return string '' ならログインした。ほかは理由: invalid | expired | nouser | stopped | family | off
 */
function sso_receive(string $ticket): string
{
    if (!sso_on()) {
        return 'off';
    }
    session_boot();
    $st = $_SESSION['sso_state'] ?? null;
    unset($_SESSION['sso_state']); // 合っても合わなくても、1回で使えなくする
    $d = portal_ticket_verify($ticket, sso_cfg('portal_pubkey'), sso_cfg('portal_app_id'), time(), $why);
    if (!$d) {
        return $why;
    }
    if (!is_array($st) || !is_string($st['v'] ?? null) || time() - (int)($st['at'] ?? 0) > SSO_STATE_SECONDS || !hash_equals($st['v'], $d['state'])) {
        return 'expired';
    }
    $email = strtolower(trim($d['email']));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
        return 'nouser'; // メールの形のときだけ（users.email は190文字まで）
    }
    $u = sso_user_for($email, $d);
    if (is_string($u)) {
        return $u;
    }
    // 上の帯の「アプリ」で、経理のアプリを出すか（Hub の一覧と同じく、経理か管理者）。入るたびに、Hub の今の値にそろえる
    // portal_linked_at: Hub から初めて入った日時（この人は、次からふつうのログインを使えない。portal_only）
    q('UPDATE users SET portal_acc = ?, portal_linked_at = COALESCE(portal_linked_at, ?) WHERE id = ?', [(($d['accounting'] ?? false) === true || ($d['admin'] ?? false) === true) ? 1 : 0, now_str(), $u['id']]);
    login_start($u);
    // あとで Hub に「今も使えるか」を聞き直すため（sso_hub_revoked）。サーバーのセッションにだけ置く。画面・記録には出さない
    $_SESSION['hub_t'] = $ticket;
    $_SESSION['hub_chk'] = time();
    return '';
}

/** チケットの名前（表示名）。空・長すぎるときは、メールの @ の前（users.name は60文字まで） */
function sso_ticket_name(array $d, string $email): string
{
    $n = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string)($d['name'] ?? '')));
    if ($n !== '' && mb_strlen($n) <= 60) {
        return $n;
    }
    $at = strstr($email, '@', true);
    return mb_substr($at !== false && $at !== '' ? $at : $email, 0, 60);
}

/**
 * アカウントを Hub に一本化する（2026-12-02 ユーザーの指示「スケジュール管理と請求書のアカウントも、Hub に一本化して」。Hub の docs/DESIGN.md の 12。勤務表ツクールと同じ形）。
 * Hub の人に当たる利用者を返す。いなければ作る。役割（Hub の管理者 → 管理者、ほかは一般）と表示名は、入るたびに Hub にそろえる。
 * 家族のアカウントは、Hub と結びつけない（持ち主が管理する）。
 * @return array|string 利用者（users の行）。入れないときは理由: stopped（このアプリで止めた） | family（家族のアカウントのメール）
 */
function sso_user_for(string $email, array $d)
{
    $role = ($d['admin'] ?? null) === true ? 'admin' : 'member';
    $name = sso_ticket_name($d, $email);
    $u = row('SELECT * FROM users WHERE email = ?', [$email]);
    if (!$u) {
        try {
            // パスワードは、だれも知らない値（ふつうのログインでは入れない。要るときは、管理者が「パスワードをリセット」で付ける）
            $id = create_user($name, $email, bin2hex(random_bytes(32)), $role);
            audit_log('user', 'add', $name, $name, 'Hub から初めて入ったので追加（権限: ' . ($role === 'admin' ? '管理者' : '一般') . '）');
        } catch (PDOException $e) {
            // 同じ人が同時に2回入ってきたとき（メールは重ならない）は、先に作られた方を使う
        }
        $u = row('SELECT * FROM users WHERE email = ?', [$email]);
        if (!$u) {
            return 'nouser';
        }
        if (isset($id)) {
            return $u;
        }
    }
    if ($u['role'] === 'family') {
        return 'family';
    }
    if ((int)$u['active'] !== 1) {
        return 'stopped';
    }
    $ch = [];
    if ($u['role'] !== $role) {
        $ch[] = '権限 ' . ($u['role'] === 'admin' ? '管理者' : '一般') . ' → ' . ($role === 'admin' ? '管理者' : '一般');
    }
    if ($u['name'] !== $name) {
        $ch[] = '名前「' . $u['name'] . '」→「' . $name . '」';
    }
    if ($ch) {
        q('UPDATE users SET role = ?, name = ? WHERE id = ?', [$role, $name, $u['id']]);
        audit_log('user', 'update', $name, $name, 'Hub に合わせた：' . implode('／', $ch));
        $u['role'] = $role;
        $u['name'] = $name;
    }
    return $u;
}

/** Hub に聞き直す間隔（秒）。設定 portal_recheck_seconds で変えられる（試験用） */
function sso_recheck_seconds(): int
{
    $v = $GLOBALS['SSO_CFG']['portal_recheck_seconds'] ?? cfg('portal_recheck_seconds', 300);
    return is_int($v) && $v >= 0 ? $v : 300;
}

/**
 * Hub から入った人が、Hub で止められた・外されたか（2026-12-02。Hub の docs/DESIGN.md の 11。請求書・勤務表ツクールの sso_hub_revoked と同じ）。
 * current_user から呼ぶ。前に聞いてから5分経っていたら、Hub の sso_check.php に、ログインのときのチケットを送って聞く。
 * true を返したら、呼んだ側がログインを終える。Hub が答えないときは false（今までどおり使える。Hub が止まっても仕事を止めない）。
 * ふつうのログインの人・この版より前に Hub から入ったまま（チケットを覚えていない）の人は聞かない。
 */
function sso_hub_revoked(): bool
{
    $t = $_SESSION['hub_t'] ?? null;
    if (!is_string($t) || $t === '' || !sso_on()) {
        return false;
    }
    if (time() - (int)($_SESSION['hub_chk'] ?? 0) < sso_recheck_seconds()) {
        return false;
    }
    $_SESSION['hub_chk'] = time(); // 先に書く（同時に来た要求が、続けて聞かないように）
    return sso_hub_allowed($t) === false;
}

/**
 * Hub の sso_check.php に聞く。@return ?bool true = 使える、false = 使えない、null = 分からない（Hub が答えない・形が違う）
 * （請求書の sso_hub_allowed と同じ聞き方。直すときは、Hub の決まりと一緒に）
 */
function sso_hub_allowed(string $ticket): ?bool
{
    $url = sso_cfg('portal_url') . 'sso_check.php';
    $body = http_build_query(['ticket' => $ticket]);
    $out = false;
    $code = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (sso_allow_http() ? CURLPROTO_HTTP : 0)]);
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $body, 'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0]]);
        $out = @file_get_contents($url, false, $ctx);
        $code = preg_match('~^HTTP/\S+ (\d{3})~', (string)($http_response_header[0] ?? ''), $m) ? (int)$m[1] : 0;
    }
    $j = is_string($out) && $code === 200 ? json_decode($out, true) : null;
    if (!is_array($j) || ($j['ok'] ?? null) !== true || !is_bool($j['allowed'] ?? null)) {
        error_log('[schedule] hub check: no answer (' . $code . ')');
        return null;
    }
    return $j['allowed'];
}
