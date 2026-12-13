<?php

declare(strict_types=1);

namespace MergeHtml\Server;

use Throwable;

require_once __DIR__ . '/app.php';

/**
 * 非公開運用ルート（MGH_HOME、例: /home/<account>/mergehtml）を起点に mghserver を起動する。
 *
 * 例外発生時はサーバーログへ記録し、閲覧者には共通の HTTP 500 応答を返す。
 */
function boot(?string $mghHome = null): void
{
    ini_set('display_errors', '0');
    try {
        run(null, $mghHome);
    } catch (Throwable $error) {
        error_log((string) $error);
        respond(500, 'Internal Server Error');
    }
}
