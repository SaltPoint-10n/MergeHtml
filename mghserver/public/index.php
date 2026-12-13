<?php

declare(strict_types=1);

// PHP の開発サーバーおよび本番の Web サーバーから呼び出す入口。
require dirname(__DIR__) . '/app.php';

ini_set('display_errors', '0');
try {
    MergeHtml\Server\run();
} catch (Throwable $error) {
    // 設定や生成処理の例外はサーバーログに記録し、閲覧者には共通の 500 応答を返す。
    error_log((string) $error);
    MergeHtml\Server\respond(500, 'Internal Server Error');
}
