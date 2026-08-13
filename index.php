<?php
/**
 * file.nkmr.io - 最小・セキュアなWebファイルエディタ
 * 方針: Google認証必須(未認証は全拒否) → 認証済みユーザは自分の public_html だけを
 *       realpath閉じ込めで 一覧/編集/アップロード/DL できる。
 *
 * セキュリティ中核:
 *  - 認証ゲート: 有効セッション(Google認証済&ホワイトリスト)以外は login/callback 以外全拒否
 *  - パス閉じ込め: realpath()で解決し、必ず base(=/home/<user>/public_html)配下か検証。
 *                 新規ファイルは「親dirのrealpath ∈ base」+ basenameで合成。シンボリックリンク脱出も realpath で防ぐ。
 *  - CSRF: 書き込み系(save/upload/mkdir/delete)はトークン必須
 *  - セッション: HttpOnly+Secure+SameSite、ログイン時 regenerate
 */

declare(strict_types=1);

$CONFIG = require '/etc/fileapp/config.php';

// ---- 共通部品(関数定義のみ・副作用なし)。詳細は各ファイル冒頭のコメント参照。 ----
require __DIR__ . '/util.php';    // base_url / json_out / check_csrf / raw_mime
require __DIR__ . '/openai.php';  // OpenAI Responses 共有アダプタ
require __DIR__ . '/auth.php';    // Google OIDC(login/callback) + http_post/http_get
require __DIR__ . '/paths.php';   // パス閉じ込め user_base/safe_*/rrmdir
require __DIR__ . '/ai.php';      // 一発AI(🤖) + 利用量DB(usage) + AI_USAGE_DIR

// ---- セッション(堅め) ----
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => 'file.nkmr.io',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_name('FILEAPP');
session_start();

$action = $_GET['action'] ?? 'app';

// ================= ルーティング =================
if ($action === 'login') { do_login($CONFIG); }
if ($action === 'oauth_callback') { do_oauth_callback($CONFIG); }
if ($action === 'logout') { $_SESSION = []; session_destroy(); header('Location: ' . base_url() . '/?action=login'); exit; }

// --- ここより下は全て認証必須 ---
$auth = require_auth($CONFIG);
$base = user_base($CONFIG, $auth['user']);

// AI生成機能(🤖 提案/編集)の可否。hint_only に載っている人は「🔎 AIヒント」のみ許可(初学者向け)。
$ai_gen_allowed = !in_array($auth['user'], $CONFIG['ai_hint_only_users'] ?? [], true);

// 多層防御: 認証済み以降のデータ操作は「本人の base + アップロード用tmp」だけに
// open_basedir を実時間で絞る。パス閉じ込め(safe_*)にバグがあっても他人のhomeへ届かない。
// セッションはこれ以降変更しない(csrfは読むだけ)ので、書込を確定させてから絞る。
session_write_close();
// 許可: 本人のbase / 自分のコードdir(ui.php include用) / アップロードtmp / AI利用量DB
// AI_USAGE_DIR は ai.php で定義済み(open_basedir にも含める)。
@ini_set('open_basedir', $base . PATH_SEPARATOR . __DIR__ . PATH_SEPARATOR . sys_get_temp_dir() . PATH_SEPARATOR . '/tmp' . PATH_SEPARATOR . AI_USAGE_DIR);

