<?php
/**
 * /var/www/fileapp/paths.php — パス閉じ込め(最重要)とファイルシステム補助。
 *
 * 全ての読み書きは base(=/home/<user>/public_html 等)配下に realpath で閉じ込める。
 * base の決定(user_base)と、既存/新規パスの安全解決(safe_existing/safe_new)、
 * symlink を辿らない再帰削除(rrmdir)。
 */

declare(strict_types=1);

/**
 * ユーザの base(閉じ込め先)を決めて realpath で返す。
 *  1) user_bases[user] があればその絶対パス
 *  2) fixed_base があれば全員そこ(単一サーバ/管理用)
 *  3) 既定: home_base/<user>/subdir(各自の public_html)
 * どの場合も safe_* が base 配下へ閉じ込めるので範囲は base に限定される。
 */
function user_base(array $CONFIG, string $user): string {
    if (!empty($CONFIG['user_bases'][$user])) {
        $base = $CONFIG['user_bases'][$user];
    } elseif (!empty($CONFIG['fixed_base'])) {
        $base = $CONFIG['fixed_base'];
    } else {
        // usernameがパスの一部になるので厳格チェック
        if (!preg_match('/^[a-z0-9_][a-z0-9_-]{0,31}$/i', $user)) {
            http_response_code(400); exit('bad user');
        }
        $base = $CONFIG['home_base'] . '/' . $user . '/' . $CONFIG['subdir'];
    }
    $rp = realpath($base);
    if ($rp === false) { http_response_code(500); exit('base not found'); }
    // 安全弁: ベースをファイルシステムのルートにはさせない(全ファイル開放の防止)。
    if ($rp === '' || $rp === '/') { http_response_code(500); exit('base must not be the filesystem root'); }
    return $rp;
}

/** 既存ファイル/ディレクトリの安全な解決。base配下でなければ即拒否。 */
function safe_existing(string $base, string $rel): string {
    $target = realpath($base . '/' . ltrim($rel, '/'));
    if ($target === false) { http_response_code(404); exit('not found'); }
    if ($target !== $base && strpos($target, $base . DIRECTORY_SEPARATOR) !== 0) {
        http_response_code(403); exit('out of scope');
    }
    return $target;
}

/**
 * 新規作成/保存用。親dirは既存でbase配下、basenameは安全な名前のみ。
 * 親dirは realpath で base 配下か検証(親経由のsymlink脱出を防ぐ)。
 * さらに最終ターゲット自体が既存symlinkなら拒否(symlink書込脱出の封じ)。
 */
function safe_new(string $base, string $rel): string {
    $rel = ltrim($rel, '/');
    if ($rel === '' || strpos($rel, "\0") !== false) { http_response_code(400); exit('bad path'); }
    $dir = dirname($rel);
    $name = basename($rel);
    if (!preg_match('/^[^\/\\\\\x00]{1,255}$/', $name) || $name === '.' || $name === '..') {
        http_response_code(400); exit('bad filename');
    }
    $parentAbs = ($dir === '.' || $dir === '') ? $base : realpath($base . '/' . $dir);
    if ($parentAbs === false) { http_response_code(404); exit('dir not found'); }
    if ($parentAbs !== $base && strpos($parentAbs, $base . DIRECTORY_SEPARATOR) !== 0) {
        http_response_code(403); exit('out of scope');
    }
    $target = $parentAbs . '/' . $name;
    // 既存ターゲットが symlink なら辿らせない(symlink書込脱出の封じ)
    if (is_link($target)) { http_response_code(403); exit('refuse to follow symlink'); }
    return $target;
}

/**
 * 再帰削除。symlink は辿らず(リンク自体をunlink)、実ディレクトリだけ降りて消す。
 * 呼び出し側で $path が base 配下であることを保証すること。open_basedir も多層で効く。
 */
function rrmdir(string $path): bool {
    if (is_link($path)) { return unlink($path); }        // symlinkは中身を辿らない
    if (is_dir($path)) {
        foreach (scandir($path) as $e) {
            if ($e === '.' || $e === '..') continue;
            if (!rrmdir($path . '/' . $e)) return false;
        }
        return rmdir($path);
    }
    return unlink($path);
}
