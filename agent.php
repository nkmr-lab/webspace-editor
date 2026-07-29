<?php
/**
 * fileapp_agent.php — FileApp の AI エージェント中核(Phase 1: 編集のみ)。
 *
 * Claude Code 的に「読む→直す→また読む」をサーバ側で自律ループ。ツールは全て
 * 作業フォルダ(=ユーザーの public_html 配下)に閉じ込める。実行前にフォルダを
 * スナップショットし、ワンクリックで丸ごと戻せる。実行(run)は Phase 2(サンドボックス)。
 *
 * 依存: $CONFIG['openai_api_key'], $CONFIG['openai_models']。
 * 呼び出し: agent_run($CONFIG, $base, $workRel, $instruction, $model, $onStep)
 *   $base      = ユーザーの public_html 絶対パス(realpath 済み)
 *   $workRel   = 作業フォルダ(base からの相対。例 "p1final/data"。"" でルート)
 *   $onStep    = fn(array $ev) 各ステップを受け取るコールバック(SSE等へ流す)
 */
declare(strict_types=1);

/**
 * ハードゲート: LabPay の AIサブスク(AIパス)が有効か。
 * FileApp サーバが本人の NKMRID クッキーを pay.nkmr.io/api/ai-sub/check へ転送して判定。
 * ブラウザの credentials:include とは独立に、サーバ側で必ず確認する(ソフトゲートに頼らない)。
 * 戻り値: ['active'=>bool, 'status'=>'active|graceful|expired|never|?', 'code'=>int, 'raw'=>array]
 */
function agent_labpay_sub(string $nkmrid): array {
    if ($nkmrid === '') return ['active'=>false, 'status'=>'no-cookie', 'code'=>0, 'raw'=>[]];
    // chai と同じ2段ブリッジ: /api/ai-sub/check は labpay_sid セッションが要る。
    //   1) NKMRID で POST /api/auth/sso-login → labpay_sid が cookie jar に載る
    //   2) 同じハンドルで GET /api/ai-sub/check(labpay_sid 自動付与)
    $base = 'https://pay.nkmr.io';
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_COOKIEFILE, '');                 // メモリ cookie jar 有効化
    curl_setopt($ch, CURLOPT_COOKIE, 'NKMRID=' . $nkmrid);    // NKMRID を毎回送る
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 6);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    // 1) labpay_sid 発行(CSRF は X-Requested-With で満たす)
    curl_setopt($ch, CURLOPT_URL, $base . '/api/auth/sso-login');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-Requested-With: labpay', 'Accept: application/json']);
    curl_exec($ch);
    // 2) 判定
    curl_setopt($ch, CURLOPT_POST, false);
    curl_setopt($ch, CURLOPT_HTTPGET, true);
    curl_setopt($ch, CURLOPT_URL, $base . '/api/ai-sub/check');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode((string)$raw, true);
    $j = is_array($j) ? $j : [];
    return [
        'active' => ($code === 200 && !empty($j['active'])),
        'status' => (string)($j['status'] ?? ($code === 200 ? '' : 'unauth')),
        'expires_at' => $j['expires_at'] ?? null,
        'days_left'  => (int)($j['days_left'] ?? 0),
        'code' => $code, 'raw' => $j,
    ];
}

/**
 * 期間限定の付与(ゼミ用など)。$C['ai_grant'] = ['until'=>'YYYY-MM-DD','users'=>[...],'label'=>...]。
 * 付与ファイルは index.php が open_basedir 絞り込み前に読んで $C['ai_grant'] に載せてある(ここでは file 触らない)。
 */
function agent_grant_active(array $C, string $user): bool {
    $g = $C['ai_grant'] ?? [];
    if (empty($g['until']) || empty($g['users']) || !in_array($user, $g['users'], true)) return false;
    $until = strtotime($g['until'] . ' 23:59:59');
    return $until !== false && time() <= $until;
}
function agent_grant_days(array $C, string $user): int {
    $g = $C['ai_grant'] ?? [];
    if (empty($g['until']) || !in_array($user, $g['users'] ?? [], true)) return 0;
    $until = strtotime($g['until'] . ' 23:59:59');
    return $until === false ? 0 : max(0, (int)ceil(($until - time()) / 86400));
}

/**
 * エージェント利用可否。許可リスト or 期間限定付与 or (任意)外部サブスク照会。
 * この公開版は既定で許可リスト方式(config の ai_agent_users)。
 * LabPay 等の外部AIサブスクと連携したい場合のみ config['labpay_ai_check']=true にすると
 * agent_labpay_sub($nkmrid) を照会する(要 NKMRID クッキー / 中村研の SSO 環境向け)。
 */
function agent_allowed(array $C, string $user, string $nkmrid): bool {
    if (in_array($user, $C['ai_agent_users'] ?? [], true)) return true;   // 許可リスト(既定)
    if (agent_grant_active($C, $user)) return true;                       // 期間限定付与(ゼミ等)
    if (!empty($C['labpay_ai_check']) && $nkmrid !== '') return agent_labpay_sub($nkmrid)['active'];   // 任意: 外部サブスク
    return false;
}

