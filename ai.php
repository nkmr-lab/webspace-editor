<?php
/**
 * ai.php — built-in one-shot AI assistant (🤖) + per-user usage accounting.
 *
 * 設計: 「AIは頭脳、ファイル操作の手はユーザー」。モデルの tool_call はサーバでは実行せず、
 * フロントに『ユーザーへの依頼』(承認カード)として返す。実際の read/save は confined
 * アクション経由でユーザーがクリックして初めて起きる(閉じ込め + ユーザー承認の二重ゲート)。
 * Responses API 呼び出し自体は openai.php の共有アダプタを使う。
 */

declare(strict_types=1);

require_once __DIR__ . '/openai.php';

// AI利用量DB(SQLite)の置き場。ユーザー領域外に置き改竄不可。open_basedir にも許可する。
defined('AI_USAGE_DIR') || define('AI_USAGE_DIR', '/var/lib/php/fpm-fileapp/ai-usage');

/** 許可する API モデルID(config で上書き可)。 */
function ai_models(array $CONFIG): array {
    return $CONFIG['openai_models'] ?? [
        'mini'  => 'gpt-5.4-mini',   // 既定(安い)
        'codex' => 'gpt-5.3-codex',  // コード特化
        'strong'=> 'gpt-5.5',        // 強い
    ];
}

/** 利用量DB(per-user 日次トークン上限)。 */
function ai_db(): PDO {
    if (!is_dir(AI_USAGE_DIR)) { @mkdir(AI_USAGE_DIR, 0700, true); }
    $pdo = new PDO('sqlite:' . AI_USAGE_DIR . '/usage.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE IF NOT EXISTS usage (user TEXT, day TEXT, tokens INTEGER, PRIMARY KEY(user,day))');
    return $pdo;
}
function ai_used_today(PDO $db, string $user): int {
    $st = $db->prepare('SELECT tokens FROM usage WHERE user=? AND day=?');
    $st->execute([$user, gmdate('Y-m-d')]);
    return (int)($st->fetchColumn() ?: 0);
}
function ai_add_usage(PDO $db, string $user, int $tokens): void {
    $st = $db->prepare('INSERT INTO usage(user,day,tokens) VALUES(?,?,?)
        ON CONFLICT(user,day) DO UPDATE SET tokens = tokens + excluded.tokens');
    $st->execute([$user, gmdate('Y-m-d'), $tokens]);
}

function ai_system_prompt(string $user): string {
    return "あなたは file.nkmr.io 内蔵のコーディング補助AI。ユーザー({$user})が今開いている1つのファイルに対する指示を助ける。\n"
        . "重要な制約(必ず守る):\n"
        . "- あなたはファイルシステムを直接操作できない。読み書きは必ず tool を通じて『ユーザーに依頼』する形を取る。\n"
        . "- 今開いているファイルを編集する提案は propose_edit を使い、ファイル全体の新しい内容を渡す(差分ではなく完成形)。\n"
        . "- 別ファイルの中身が必要なら request_open_file で理由と共に依頼する(ユーザーが開くと内容が渡される)。\n"
        . "- 新規ファイルが必要なら propose_new_file で提案する(ユーザーが承認すると作成される)。\n"
        . "- 一度に複数ファイルを勝手に書き換えない。1ステップずつ、ユーザーの承認を得て進める。\n"
        . "- 回答は簡潔に。コードは日本語コメントを適度に。";
}
function ai_tools(): array {
    return [
        ['type'=>'function','function'=>[
            'name'=>'propose_edit',
            'description'=>'今ユーザーが開いているファイルの新しい内容全体を提案する。ユーザーには差分で表示され、承認されると保存される。',
            'parameters'=>['type'=>'object','properties'=>[
                'summary'=>['type'=>'string','description'=>'何を変えたかの短い説明(日本語)'],
                'new_content'=>['type'=>'string','description'=>'ファイルの新しい内容(完成形の全文)'],
            ],'required'=>['summary','new_content']],
        ]],
        ['type'=>'function','function'=>[
            'name'=>'request_open_file',
            'description'=>'別のファイルの内容を読みたいとき、ユーザーにそのファイルを開いて渡すよう依頼する。',
            'parameters'=>['type'=>'object','properties'=>[
                'path'=>['type'=>'string','description'=>'public_html からの相対パス'],
                'reason'=>['type'=>'string','description'=>'なぜ必要かの短い理由(日本語)'],
            ],'required'=>['path','reason']],
        ]],
        ['type'=>'function','function'=>[
            'name'=>'propose_new_file',
            'description'=>'新しいファイルの作成を提案する。ユーザーが承認すると作成され、その後編集できるようになる。',
            'parameters'=>['type'=>'object','properties'=>[
                'path'=>['type'=>'string','description'=>'public_html からの相対パス'],
                'summary'=>['type'=>'string','description'=>'このファイルの目的(日本語)'],
                'content'=>['type'=>'string','description'=>'作成時の初期内容'],
            ],'required'=>['path','summary','content']],
        ]],
    ];
}

/** 生成AI(tool使用)。Responses API を叩き、フロント互換の {message, tokens} を返す。 */
function ai_openai_call(array $CONFIG, string $model, array $messages): array {
    $res = openai_responses_post($CONFIG, [
        'model' => $model,
        'input' => openai_chat_to_input($messages),
        'tools' => openai_tools_to_responses(ai_tools()),
        'tool_choice' => 'auto',
    ]);
    if (!$res['ok']) { return $res; }
    $d = $res['data'];
    return ['ok'=>true, 'message'=>openai_output_to_message($d), 'tokens'=>(int)($d['usage']['total_tokens'] ?? 0)];
}

/** tool無し・JSON応答固定のプレーン呼び出し(AIヒントチェック用)。 */
function ai_openai_plain(array $CONFIG, string $model, array $messages): array {
    $res = openai_responses_post($CONFIG, [
        'model' => $model,
        'input' => $messages,
        'text'  => ['format' => ['type' => 'json_object']],
    ]);
    if (!$res['ok']) { return $res; }
    return ['ok'=>true, 'text'=>openai_output_text($res['data']), 'tokens'=>(int)($res['data']['usage']['total_tokens'] ?? 0)];
}
