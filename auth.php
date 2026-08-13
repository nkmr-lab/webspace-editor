<?php
/**
 * auth.php — Google OIDC manual flow (login / callback) and the HTTP fetch it needs.
 *
 * Deny-by-default gate: only a valid session (Google-verified & whitelisted) may pass;
 * everything except login/oauth_callback is rejected. Confinement (base) lives in paths.php.
 * base_url() is in util.php.
 */

declare(strict_types=1);

/** Redirect to login if no authenticated session; otherwise return [user, email]. */
function require_auth(array $CONFIG): array {
    if (empty($_SESSION['user']) || empty($_SESSION['email'])) {
        header('Location: ' . base_url() . '/?action=login');
        exit;
    }
    return ['user' => $_SESSION['user'], 'email' => $_SESSION['email']];
}

function do_login(array $CONFIG): void {
    $state = bin2hex(random_bytes(16));
    // モバイルは ?action=login を投機的に複数回叩くことがある。毎回上書きすると
    // Google から戻る state と食い違って bad state になるので、直近5個を保持しどれか一致でOKにする。
    $states = $_SESSION['oauth_states'] ?? [];
    $states[] = $state;
    $_SESSION['oauth_states'] = array_slice($states, -5);
    $params = http_build_query([
        'client_id' => $CONFIG['google_client_id'],
        'redirect_uri' => $CONFIG['redirect_uri'],
        'response_type' => 'code',
        'scope' => 'openid email',
        'state' => $state,
        'prompt' => 'select_account',
    ]);
    header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $params);
    exit;
}

function do_oauth_callback(array $CONFIG): void {
    // state検証(CSRF)。直近保持したstateのどれかに一致すればOK(モバイルの二重login対策)。
    $state = $_GET['state'] ?? '';
    $hadStates = !empty($_SESSION['oauth_states']);
    $valid = false;
    foreach ($_SESSION['oauth_states'] ?? [] as $s) {
        if (hash_equals($s, $state)) { $valid = true; break; }
    }
    if (!$valid) {
        if ($hadStates) {
            // sessionは生きてるがstate不一致(二重login競合など)→ loginからやり直し
            header('Location: ' . base_url() . '/?action=login'); exit;
        }
        // stateが1つも無い=Cookie未保持。ループさせず明確に案内。
        http_response_code(400);
        exit('セッションを確認できませんでした。ブラウザのCookieを有効にして、もう一度ログインしてください。');
    }
    unset($_SESSION['oauth_states']);
    $code = $_GET['code'] ?? '';
    if ($code === '') { http_response_code(400); exit('no code'); }

    // codeをtokenに交換
    $tok = http_post('https://oauth2.googleapis.com/token', [
        'code' => $code,
        'client_id' => $CONFIG['google_client_id'],
        'client_secret' => $CONFIG['google_client_secret'],
        'redirect_uri' => $CONFIG['redirect_uri'],
        'grant_type' => 'authorization_code',
    ]);
    $tok = json_decode($tok, true);
    if (empty($tok['access_token'])) { http_response_code(401); exit('token error'); }

    // userinfoで検証済みemail取得
    $ui = http_get('https://openidconnect.googleapis.com/v1/userinfo', $tok['access_token']);
    $ui = json_decode($ui, true);
    $email = strtolower(trim($ui['email'] ?? ''));
    $verified = $ui['email_verified'] ?? false;
    if ($email === '' || !$verified) { http_response_code(403); exit('email not verified'); }

    // ホワイトリスト照合 → username確定
    $map = $CONFIG['allowed_emails'];
    if (!isset($map[$email])) {
        http_response_code(403);
        exit('このアカウント(' . htmlspecialchars($email) . ')は許可されていません。');
    }
    $user = $map[$email];

    session_regenerate_id(true);
    $_SESSION['email'] = $email;
    $_SESSION['user'] = $user;
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    header('Location: ' . base_url() . '/');
    exit;
}

/** application/x-www-form-urlencoded POST (OIDC token exchange). Returns body string. */
function http_post(string $url, array $data): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $r = curl_exec($ch); curl_close($ch);
    return $r === false ? '' : $r;
}

/** Bearer GET (OIDC userinfo). Returns body string. */
function http_get(string $url, string $bearer): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $bearer],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $r = curl_exec($ch); curl_close($ch);
    return $r === false ? '' : $r;
}