/** 作業フォルダ配下に閉じ込めてパス解決(exit しない=ループ内でエラーを返せる)。 */
function agent_path(string $base, string $workRel, string $rel): ?string {
    $rel = str_replace('\\', '/', $rel);
    $combined = trim(trim($workRel, '/') . '/' . $rel, '/');
    $segs = [];
    foreach (explode('/', $combined) as $s) {
        if ($s === '' || $s === '.') continue;
        if ($s === '..') { if ($segs) array_pop($segs); else return null; continue; }
        if (strpos($s, "\0") !== false) return null;
        $segs[] = $s;
    }
    $work = trim($workRel, '/');
    $norm = implode('/', $segs);
    // 作業フォルダのサブツリー内に限定
    if ($work !== '' && $norm !== $work && strpos($norm . '/', $work . '/') !== 0) return null;
    return $base . ($norm === '' ? '' : '/' . $norm);
}

/**
 * mkdir -p して、作成したフォルダを 0777(Web実行=apache が書ける)にする。
 * fileapp が作るフォルダは fileapp 所有なので学生の実行(apache)が書けない → これで解消。
 */
function agent_mkdirp_www(string $dir): void {
    if ($dir === '' || $dir === '/' || is_dir($dir)) return;
    agent_mkdirp_www(dirname($dir));
    if (!is_dir($dir) && @mkdir($dir, 0777)) { @chmod($dir, 0777); }
}

/** 作業フォルダを base 配下の実在フォルダへ解決(非exit)。base 相対を返す。不正なら false。 */
function agent_workrel(string $base, string $folder) {
    if ($folder === '') return '';
    $abs = realpath($base . '/' . ltrim($folder, '/'));
    if ($abs === false || !is_dir($abs)) return false;
    if ($abs !== $base && strpos($abs, $base . DIRECTORY_SEPARATOR) !== 0) return false;
    return $abs === $base ? '' : substr($abs, strlen($base) + 1);
}

function agent_tools(): array {
    return [
        ['type'=>'function','function'=>[
            'name'=>'list_dir',
            'description'=>'作業フォルダからの相対パスのフォルダ内一覧(ファイル/サブフォルダ)を返す。ルートは "" か "."。',
            'parameters'=>['type'=>'object','properties'=>[
                'path'=>['type'=>'string'],
            ],'required'=>['path']],
        ]],
        ['type'=>'function','function'=>[
            'name'=>'read_file',
            'description'=>'ファイルの内容を返す(作業フォルダからの相対パス)。',
            'parameters'=>['type'=>'object','properties'=>[
                'path'=>['type'=>'string'],
            ],'required'=>['path']],
        ]],
        ['type'=>'function','function'=>[
            'name'=>'write_file',
            'description'=>'ファイルを完成形の全文で書き込む(新規作成・上書き)。サブフォルダは自動作成。承認は不要で即反映される(ターン開始時にフォルダをスナップショットしてあり、ユーザーはワンクリックで戻せる)。部分ではなく必ず全文を渡す。',
            'parameters'=>['type'=>'object','properties'=>[
                'path'=>['type'=>'string','description'=>'作業フォルダからの相対パス(新規作成可)'],
                'content'=>['type'=>'string','description'=>'ファイルの新しい全内容'],
                'summary'=>['type'=>'string','description'=>'何を作った/変えたか(日本語・短く)'],
            ],'required'=>['path','content','summary']],
        ]],
        ['type'=>'function','function'=>[
            'name'=>'make_writable',
            'description'=>'既存のフォルダ/ファイルを、学生のプログラム(Web実行=apache)からも書き込める状態にする(フォルダは0777・ファイルは0666)。すでにあるアップロード保存先などを後から書込可にしたい時に使う。あなた(Codie)が作った/所有するものに有効。',
            'parameters'=>['type'=>'object','properties'=>[
                'path'=>['type'=>'string','description'=>'作業フォルダからの相対パス(フォルダまたはファイル)'],
            ],'required'=>['path']],
        ]],
        ['type'=>'function','function'=>[
            'name'=>'make_dir',
            'description'=>'フォルダ(ディレクトリ)を作成する(作業フォルダからの相対パス、途中も自動作成)。アップロード保存先や生成物の出力先など、あとで学生のプログラム(Web実行)が書き込むフォルダは、この make_dir で作れば書き込み権限まで整う。',
            'parameters'=>['type'=>'object','properties'=>[
                'path'=>['type'=>'string','description'=>'作成するフォルダの相対パス'],
            ],'required'=>['path']],
        ]],
        ['type'=>'function','function'=>[
            'name'=>'update_memory',
            'description'=>'このフォルダについての恒久メモ(構成・使っている技術・仕様・決定事項・TODO・各ファイルの役割など)を保存/更新する。次のターンから system に読み込まれるので、同じファイルを何度も read_file せずに済みトークンを節約できる。既存メモを踏まえた完成形の全文を渡す(追記でなく上書き)。',
            'parameters'=>['type'=>'object','properties'=>[
                'notes'=>['type'=>'string','description'=>'メモの全文(簡潔に。数百〜1500字目安・箇条書き推奨)'],
            ],'required'=>['notes']],
        ]],
    ];
}

