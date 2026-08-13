<?php
/**
 * util.php — small shared utilities (base URL / JSON response / CSRF / MIME).
 * Function definitions only, no side effects.
 */

declare(strict_types=1);

function base_url(): string { return 'https://file.nkmr.io'; }

/** Emit JSON and exit. */
function json_out($data): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** CSRF token check for write actions (403 + exit on mismatch). */
function check_csrf(): void {
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!hash_equals($_SESSION['csrf'] ?? '', $t)) { http_response_code(403); exit('csrf'); }
}

/** Allow-list MIME for raw/download serving. Unknown -> octet-stream. */
function raw_mime(string $f): string {
    static $map = [
        'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif',
        'webp'=>'image/webp','bmp'=>'image/bmp','ico'=>'image/x-icon','svg'=>'image/svg+xml','avif'=>'image/avif',
        'pdf'=>'application/pdf',
        'mp3'=>'audio/mpeg','wav'=>'audio/wav','ogg'=>'audio/ogg','m4a'=>'audio/mp4','aac'=>'audio/aac',
        'mp4'=>'video/mp4','webm'=>'video/webm','mov'=>'video/quicktime','m4v'=>'video/x-m4v',
    ];
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    return $map[$ext] ?? 'application/octet-stream';
}