switch ($action) {
    case 'list':
        $rel = $_GET['path'] ?? '';
        $dir = $rel === '' ? $base : safe_existing($base, $rel);
        if (!is_dir($dir)) { http_response_code(400); exit('not a dir'); }
        $items = [];
        foreach (scandir($dir) as $f) {
            if ($f === '.' || $f === '..') continue;
            $full = $dir . '/' . $f;
            $items[] = [
                'name' => $f,
                'is_dir' => is_dir($full),
                'size' => is_file($full) ? filesize($full) : 0,
                'mtime' => filemtime($full),
                'perms' => substr(sprintf('%o', fileperms($full)), -3),
            ];
        }
        json_out(['base_user' => $auth['user'], 'base' => $base, 'path' => $rel, 'items' => $items, 'csrf' => $_SESSION['csrf']]);

    case 'read':
        $f = safe_existing($base, $_GET['path'] ?? '');
        if (!is_file($f)) { http_response_code(400); exit('not a file'); }
        if (filesize($f) > 5 * 1024 * 1024) { http_response_code(413); exit('too large to edit'); }
        header('Content-Type: text/plain; charset=utf-8');
        readfile($f);
        exit;

    case 'save':
        check_csrf();
        $target = safe_new($base, $_POST['path'] ?? '');
        $content = $_POST['content'] ?? '';
        if (file_put_contents($target, $content) === false) { http_response_code(500); exit('write failed'); }
        json_out(['ok' => true]);

    case 'upload':
        check_csrf();
        if (empty($_FILES['file'])) { http_response_code(400); exit('no file'); }
        $reldir = $_POST['path'] ?? '';
        $name = basename($_FILES['file']['name']);
        $target = safe_new($base, ($reldir === '' ? '' : $reldir . '/') . $name);
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $target)) { http_response_code(500); exit('upload failed'); }
        json_out(['ok' => true, 'name' => $name]);

    case 'download':
        $f = safe_existing($base, $_GET['path'] ?? '');
        if (!is_file($f)) { http_response_code(404); exit('not found'); }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . rawurlencode(basename($f)) . '"');
        readfile($f);
        exit;

    case 'raw':
        // プレビュー用にインラインでファイル配信。SVG等のスクリプト実行を封じるため sandbox CSP。
        $f = safe_existing($base, $_GET['path'] ?? '');
        if (!is_file($f)) { http_response_code(404); exit('not found'); }
        // SVG/HTML内スクリプト実行を封じる(script-src 'none')。PDF/画像/動画の表示は許可。
        header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; script-src 'none'; object-src 'none'");
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . raw_mime($f));
        header('Content-Length: ' . filesize($f));
        readfile($f);
        exit;

    case 'search':
        $q = trim((string)($_GET['q'] ?? ''));
        $mode = ($_GET['mode'] ?? 'name') === 'content' ? 'content' : 'name';
        if (mb_strlen($q) < 2) { json_out(['results' => [], 'note' => '2文字以上で検索']); }
        $skip = ['node_modules', '.git', 'vendor', '.cache'];
        $results = []; $scanned = 0; $capped = false;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                    function ($cur) use ($skip) {
                        if ($cur->isDir()) {
                            if ($cur->isLink()) return false;              // symlink dirへは潜らない
                            if (in_array($cur->getFilename(), $skip)) return false;
                        }
                        return true;
                    }
                ), RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if (++$scanned > 8000) { $capped = true; break; }
                if (!$file->isFile()) continue;
                $rel = str_replace('\\', '/', ltrim(substr($file->getPathname(), strlen($base)), '/'));
                if ($mode === 'name') {
                    if (mb_stripos($file->getFilename(), $q) !== false) {
                        $results[] = ['path' => $rel];
                    }
                } else {
                    if ($file->getSize() > 1024 * 1024) continue;          // 1MB超はスキップ
                    $content = @file_get_contents($file->getPathname());
                    if ($content === false || strpos($content, "\0") !== false) continue; // バイナリ除外
                    if (mb_stripos($content, $q) === false) continue;
                    $lineno = 0; $snippet = '';
                    foreach (explode("\n", $content) as $i => $ln) {
                        if (mb_stripos($ln, $q) !== false) { $lineno = $i + 1; $snippet = mb_substr(trim($ln), 0, 140); break; }
                    }
                    $results[] = ['path' => $rel, 'line' => $lineno, 'snippet' => $snippet];
                }
                if (count($results) >= 200) { $capped = true; break; }
            }
        } catch (Throwable $e) { /* 走査中の権限/IOエラーは無視して部分結果を返す */ }
        json_out(['results' => $results, 'capped' => $capped, 'mode' => $mode]);

    case 'mkdir':
        check_csrf();
        $target = safe_new($base, $_POST['path'] ?? '');
        if (file_exists($target)) { http_response_code(409); exit('already exists'); }
        if (!mkdir($target, 0755)) { http_response_code(500); exit('mkdir failed'); }
        json_out(['ok' => true]);

    case 'delete':
        check_csrf();
        // safe_existing は realpath 解決するので、base外へ脱出する symlink は自動的に404/403。
        $target = safe_existing($base, $_POST['path'] ?? '');
        if ($target === $base) { http_response_code(403); exit('cannot delete base'); }
        if (is_dir($target) && !is_link($target)) {
            // フォルダは中身ごと再帰削除(symlinkは辿らない)
            if (!rrmdir($target)) { http_response_code(500); exit('delete failed'); }
        } else {
            if (!unlink($target)) { http_response_code(500); exit('delete failed'); }
        }
        json_out(['ok' => true]);

    case 'rename':
        check_csrf();
        $from = safe_existing($base, $_POST['from'] ?? '');
        if ($from === $base) { http_response_code(403); exit('cannot rename base'); }
        $to = safe_new($base, $_POST['to'] ?? '');
        if (file_exists($to)) { http_response_code(409); exit('destination exists'); }
        if (!rename($from, $to)) { http_response_code(500); exit('rename failed'); }
        json_out(['ok' => true]);

    case 'chmod':
        check_csrf();
        $target = safe_existing($base, $_POST['path'] ?? '');
        $m = $_POST['mode'] ?? '';
        // 3桁の8進数のみ許可。setuid/setgid/sticky等の特殊ビットは付けさせない(0777でマスク)。
        if (!preg_match('/^[0-7]{3}$/', $m)) { http_response_code(400); exit('bad mode (例: 755)'); }
        $mode = octdec($m) & 0777;
        if (!chmod($target, $mode)) { http_response_code(500); exit('chmod failed'); }
        json_out(['ok' => true, 'perms' => $m]);

    case 'ai':
        check_csrf();
        if (!$ai_gen_allowed) { json_out(['error' => 'このアカウントでは生成AIは使えません。「🔎 AIヒント」を使ってください。']); }
        if (empty($CONFIG['openai_api_key'])) { json_out(['error' => 'AI未設定です(サーバに openai_api_key が未登録)']); }
        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body)) { http_response_code(400); exit('bad json'); }

        // モデル選択(許可リスト内のみ)
        $models = ai_models($CONFIG);
        $mkey = $body['model_key'] ?? 'mini';
        $model = $models[$mkey] ?? $models['mini'];

        // per-user 日次トークン上限
        $cap = (int)($CONFIG['ai_daily_token_cap'] ?? 100000);
        try { $db = ai_db(); } catch (Throwable $e) { http_response_code(500); exit('usage db error'); }
        $used = ai_used_today($db, $auth['user']);
        if ($used >= $cap) {
            json_out(['error' => "本日のAI利用上限に達しました($used/$cap トークン)。明日また使えます。"]);
        }

        // メッセージ組み立て: system(サーバ固定) + 現在ファイル文脈 + 会話履歴(client由来のsystemは除去)
        $messages = [['role'=>'system','content'=>ai_system_prompt($auth['user'])]];
        if (!empty($body['current_file']['path'])) {
            $cf = $body['current_file'];
            $messages[] = ['role'=>'system','content'=>"現在ユーザーが開いているファイル: {$cf['path']}\n----\n" . (string)($cf['content'] ?? '')];
        }
        foreach (($body['messages'] ?? []) as $m) {
            if (!is_array($m) || ($m['role'] ?? '') === 'system') continue;
            $messages[] = $m;
        }

        $res = ai_openai_call($CONFIG, $model, $messages);
        if (!$res['ok']) { json_out(['error' => $res['error']]); }
        $tokens = (int)$res['tokens'];
        if ($tokens > 0) { ai_add_usage($db, $auth['user'], $tokens); }
        json_out([
            'message' => $res['message'],   // assistant message(content と tool_calls)
            'model'   => $model,
            'usage'   => ['today' => $used + $tokens, 'cap' => $cap, 'this_call' => $tokens],
        ]);

    case 'aicheck':
        // 学習用: AIが問題点を「ヒント」で指摘(答えは言わない)。行ごとの注釈をJSONで返す。
        check_csrf();
        if (empty($CONFIG['openai_api_key'])) { json_out(['error' => 'AI未設定です']); }
        $body = json_decode(file_get_contents('php://input'), true);
        $content = (string)($body['content'] ?? '');
        $filename = (string)($body['filename'] ?? 'file');
        if (trim($content) === '') { json_out(['issues' => []]); }

        $cap = (int)($CONFIG['ai_daily_token_cap'] ?? 100000);
        try { $db = ai_db(); } catch (Throwable $e) { json_out(['error' => 'usage db error']); }
        if (ai_used_today($db, $auth['user']) >= $cap) { json_out(['error' => '本日のAI利用上限に達しました。']); }

        $models = ai_models($CONFIG);
        $model = $models['mini'] ?? 'gpt-4o-mini';

        $numbered = '';
        foreach (explode("\n", $content) as $i => $l) { $numbered .= ($i + 1) . "\t" . $l . "\n"; }

        $sys = "あなたは学習支援の先生です。学生のPHPコードを見て、次を『指摘/可視化』します。答え(修正後の完成コード)は書かず、学生が自分で気づけるようにします。"
             . "(1) 文法(パース)エラー・よくあるバグ・危険な書き方 → どの行に・どんな問題かを短いヒントや問いかけで示す。"
             . "(2) 変数を埋め込んで組み立てるSQL や、echo/print・手組みのJSON/HTML などの出力 → 『実際に送られる/出力される文字列』を、(a)ふつうの入力例 と (b)クォートや < > & 日本語 等きわどい入力例 の2つについて ``` のコードブロックで展開して見せる(壊れる/注入・混入する様子が結果から分かるように)。"
             . "hint は Markdown可。プレースホルダ(bind)や json_encode / htmlspecialchars 等で適切に処理済みの箇所は展開不要。指摘も展開対象も無ければ issues は空配列。"
             . "severity は、実行を止める致命的なもの(文法エラー等)だけ \"error\"、それ以外(バグの気づき・展開・注意)は \"warn\" か \"info\"。"
             . "厳密なJSONだけを返す: {\"issues\":[{\"line\":整数, \"hint\":\"Markdown可の短い説明/展開(答えの完成コードは書かない)\", \"severity\":\"error|warn|info\"}]}";
        $usr = "ファイル名: {$filename}\n各行は「行番号<TAB>コード」の形式です。\n----\n{$numbered}";

        $res = ai_openai_plain($CONFIG, $model, [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user',   'content' => $usr],
        ]);
        if (!$res['ok']) { json_out(['error' => $res['error']]); }
        $tokens = (int)$res['tokens'];
        if ($tokens > 0) { ai_add_usage($db, $auth['user'], $tokens); }

        $parsed = json_decode(($res['text'] ?? '') ?: '{}', true);
        $issues = is_array($parsed['issues'] ?? null) ? $parsed['issues'] : [];
        $clean = [];
        foreach ($issues as $it) {
            $ln = (int)($it['line'] ?? 0);
            if ($ln < 1) continue;
            $sev = in_array(($it['severity'] ?? ''), ['error', 'warn', 'info'], true) ? $it['severity'] : 'info';
            $clean[] = ['line' => $ln, 'hint' => (string)($it['hint'] ?? ''), 'severity' => $sev];
        }
        json_out(['issues' => $clean, 'usage' => ['today' => ai_used_today($db, $auth['user']), 'cap' => $cap]]);

    case 'sqlcheck':
        // 学習用「出力プレビュー」: SQLの展開結果や echo/JSON など実際の出力を、例入力で見せて気づかせる。
        check_csrf();
        if (empty($CONFIG['openai_api_key'])) { json_out(['error' => 'AI未設定です']); }
        $body = json_decode(file_get_contents('php://input'), true);
        $content = (string)($body['content'] ?? '');
        $filename = (string)($body['filename'] ?? 'file');
        if (trim($content) === '') { json_out(['issues' => []]); }

        $cap = (int)($CONFIG['ai_daily_token_cap'] ?? 100000);
        try { $db = ai_db(); } catch (Throwable $e) { json_out(['error' => 'usage db error']); }
        if (ai_used_today($db, $auth['user']) >= $cap) { json_out(['error' => '本日のAI利用上限に達しました。']); }

        $models = ai_models($CONFIG);
        $model = $models['mini'] ?? 'gpt-4o-mini';
        $numbered = '';
        foreach (explode("\n", $content) as $i => $l) { $numbered .= ($i + 1) . "\t" . $l . "\n"; }

        $sys = "あなたはPHPコードが『実際に何を出力/生成するか』を、具体例で可視化する補助ツールです。次の2種類を対象にします。"
             . "(A) 変数展開・文字列連結で組み立てるSQL → データベースへ送られるSQL文字列の展開結果。"
             . "(B) echo / print / printf や、手組みのJSON・HTMLなど、クライアントへ送られる出力 → 実際に出力される文字列。"
             . "各対象について hint(Markdown)に、まず (1)ふつうの入力例での結果、続けて (2)クォート・< > & ・日本語 などきわどい入力例での結果 を、それぞれ ``` のコードブロックで示してください。"
             . "説教はせず、結果を並べて見せて学生自身に気づかせます(JSONが壊れて無効になる/HTMLが崩れる・エスケープされない等が、結果を見れば分かるように)。文章の補足は多くて1行。完成コードは書かない。"
             . "プレースホルダ(bind)や json_encode / htmlspecialchars 等で適切に処理され問題が起きない箇所は含めない。対象が無ければ空配列。"
             . "severity は、きわどい入力で壊れる/注入・混入するものは \"error\"、それ以外は \"info\"。"
             . "厳密なJSONだけを返す: {\"issues\":[{\"line\":整数, \"hint\":\"Markdown。結果のコードブロックが中心\", \"severity\":\"error|warn|info\"}]}";
        $usr = "ファイル名: {$filename}\n各行は「行番号<TAB>コード」の形式です。\n----\n{$numbered}";

        $res = ai_openai_plain($CONFIG, $model, [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user',   'content' => $usr],
        ]);
        if (!$res['ok']) { json_out(['error' => $res['error']]); }
        $tokens = (int)$res['tokens'];
        if ($tokens > 0) { ai_add_usage($db, $auth['user'], $tokens); }

        $parsed = json_decode(($res['text'] ?? '') ?: '{}', true);
        $issues = is_array($parsed['issues'] ?? null) ? $parsed['issues'] : [];
        $clean = [];
        foreach ($issues as $it) {
            $ln = (int)($it['line'] ?? 0);
            if ($ln < 1) continue;
            $sev = in_array(($it['severity'] ?? ''), ['error', 'warn', 'info'], true) ? $it['severity'] : 'info';
            $clean[] = ['line' => $ln, 'hint' => (string)($it['hint'] ?? ''), 'severity' => $sev];
        }
        json_out(['issues' => $clean, 'usage' => ['today' => ai_used_today($db, $auth['user']), 'cap' => $cap]]);

    case 'app':
    default:
        // メインUI(Monacoエディタ)
        $u = htmlspecialchars($auth['user']);
        $e = htmlspecialchars($auth['email']);
        include __DIR__ . '/ui.php';
        exit;
}