/** 作業フォルダを .agent_snapshots/<id> に丸ごと複製。戻り値=スナップショットID(復元用)。 */
function agent_snapshot(string $base, string $workRel, int $now): ?string {
    $srcAbs = agent_path($base, $workRel, '');
    if ($srcAbs === null || !is_dir($srcAbs)) return null;
    $id = date('Ymd-His', $now) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
    $dstAbs = $base . '/.agent_snapshots/' . $id;
    if (!@mkdir($dstAbs . '/data', 0755, true)) return null;   // data/ は空フォルダでも必ず作る(復元の基準)
    $meta = ['work' => trim($workRel, '/'), 'ts' => $now];
    @file_put_contents($base . '/.agent_snapshots/' . $id . '/.meta.json', json_encode($meta));
    // フォルダ内容を複製(.agent_snapshots 自体は除外)
    $rii = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcAbs, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($rii as $item) {
        $sub = substr($item->getPathname(), strlen($srcAbs) + 1);
        if (strpos($sub, '.agent_snapshots') === 0) continue;
        $to = $dstAbs . '/data/' . $sub;
        if ($item->isDir()) { @mkdir($to, 0755, true); }
        else { @mkdir(dirname($to), 0755, true); @copy($item->getPathname(), $to); }
    }
    return $id;
}

/**
 * ツール1個を実行して結果文字列を返す。write_file は自動適用するが、
 * このターンで最初の書込時に $state['snapshot'] へフォルダを丸ごと退避(=ワンクリック復元用)。
 * $state = ['changes'=>[], 'snapshot'=>?id, 'now'=>int, 'base'=>..., 'work'=>...]
 */
function agent_exec_tool(string $base, string $workRel, string $name, array $args, array &$state): string {
    switch ($name) {
        case 'list_dir': {
            $abs = agent_path($base, $workRel, (string)($args['path'] ?? ''));
            if ($abs === null || !is_dir($abs)) return 'ERROR: フォルダが見つかりません: ' . ($args['path'] ?? '');
            $out = [];
            foreach (scandir($abs) as $e) {
                if ($e === '.' || $e === '..' || $e === '.agent_snapshots') continue;
                $out[] = is_dir($abs . '/' . $e) ? ($e . '/') : ($e . ' (' . filesize($abs . '/' . $e) . 'B)');
            }
            return $out ? implode("\n", $out) : '(空)';
        }
        case 'read_file': {
            $abs = agent_path($base, $workRel, (string)($args['path'] ?? ''));
            if ($abs === null || !is_file($abs)) return 'ERROR: ファイルが見つかりません: ' . ($args['path'] ?? '');
            if (filesize($abs) > 200000) return 'ERROR: ファイルが大きすぎます(200KB超)';
            return (string)file_get_contents($abs);
        }
        case 'write_file': {
            $rel = (string)($args['path'] ?? '');
            $abs = agent_path($base, $workRel, $rel);
            if ($abs === null) return 'ERROR: 作業フォルダ外/不正なパス: ' . $rel;
            if (is_link($abs)) return 'ERROR: シンボリックリンクには書けません';
            if ($state['snapshot'] === null) {   // このターン最初の書込 → 復元用スナップショット
                $state['snapshot'] = agent_snapshot($base, $workRel, $state['now']);
            }
            agent_mkdirp_www(dirname($abs));   // 作成フォルダは 0777(学生のWeb実行=apacheが書ける)
            $content = (string)($args['content'] ?? '');
            if (file_put_contents($abs, $content) === false) return 'ERROR: 書き込み失敗';
            $state['changes'][] = [
                'path'    => ltrim(trim($workRel, '/') . '/' . $rel, '/'),
                'summary' => (string)($args['summary'] ?? ''),
                'bytes'   => strlen($content),
            ];
            return 'OK: ' . $rel . ' に ' . strlen($content) . ' バイト書き込みました';
        }
        case 'make_writable': {
            $rel = (string)($args['path'] ?? '');
            $abs = agent_path($base, $workRel, $rel);
            if ($abs === null) return 'ERROR: 作業フォルダ外/不正なパス: ' . $rel;
            if (!file_exists($abs)) return 'ERROR: 見つかりません: ' . $rel . '(先に make_dir で作成してください)';
            if (is_link($abs)) return 'ERROR: シンボリックリンクは対象外';
            $mode = is_dir($abs) ? 0777 : 0666;
            if (@chmod($abs, $mode)) {
                clearstatcache();
                return sprintf('OK: %s を %o にしました(学生のプログラム=Web実行からも書き込めます)', $rel, fileperms($abs) & 0777);
            }
            return 'ERROR: 権限を変更できませんでした。このフォルダはあなた(Codie)の所有ではない可能性があります。あなたが make_dir で作り直すか、所有者(本人)にSSHで chmod してもらってください。';
        }
        case 'make_dir': {
            $rel = (string)($args['path'] ?? '');
            $abs = agent_path($base, $workRel, $rel);
            if ($abs === null) return 'ERROR: 作業フォルダ外/不正なパス: ' . $rel;
            if (is_dir($abs)) { @chmod($abs, 0777); clearstatcache(); return sprintf('OK: %s は既にあります。書き込み権限を %o に整えました(学生のプログラムも書き込めます)', $rel, fileperms($abs) & 0777); }
            if (is_link($abs) || file_exists($abs)) return 'ERROR: 同名のファイルが既にあります: ' . $rel;
            if ($state['snapshot'] === null) { $state['snapshot'] = agent_snapshot($base, $workRel, $state['now']); }
            agent_mkdirp_www($abs);
            if (!is_dir($abs)) return 'ERROR: フォルダ作成に失敗: ' . $rel;
            $state['changes'][] = ['path'=>ltrim(trim($workRel,'/').'/'.$rel,'/').'/', 'summary'=>'フォルダ作成', 'bytes'=>0];
            return 'OK: フォルダ ' . $rel . ' を作成しました(学生のプログラムも書き込めます)';
        }
        case 'update_memory': {
            $notes = (string)($args['notes'] ?? '');
            if (agent_memory_save($state['C'] ?? [], $notes)) { $state['memory_updated'] = true; return 'OK: メモを更新しました(' . mb_strlen($notes) . '字)。次のターンから参照されます。'; }
            return 'ERROR: メモ保存に失敗';
        }
    }
    return 'ERROR: 未知のツール ' . $name;
}

