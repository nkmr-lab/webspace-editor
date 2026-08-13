<?php
/**
 * /var/www/fileapp/openai.php — OpenAI Responses API 共有アダプタ
 *
 * index.php(🤖 一発生成/ヒント)と agent.php(Codie エージェント)が共通で使う。
 * GPT-5 系は chat/completions 非対応(codex 等)のため Responses API に統一する。
 *
 * ここに集約する前は index.php と agent.php がほぼ同じ変換関数を二重に持っていた。
 * 実装は上位互換だった Codie 側(リトライ/孤立tool出力の除去/画像入力ブロック対応)に一本化。
 */

declare(strict_types=1);

/**
 * Responses API に POST する。
 *  - 429/5xx/通信断は最大3回リトライ(2s,4s バックオフ)。それ以外(4xx等)は即返す。
 *  - $onWait を渡すと応答待ち中に約10秒毎に呼ぶ(SSE ハートビート等、切断防止用)。
 * 返り値: 成功 ['ok'=>true,'data'=>配列] / 失敗 ['ok'=>false,'error'=>文言]
 */
function openai_responses_post(array $C, array $payload, ?callable $onWait = null): array {
    $lastErr = '通信に失敗しました';
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $ch = curl_init('https://api.openai.com/v1/responses');
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $C['openai_api_key'], 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 180,
        ];
        if ($onWait) {   // 応答待ち中に定期的にハートビート(curlの進捗コールバックから)
            $last = 0;
            $opts[CURLOPT_NOPROGRESS] = false;
            $opts[CURLOPT_PROGRESSFUNCTION] = function ($c, $dt, $dn, $ut, $un) use ($onWait, &$last) {
                $t = time();
                if ($t - $last >= 10) { $last = $t; try { $onWait(); } catch (Throwable $e) {} }
                return 0;
            };
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);

        if ($code === 200 && $raw !== false) {
            $data = json_decode((string)$raw, true);
            if (is_array($data)) return ['ok'=>true, 'data'=>$data];
            $lastErr = 'openai: 応答を解釈できませんでした';
        } elseif ($code === 0 || $raw === false) {
            $lastErr = '通信エラー' . ($cerr !== '' ? ('（' . $cerr . '）') : '');
        } else {
            $lastErr = 'openai ' . $code . ': ' . substr((string)$raw, 0, 200);
        }
        // リトライ対象: 通信断(code 0)/レート制限(429)/サーバ側一時障害(5xx)。それ以外(4xx等)は即返す。
        $retryable = ($code === 0 || $code === 429 || $code >= 500);
        if (!$retryable || $attempt === 3) break;
        if ($onWait) { try { $onWait(); } catch (Throwable $e) {} }
        sleep($attempt * 2);   // 2s, 4s バックオフ
    }
    return ['ok'=>false, 'error'=>$lastErr];
}

/** chat/completions 形式のツール定義 → Responses 形式(flat)。 */
function openai_tools_to_responses(array $tools): array {
    $out = [];
    foreach ($tools as $t) {
        $f = $t['function'] ?? [];
        $out[] = ['type'=>'function', 'name'=>$f['name'] ?? '', 'description'=>$f['description'] ?? '',
                  'parameters'=>$f['parameters'] ?? ['type'=>'object','properties'=>new stdClass()]];
    }
    return $out;
}

/**
 * chat 形式メッセージ列 → Responses の input 形式。
 *  - tool 結果は対応する function_call が直前に現れている時だけ通す(履歴切詰めの孤立対策)。
 *  - user/assistant の content が配列(画像入力 input_text/input_image ブロック)ならそのまま渡す。
 */
function openai_chat_to_input(array $messages): array {
    $input = [];
    $validCalls = [];   // 直前までに現れた function_call の call_id(対応する output だけ許可)
    foreach ($messages as $m) {
        $role = $m['role'] ?? '';
        if ($role === 'tool') {
            $cid = (string)($m['tool_call_id'] ?? '');
            if ($cid === '' || !isset($validCalls[$cid])) continue;   // 対応する呼び出しが無い結果は捨てる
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
            $content = $m['content'] ?? '';
            $input[] = ['role'=>($role ?: 'user'), 'content'=>is_array($content) ? $content : (string)$content];
        }
    }
    return $input;
}

/** Responses の output → フロントが期待する chat 形式の assistant メッセージ(content + tool_calls)。 */
function openai_output_to_message(array $data): array {
    $content = ''; $tool_calls = [];
    foreach ($data['output'] ?? [] as $item) {
        $t = $item['type'] ?? '';
        if ($t === 'message') {
            foreach ($item['content'] ?? [] as $c) if (($c['type'] ?? '') === 'output_text') $content .= $c['text'] ?? '';
        } elseif ($t === 'function_call') {
            $tool_calls[] = ['id'=>(string)($item['call_id'] ?? ''), 'type'=>'function',
                             'function'=>['name'=>(string)($item['name'] ?? ''), 'arguments'=>(string)($item['arguments'] ?? '{}')]];
        }
    }
    $msg = ['role'=>'assistant', 'content'=>$content];
    if ($tool_calls) $msg['tool_calls'] = $tool_calls;
    return $msg;
}

/** Responses の output からテキストのみ抽出(tool 無し・JSON 応答/ヒント用)。 */
function openai_output_text(array $data): string {
    $text = '';
    foreach ($data['output'] ?? [] as $item) {
        if (($item['type'] ?? '') === 'message') {
            foreach ($item['content'] ?? [] as $c) {
                if (($c['type'] ?? '') === 'output_text') { $text .= $c['text'] ?? ''; }
            }
        }
    }
    return $text;
}
