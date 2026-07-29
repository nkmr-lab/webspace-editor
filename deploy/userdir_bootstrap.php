<?php
// /etc/httpd/userdir_bootstrap.php — www プールの auto_prepend_file から全リクエストで実行される。
// 目的: 学生サイト(/home/<user>/public_html)のPHPだけ、エラーを画面に表示して「真っ白」を防ぐ(学習環境)。
// 本番アプリ(実ファイルがそれ以外)は何もせず素通りする。
// 判定は実行中の実ファイルパス SCRIPT_FILENAME で行う(userdir は DOCUMENT_ROOT が別のため)。
// 注意: この環境は error_log が php_admin_value で固定のため ini_set('error_log') は効かない。
//       画面表示(display_errors)は ini_set 可能なのでこれで可視化する。
$f = $_SERVER['SCRIPT_FILENAME'] ?? '';
if ($f !== '' && preg_match('#^/home/[^/]+/public_html/#', $f)) {
    error_reporting(E_ALL);
    @ini_set('display_errors', '1');
    @ini_set('html_errors', '1');
}