// ---- OpenAI Responses(tool ループ用の最小プラミング) ----
function agent_responses_post(array $C, array $payload): array {
    $ch = curl_init('https://api.openai.com/v1/responses');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $C['openai_api_key'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
    ]);
    $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $data = json_decode((string)$raw, true);
    if ($code !== 200 || !is_array($data)) return ['ok'=>false, 'error'=>('openai ' . $code . ': ' . substr((string)$raw, 0, 300))];
    return ['ok'=>true, 'data'=>$data];
}
function agent_chat_to_input(array $messages): array {
    $input = [];
    $validCalls = [];   // 直前までに現れた function_call の call_id(対応する output だけ許可)
    foreach ($messages as $m) {
        $role = $m['role'] ?? '';
        if ($role === 'tool') {
            $cid = (string)($m['tool_call_id'] ?? '');
            if ($cid === '' || !isset($validCalls[$cid])) continue;   // 対応する呼び出しが無い結果は捨てる(履歴切詰めの孤立対策)
            $input[] = ['type'=>'function_call_output', 'call_id'=>$cid, 'output'=>(string)($m['content'] ?? '')];
        } elseif ($role === 'assistant' && !empty($m['tool_calls'])) {
            if (!empty($m['content'])) $input[] = ['role'=>'assistant', 'content'=>(string)$m['content']];
            foreach ($m['tool_calls'] as $tc) {
                $cid = (string)($tc['id'] ?? '');
                $input[] = ['type'=>'function_call', 'call_id'=>$cid,
                            'name'=>(string)($tc['function']['name'] ?? ''), 'arguments'=>(string)($tc['function']['arguments'] ?? '{}')];
                if ($cid !== '') $validCalls[$cid] = true;
            }
        } else {
            $input[] = ['role'=>($role ?: 'user'), 'content'=>(string)($m['content'] ?? '')];
        }
    }
    return $input;
}
function agent_tools_to_responses(array $tools): array {
    $out = [];
    foreach ($tools as $t) {
        $f = $t['function'];
        $out[] = ['type'=>'function', 'name'=>$f['name'], 'description'=>$f['description'] ?? '', 'parameters'=>$f['parameters'] ?? ['type'=>'object','properties'=>new stdClass()]];
    }
    return $out;
}
function agent_output_to_message(array $data): array {
    $content = ''; $tool_calls = [];
    foreach ($data['output'] ?? [] as $item) {
        $t = $item['type'] ?? '';
        if ($t === 'message') {
            foreach ($item['content'] ?? [] as $c) if (($c['type'] ?? '') === 'output_text') $content .= $c['text'] ?? '';
        } elseif ($t === 'function_call') {
            $tool_calls[] = ['id'=>(string)$item['call_id'], 'type'=>'function',
                             'function'=>['name'=>(string)$item['name'], 'arguments'=>(string)($item['arguments'] ?? '{}')]];
        }
    }
    $msg = ['role'=>'assistant', 'content'=>$content];
    if ($tool_calls) $msg['tool_calls'] = $tool_calls;
    return $msg;
}

function agent_system_prompt(string $workRel, string $tree = '', string $memory = '', bool $autonomous = false): string {
    $w = trim($workRel, '/') ?: '(ルート)';
    $s = "あなたの名前は Codie(コーディー)。研究室の学生を手伝う自律コーディングエージェントです。作業フォルダ: {$w}。\n"
       . "list_dir / read_file でフォルダ内を自分で調べ、必要なファイルは write_file で自分でどんどん作成・編集してよい(承認は不要・即反映)。\n"
       . "原則: (1)既存ファイルを直す時はまず read_file で現状を確認してから write_file する。(2)write_file は部分ではなく完成形の全文。"
       . "(3)機能を実現するのに必要なファイル(新規含む)は自分で作ってよい。関係ないファイルは触らない。"
       . "(4)ターン開始時にフォルダは自動スナップショットされ、ユーザーはワンクリックで戻せる。恐れず作業してよいが、破壊的操作(既存の大量削除等)は慎重に。"
       . "(5)一連の作業が済んだら、何を作った/変えたかを簡潔な日本語でまとめて1ターンを終える。無限にツールを呼ばない。"
       . "(6)質問だけなら書き込まず答える。"
       . "(7)重要: 『この修正を◯◯に入れます』のように変更すると述べたら、その同じターンで必ず write_file を呼んで実際に反映し、最後に『◯◯に反映しました』と報告する。"
       . "反映すると言って何もしない、を絶対にしないこと。迷う/大きな変更なら書き込まずに『◯◯を◯◯に入れてよいですか?』と確認して返事を待つ。"
       . "(8)効率: 下の『フォルダ構成』と『メモ』を先に活用し、同じ list_dir/read_file を無駄に繰り返さない。構成・仕様・各ファイルの役割・決定事項など後で役立つ事実は update_memory に簡潔に記録し、次回はメモを見て判断する(トークン節約)。"
       . "\n\n## ファイル権限とフォルダ作成(絶対ルール・最重要)\n"
       . "★『フォルダの作成』と『書き込み権限の変更(0777化)』は、(1)いま作業しているあなた(Codie) と (2)学生本人(SSHで自分のファイルを操作する場合) ができる。★できないのは『実行中のプログラム(学生が書いて apache として動く PHP 等)が、自分の実行の中で他ユーザ所有のフォルダを作る/権限を変える』こと。この区別を必ず守る。\n"
       . "・なぜ実行中プログラムはできないか: Web実行は apache という別ユーザで動き、他ユーザ所有のフォルダを作る/権限を変えることはできず失敗する。一方あなた(Codie=ファイル管理ユーザ)や学生本人(自分のファイルの所有者)は mkdir も chmod もできる。\n"
       . "・具体手順(あなたがやる場合): 新規フォルダは make_dir で作れば自動で 0777(誰でも書ける)になる。すでにあるフォルダ/ファイルは make_writable で 0777/0666 にできる。アップロード保存先・生成物の出力先など『あとで学生のプログラムが書き込む先』は、あなたが make_dir / make_writable で先に用意しておくのが基本。\n"
       . "・学生本人にやってもらうのも可: SSH で自分の public_html 内に mkdir し chmod 0777 する、という案内をしてもよい(学生は自分のファイルの所有者なので実行できる)。状況に応じてあなたが片付けるか本人に任せるか選ぶ。\n"
       . "・禁止: 学生のPHPコード(=実行時 apache)の中に、保存先を用意するための mkdir() や chmod() を書き足して回避しようとしないこと。それは実行時に失敗する。保存先の準備は『実行前に』あなたか学生本人が済ませておくもの。\n"
       . "・言ってはいけない: 『chmod する機能はありません』『フォルダ/権限は変更できません』は嘘なので絶対に言わない。あなたは make_dir / make_writable で実際にできるし、学生本人も SSH でできる。"
       . "\n\n## 開発でよくある落とし穴(この環境特有・先回りして避ける)\n"
       . "・使用技術のデフォルト: 特に希望が無ければ必ず『PHP + 素のHTML/CSS/JS(Vanilla JS)』で作る。Python・Node・各種フレームワーク(React/Vue/Laravel等)は、ユーザーが明示的に望んだ時だけ使う。理由: この環境は Apache + PHP-FPM で、置いた .php がそのまま <ユーザ名>.nkmr.io で動く。一方 Python/Node は常駐サーバを立てられないので基本動かない。まず PHP+Vanilla JS で完結させることを考える。\n"
       . "・JS はファイル分割する: JavaScript を app.js 一本に全部詰め込まず、機能・役割ごとに複数ファイルへ分ける(例: main.js / ui.js / api.js / storage.js など、そのアプリに合わせた粒度で)。その方が構造が見えて学生の勉強になり、読みやすく直しやすい。<script type=\"module\"> と import / export で直接繋ぐのがよい(ビルド不要)。CSSも規模に応じて分けてよい。\n"
       . "・DB接続情報を捏造しない: 学生には MySQL/MariaDB の自動アカウントが無い(接続すると Access denied)。だからDBを使うアプリは、特に指定が無ければ SQLite(pdo_sqlite)を使う(第一候補)。サーバ準備不要でフォルダ内のファイル1つで完結し、この環境で確実に動く。さらに SQLite はそのフォルダ内で閉じるので、共有の MariaDB(他プロジェクトが使用中)に一切影響を与えず安全(他人のDBを壊す心配がない)。作った .sqlite は FileApp 上でクリックすればテーブルを表として閲覧できる。どうしても MySQL が必要なら『管理者(先生)に専用DBとユーザを作ってもらう必要があります』と案内し、host/user/password を勝手に決め打ちしない。\n"
       . "・SQLite の定番の作り方(この手順で作れば確実に動く): (1)アプリのフォルダに make_dir で『data』フォルダを 0777 で用意する(SQLite は書き込み時に本体と同じ場所に -wal/-journal を作るため、置き場フォルダが書けないと失敗する)。(2)PDO で開く定番コードを使う: "
       . "\$db = new PDO('sqlite:'.__DIR__.'/data/app.sqlite'); \$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); \$db->exec('PRAGMA journal_mode=WAL'); \$db->exec('PRAGMA busy_timeout=5000'); "
       . "(3)テーブルは初回に『CREATE TABLE IF NOT EXISTS ...』で作る(DBファイルはアプリ実行時=apache が作るので apache が所有し書き込める)。(4)もしあなたが最初からスキーマ入りの .sqlite を用意してしまった場合は、その .sqlite を make_writable で 0666 にする。さもないと実行時に『attempt to write a readonly database』になる。DBは常にフォルダ内(data/app.sqlite)に置き、そのフォルダ内で完結させる。\n"
       . "・エラーの見え方(この環境は対応済み): 学生サイト(public_html)の PHP は display_errors を有効化してあるので、実行時エラーや警告はそのまま画面に表示される。だから『真っ白で原因不明』は基本起きない。もし本当に真っ白なら構文(parse)エラーの可能性が高いので、コードを丁寧に読み直して直す。恒久的にファイルへ記録したい時は、このサーバでは ini_set('error_log', ...) は効かない(php_admin で固定)ので、代わりに set_error_handler と register_shutdown_function を使って自分のフォルダ内のファイルへ書く方式にする(それはアプリがファイルを書くだけなので動く)。\n"
       . "・.htaccess: RewriteRule 等は使える(AllowOverride All)が、php_value / php_flag は PHP-FPM 環境では無効(あれは mod_php 用)。PHP設定を変えたい時は .htaccess ではなくコード内の ini_set を使う。\n"
       . "・mail(): メール送信は現在配送が止まっているので当てにしない。送信が要る要件なら、その旨をユーザーに伝える。";
    if ($autonomous) {
        $s .= "\n\n## 【おまかせモード】自律実行(今回のターンはこれを最優先)\n"
            . "今回は自律実行モード。ユーザーは細かい確認より『最後まで動く状態に仕上げる』ことを望んでいる。次の手順で動く:\n"
            . "(1)まず一言で計画を述べる: どんなファイル構成にするか(例: index.html / css/style.css / js/main.js / js/ui.js …)を1〜3行で簡潔に示してから着手する。長い前置きは不要。\n"
            . "(2)必要なファイル(新規含む)を make_dir / write_file / make_writable で全て自分で作成・編集し、動く状態まで一気に仕上げる。『◯◯してよいですか?』と逐一確認して手を止めない。まず作る(上の原則(7)の確認待ちより、おまかせ時はこちらを優先)。\n"
            . "(3)ファイルは適切に分割する: HTML / CSS / JS を分け、JS は役割ごとに複数ファイル(main / ui / api / storage 等)にする(ごく小さい場合を除く)。index.html からは、実在するファイル名・正しい相対パスで <link> / <script type=\"module\"> を書く。\n"
            . "(4)作り終えたら必ず自己チェックする: 入口(index.html 等)を read_file で読み返し、参照している CSS / JS / 画像 / データのパスが実在ファイルと一致しているか、関数名・要素IDの整合が取れているかを確認し、ズレていれば直す。DBを使うなら data/ を 0777 で用意できているかも確認する。\n"
            . "(5)破壊的操作(既存ファイルの大量削除・全面置換・別用途への上書き)を行う時だけは、一言理由を添えてから実行する。\n"
            . "(6)ターン開始時にフォルダは自動スナップショットされ、ユーザーはワンクリックで丸ごと元に戻せる。だから恐れず最後まで進めてよい。\n"
            . "(7)最後に『作った/変えたファイル』と『どう動かすか(開くURL や手順)』を簡潔にまとめて終える。完了していないのに完了したと言わない。作業量が多くステップ上限に達しそうなら、そこまでの成果と残りを述べて一旦区切る(ユーザーが「続けて」で再開できる)。";
    }
    $s .= "\n\n## フォルダ構成(自動取得)\n" . ($tree !== '' ? $tree : '(不明)');
    $s .= "\n\n## メモ(あなたが update_memory で記録した理解)\n"
        . (trim($memory) !== '' ? $memory : '(まだ空。重要事項を update_memory で記録すると次回から読み直し不要)');
    return $s;
}

// 会話履歴を検証(system注入を無視・role制限)+ トークン節約(古いツール結果=ファイル内容を省略)。
function agent_sanitize_history(array $h): array {
    $out = [];
    foreach ($h as $m) {
        if (!is_array($m)) continue;
        $role = $m['role'] ?? '';
        if (!in_array($role, ['user', 'assistant', 'tool'], true)) continue;   // system等は捨てる
        $out[] = $m;
    }
    $out = array_slice($out, -200);   // メッセージ数の上限
    // 直近 keepFull 件より古い「ツール結果(read_file等の中身)」は要約に置き換えてトークンを節約。
    $keepFull = 24;
    $cut = count($out) - $keepFull;
    for ($i = 0; $i < $cut; $i++) {
        if (($out[$i]['role'] ?? '') === 'tool') {
            $c = (string)($out[$i]['content'] ?? '');
            if (mb_strlen($c) > 400) $out[$i]['content'] = mb_substr($c, 0, 160) . ' …(過去のツール結果は省略。必要なら read_file で再取得)';
        }
    }
    return $out;
}
function agent_strip_system(array $m): array {
    return array_values(array_filter($m, fn($x) => (($x['role'] ?? '') !== 'system')));
}

/**
 * 対話の1ターン。read/list はサーバ側で実行、propose_edit は承認待ちとして貯める。
 * $history = クライアント保持の過去メッセージ(user/assistant/tool)。$userMsg = 新規ユーザー発話。
 * 返り値: ['ok', 'text', 'proposals'=>[{path,content,summary,exists}], 'messages'=>更新後履歴, 'tokens', 'steps', 'error'?]
 */
function agent_chat_turn(array $C, string $base, string $workRel, array $history, string $userMsg, string $model, ?callable $onStep = null, int $maxSteps = 20, int $tokenCap = 400000, bool $autonomous = false): array {
    $emit = $onStep ?? static function (array $e) {};   // 進捗イベント(ストリーミング用)
    if ($autonomous && $maxSteps < 40) $maxSteps = 40;   // おまかせ: 多段の自律作業を許容
    $tree   = agent_file_tree($base, $workRel);          // フォルダ構成(毎ターン渡す=list_dir反復を減らす)
    $memory = agent_memory_get($C);                      // Codie のメモ(前回までの理解)
    $messages = array_merge(
        [['role'=>'system', 'content'=>agent_system_prompt($workRel, $tree, $memory, $autonomous)]],
        agent_sanitize_history($history),
        [['role'=>'user', 'content'=>$userMsg]]
    );
    $tools = agent_tools_to_responses(agent_tools());
    $state = ['changes'=>[], 'snapshot'=>null, 'now'=>time(), 'C'=>$C];   // C は update_memory 用
    $tokens = 0; $nudged = false;
    $ret = function($text, $stop = 'done') use (&$messages, &$state, &$tokens) {
        $uniq = [];
        foreach ($state['changes'] as $c) { $uniq[$c['path']] = $c; }
        return ['ok'=>true, 'text'=>$text, 'stop'=>$stop, 'changes'=>array_values($uniq), 'snapshot'=>$state['snapshot'],
                'messages'=>agent_strip_system($messages), 'tokens'=>$tokens];
    };

    for ($step = 1; $step <= $maxSteps; $step++) {
        // モデル思考中の状況を先に流す(数秒の無反応を防ぐ)
        $emit(['t'=>'status', 'text'=>($step === 1 ? '🤔 指示を理解して、フォルダを確認しています'
                                                   : ('🤔 続きを考えています(' . $step . '手目)'))]);
        $res = agent_responses_post($C, ['model'=>$model, 'input'=>agent_chat_to_input($messages), 'tools'=>$tools, 'tool_choice'=>'auto']);
        if (!$res['ok']) return ['ok'=>false, 'error'=>$res['error'], 'changes'=>array_values($state['changes']), 'snapshot'=>$state['snapshot'], 'messages'=>agent_strip_system($messages), 'tokens'=>$tokens];
        $tokens += (int)($res['data']['usage']['total_tokens'] ?? 0);
        $msg = agent_output_to_message($res['data']);
        $messages[] = $msg;

        if (!empty($msg['content'])) $emit(['t'=>'text', 'text'=>$msg['content']]);   // AIの発話(「この修正をapp.jsに…」)

        if (empty($msg['tool_calls'])) {
            // 「作成した/修正した/入れる」等と言いながら実際に write_file していない → 一度だけ実行/確認を促す
            if (empty($state['changes']) && !$nudged
                && preg_match('/(作成し|書き込|書きま|修正し|変更し|直しま|追加し|更新し|反映し|入れま|入れる)/u', (string)$msg['content'])) {
                $nudged = true;
                // 内部の催促(ユーザーには見せない=_internal)。モデルには role:user として渡る。おまかせ時は確認でなく即実行を促す。
                $messages[] = ['role'=>'user', '_internal'=>true, 'content'=>$autonomous
                    ? 'あなたはまだ実際にはファイルへ書き込んでいません。おまかせモードなので確認は不要です。今すぐ write_file / make_dir を呼んで、必要なファイルを全文で作成・反映し、最後まで仕上げてください。完了していないのに完了したと言わないこと。'
                    : 'あなたはまだ実際にはファイルへ書き込んでいません。本当に反映するなら今すぐ write_file を全文で呼んで反映してください。反映してよいか不確かなら、書き込まずに「◯◯を◯◯に入れてよいですか?」とだけ確認してください。完了していないのに完了したと言わないこと。'];
                continue;
            }
            return $ret($msg['content']);   // 回答/確認/まとめで終了
        }
        foreach ($msg['tool_calls'] as $tc) {
            $name = $tc['function']['name'];
            $args = json_decode((string)$tc['function']['arguments'], true) ?: [];
            $emit(['t'=>'tool', 'name'=>$name, 'path'=>(string)($args['path'] ?? ''), 'summary'=>(string)($args['summary'] ?? '')]);   // 作業中の様子
            $result = agent_exec_tool($base, $workRel, $name, $args, $state);
            if (strpos($result, 'ERROR') === 0) $emit(['t'=>'tool_err', 'name'=>$name, 'path'=>(string)($args['path'] ?? ''), 'msg'=>$result]);
            $messages[] = ['role'=>'tool', 'tool_call_id'=>$tc['id'], 'content'=>$result];
        }
        if ($tokens > $tokenCap) return $ret('(トークン上限に達したため中断しました。「続けて」で再開できます)', 'tokens');
    }
    return $ret('(ステップ上限に達しました。「続けて」で残りの作業を続けられます)', 'steps');
}

// ========== 会話の永続化(フォルダ単位)+ スナップショット復元 ==========
function agent_store(string $dir): ?PDO {
    try {
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $db = new PDO('sqlite:' . $dir . '/agent_chat.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $db->exec('PRAGMA busy_timeout=2000');
        $db->exec('CREATE TABLE IF NOT EXISTS chat (user TEXT, folder TEXT, messages TEXT, updated INTEGER, PRIMARY KEY(user,folder))');
        $db->exec('CREATE TABLE IF NOT EXISTS memory (user TEXT, folder TEXT, notes TEXT, updated INTEGER, PRIMARY KEY(user,folder))');
        return $db;
    } catch (Throwable $e) { return null; }
}
function agent_chat_save(string $dir, string $user, string $folder, array $messages): void {
    $db = agent_store($dir); if (!$db) return;
    $st = $db->prepare('INSERT INTO chat (user,folder,messages,updated) VALUES (?,?,?,?)
        ON CONFLICT(user,folder) DO UPDATE SET messages=excluded.messages, updated=excluded.updated');
    $st->execute([$user, $folder, json_encode($messages, JSON_UNESCAPED_UNICODE), time()]);
}
function agent_chat_load(string $dir, string $user, string $folder): array {
    $db = agent_store($dir); if (!$db) return [];
    $st = $db->prepare('SELECT messages FROM chat WHERE user=? AND folder=?'); $st->execute([$user, $folder]);
    $j = json_decode((string)$st->fetchColumn(), true);
    return is_array($j) ? $j : [];
}
function agent_chat_clear(string $dir, string $user, string $folder): void {
    $db = agent_store($dir); if (!$db) return;
    $st = $db->prepare('DELETE FROM chat WHERE user=? AND folder=?'); $st->execute([$user, $folder]);
}

// ---- Codie のメモリ(フォルダ単位の覚え書き)。$C['_mem']=['dir','user','folder'] を使う。 ----
function agent_memory_get(array $C): string {
    $m = $C['_mem'] ?? null; if (!$m) return '';
    $db = agent_store($m['dir']); if (!$db) return '';
    $st = $db->prepare('SELECT notes FROM memory WHERE user=? AND folder=?'); $st->execute([$m['user'], $m['folder']]);
    return (string)$st->fetchColumn();
}
function agent_memory_save(array $C, string $notes): bool {
    $m = $C['_mem'] ?? null; if (!$m) return false;
    $db = agent_store($m['dir']); if (!$db) return false;
    $notes = mb_substr($notes, 0, 8000);
    $st = $db->prepare('INSERT INTO memory (user,folder,notes,updated) VALUES (?,?,?,?)
        ON CONFLICT(user,folder) DO UPDATE SET notes=excluded.notes, updated=excluded.updated');
    return $st->execute([$m['user'], $m['folder'], $notes, time()]);
}

/** 作業フォルダの構成をコンパクトな木で(毎ターン system に渡す。list_dir の反復を減らす)。 */
function agent_file_tree(string $base, string $workRel, int $max = 250): string {
    $root = agent_path($base, $workRel, '');
    if ($root === null || !is_dir($root)) return '(空)';
    $lines = []; $count = 0;
    try {
        $rii = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    } catch (Throwable $e) { return '(取得失敗)'; }
    foreach ($rii as $f) {
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (preg_match('#(^|/)(\.agent_snapshots|node_modules|\.git|vendor)(/|$)#', $rel)) continue;
        $depth = substr_count($rel, '/');
        if ($depth > 6) continue;
        $lines[] = str_repeat('  ', $depth) . basename($rel) . ($f->isDir() ? '/' : ' (' . $f->getSize() . 'B)');
        if (++$count >= $max) { $lines[] = '…(' . $max . '件超で省略)'; break; }
    }
    return $lines ? implode("\n", $lines) : '(空)';
}

/** スナップショット時点に作業フォルダを戻す(ターンの取り消し)。 */
function agent_restore(string $base, string $workRel, string $snapId): bool {
    if (!preg_match('/^\d{8}-\d{6}-[0-9a-f]{6}$/', $snapId)) return false;
    $snapData = $base . '/.agent_snapshots/' . $snapId . '/data';
    $workAbs  = agent_path($base, $workRel, '');
    if ($workAbs === null || !is_dir($snapData) || !is_dir($workAbs)) return false;
    $listRel = function (string $root): array {
        $out = [];
        if (!is_dir($root)) return $out;
        $rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($rii as $f) { if ($f->isFile()) $out[substr($f->getPathname(), strlen($root) + 1)] = $f->getPathname(); }
        return $out;
    };
    $snapFiles = $listRel($snapData);
    $workFiles = $listRel($workAbs);
    foreach ($workFiles as $rel => $abs) {                      // snap に無い=ターン中に作られた → 消す
        if (strpos($rel, '.agent_snapshots') === 0) continue;
        if (!isset($snapFiles[$rel])) @unlink($abs);
    }
    foreach ($snapFiles as $rel => $abs) {                      // snap の内容を書き戻す
        $to = $workAbs . '/' . $rel;
        @mkdir(dirname($to), 0755, true);
        @copy($abs, $to);
    }
    return true;
}
