<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/RuntimeState.php';
require_once dirname(__DIR__) . '/src/Packager.php';
require_once dirname(__DIR__) . '/src/SiteStore.php';

use MergeHtml\Studio\Packager;
use MergeHtml\Studio\RuntimeState;
use MergeHtml\Studio\SiteStore;

function expect(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException($message);
    }
}

function runCli(array $args, string $cwd): array
{
    $proc = proc_open([PHP_BINARY, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    expect(is_resource($proc), 'CLI を起動できませんでした');
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

function httpCall(int $port, string $path, string $method = 'GET', array $headers = [], string $body = ''): array
{
    $headerLines = ['Host: ' . ($headers['Host'] ?? "127.0.0.1:$port")];
    foreach ($headers as $k => $v) {
        if (strtolower($k) === 'host') {
            continue;
        }
        $headerLines[] = "$k: $v";
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => $headerLines,
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 5,
    ]]);
    $raw = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $respHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    expect($respHeaders !== [], "HTTP 応答がありません: $method $path");
    $status = (int) explode(' ', $respHeaders[0])[1];
    $map = [];
    foreach (array_slice($respHeaders, 1) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $map[strtolower(trim($k))] = trim($v);
        }
    }
    return [$status, (string) $raw, $map];
}

function readSseUntil($sock, string $needle, float $timeoutSec = 3.0): string
{
    $buf = '';
    $deadline = microtime(true) + $timeoutSec;
    while (microtime(true) < $deadline) {
        $read = [$sock];
        $w = $e = null;
        $n = @stream_select($read, $w, $e, 0, 100000);
        if ($n > 0) {
            $chunk = @fread($sock, 8192);
            if (is_string($chunk) && $chunk !== '') {
                $buf .= $chunk;
                if (str_contains($buf, $needle)) {
                    return $buf;
                }
            }
        }
    }
    return $buf;
}

function removeDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        if ($file->isDir() && !$file->isLink()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($dir);
}

$project = dirname(__DIR__, 2);
$studioCli = "$project/mghstudio/index.php";
$tmp = sys_get_temp_dir() . '/mghstudio-test-' . bin2hex(random_bytes(6));
mkdir($tmp, 0777, true);
$siteA = "$tmp/siteA";
$siteB = "$tmp/siteB";
$zipFile = "$tmp/siteA.zip";
$exitCode = 0;

try {
    // 1. CLI init / pack / unpack テスト（新 conf/mghsite.json 構成）
    [$code, $out, $err] = runCli([$studioCli, 'init', $siteA], $project);
    expect($code === 0 && is_file("$siteA/conf/mghsite.json") && !is_file("$siteA/conf/mghconfig.json") && is_file("$siteA/contents/welcome.html"), "init 失敗: $out $err");

    [$code, $out, $err] = runCli([$studioCli, 'pack', $siteA, '-o', $zipFile], $project);
    expect($code === 0 && is_file($zipFile) && filesize($zipFile) > 100, "pack 失敗: $out $err");

    [$code, $out, $err] = runCli([$studioCli, 'unpack', $zipFile, $siteB], $project);
    expect($code === 0 && is_file("$siteB/conf/mghsite.json") && is_file("$siteB/template/default/page.html"), "unpack 失敗: $out $err");

    // 2. 空きポート確保 & --daemon 起動テスト
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    expect(is_resource($probe), '空きポートを取得できません');
    $addr = stream_socket_get_name($probe, false);
    $port = (int) substr($addr, strrpos($addr, ':') + 1);
    fclose($probe);

    [$code, $out, $err] = runCli([$studioCli, 'serve', $siteB, '--port', (string) $port, '--daemon'], $project);
    expect($code === 0 && str_contains($out, "http://127.0.0.1:$port/"), "serve --daemon 失敗: $out $err");

    try {
        // 3. GUI 本体と Simple Browser 向けセキュリティヘッダー・Studio ロゴ確認
        [$status, $html, $headers] = httpCall($port, '/');
        expect($status === 200 && str_contains($html, 'Merge HTML Studio'), 'GUI HTML 取得失敗');
        expect(str_contains($html, 'href="/assets/logo.svg"') && str_contains($html, 'src="/assets/logo.svg"'), 'Studio ロゴ表示とファビコン設定');
        [$logoStatus, $logoSvg, $logoHeaders] = httpCall($port, '/assets/logo.svg');
        expect($logoStatus === 200 && str_contains($logoHeaders['content-type'] ?? '', 'image/svg+xml')
            && str_contains($logoSvg, 'aria-label="Merge HTML Studio"'), 'Studio ロゴ SVG 配信確認');
        [$studioFavStatus, $studioFavSvg] = httpCall($port, '/favicon.ico');
        expect($studioFavStatus === 200 && str_contains($studioFavSvg, 'aria-label="Merge HTML Studio"'), 'Studio /favicon.ico 配信確認');
        expect(str_contains($html, 'sandbox="allow-scripts allow-same-origin allow-forms allow-popups"'), 'プレビュー iframe のトップ遷移防止 sandbox 設定');
        expect(!isset($headers['x-frame-options']), 'X-Frame-Options は Simple Browser / IDE プレビュー対応のため送出しないこと');
        expect(!str_contains($headers['content-security-policy'] ?? '', 'frame-ancestors'), 'CSP に frame-ancestors 制限を含めないこと');
        expect(preg_match('~name="mghstudio-token" content="([0-9a-f]+)"~', $html, $tm) === 1, '制御トークン埋め込み確認');
        $token = $tm[1];
        expect(preg_match('~name="mghstudio-preview-origin" content="http://127\.0\.0\.1:(\d+)"~', $html, $pm) === 1, 'プレビュー専用オリジン埋め込み確認');
        $previewPort = (int) $pm[1];
        expect($previewPort > 0 && $previewPort !== $port, 'プレビュー専用ポートが GUI ポートと分離されていること');

        // プレビュー専用ポートの分離検証（/preview/* のみ公開し、GUI・API は 404 拒否）
        [$pvRootStatus] = httpCall($previewPort, '/');
        [$pvApiStatus] = httpCall($previewPort, '/api/site');
        [$pvPageStatus, $pvPageHtml, $pvPageHeaders] = httpCall($previewPort, '/preview/top');
        expect($pvRootStatus === 404 && $pvApiStatus === 404, 'プレビュー専用ポートでは GUI・API ルートが 404 拒否されること');
        expect($pvPageStatus === 200 && !str_contains($pvPageHeaders['content-security-policy'] ?? '', 'sandbox'), 'プレビュー専用ポートでは /preview/* が正常配信されること');

        // GUI ポート直叩きの /preview/* は sandbox（allow-same-origin なし）で隔離されること
        [$guiPvStatus, , $guiPvHeaders] = httpCall($port, '/preview/top');
        expect($guiPvStatus === 200
            && str_contains($guiPvHeaders['content-security-policy'] ?? '', 'sandbox allow-forms allow-scripts allow-popups')
            && !str_contains($guiPvHeaders['content-security-policy'] ?? '', 'allow-same-origin'),
            'GUI ポートの /preview/* には allow-same-origin なしの sandbox CSP が付与されること');

        // Host 検証・トークン検証・別ポート Origin 拒否
        [$status] = httpCall($port, '/api/site', 'GET', ['Host' => 'evil.example']);
        expect($status === 400, '不正 Host は 400 で拒否');
        [$status] = httpCall($port, '/api/config', 'PUT', [], '{}');
        expect($status === 403, 'トークンなし PUT は 403 で拒否');
        [$status] = httpCall($port, '/api/config', 'PUT', [
            'X-MghStudio-Token' => $token,
            'Origin' => "http://127.0.0.1:$previewPort",
        ], '{}');
        expect($status === 403, 'プレビュー専用ポートなど別ポート Origin からの書き込み API は 403 で拒否');

        // 4. /api/site 取得 & 参照リンク検証
        [$status, $body] = httpCall($port, '/api/site');
        expect($status === 200, '/api/site 取得失敗');
        $siteData = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        expect(count($siteData['groups']) === 2 && count($siteData['contents']) === 1, '初期グループ/コンテンツ件数');
        $refs = $siteData['contents'][0]['refs'];
        expect($refs['template']['exists'] === true && count($refs['contents']) === 1 && count($refs['banners']) >= 1, '参照ファイルリンク分類');
        expect($siteData['check']['summary']['errorCount'] === 0, '初期サイトにチェックエラーなし');

        // 5. /api/config 2スコープ（site / studio）取得・検証エラー & 正常保存
        [$status, $allCfgRes] = httpCall($port, '/api/config');
        expect($status === 200, '/api/config 取得失敗');
        $allCfgJson = json_decode($allCfgRes, true, flags: JSON_THROW_ON_ERROR);
        expect(isset($allCfgJson['scopes']['site'], $allCfgJson['scopes']['studio'])
            && isset($allCfgJson['scopes']['site']['schema']['site.writeState'])
            && str_contains((string) ($allCfgJson['scopes']['site']['schema']['site.writeState']['desc'] ?? ''), 'アクセスカウンタ')
            && !isset($allCfgJson['scopes']['server']) && !isset($allCfgJson['scopes']['system']) && !isset($allCfgJson['scopes']['tool']),
            '2 種類の設定スコープ（site / studio）と site.writeState スキーマが取得できること');

        [$status] = httpCall($port, '/api/config?scope=server', 'PUT', ['X-MghStudio-Token' => $token], json_encode(['server.origin' => 'http://127.0.0.1:5000']));
        expect($status === 400, '分離済みの server スコープは 400 拒否');

        [$status] = httpCall($port, '/api/config?scope=system', 'PUT', ['X-MghStudio-Token' => $token], json_encode(['defaultSiteDir' => '../sites']));
        expect($status === 400, '管理外の system スコープは 400 拒否');

        [$status] = httpCall($port, '/api/config?scope=tool', 'PUT', ['X-MghStudio-Token' => $token], json_encode(['cmdToolEncode' => 'utf-8']));
        expect($status === 400, '管理外の tool スコープは 400 拒否');

        [$status] = httpCall($port, '/api/config?scope=site', 'PUT', ['X-MghStudio-Token' => $token], json_encode(['counter.fixedNumber' => -1]));
        expect($status === 400, '不正な counter.fixedNumber は 400');

        [$status] = httpCall($port, '/api/config?scope=studio', 'PUT', ['X-MghStudio-Token' => $token], json_encode(['server.host' => '0.0.0.0']));
        expect($status === 400, 'mghstudio server.host の 127.0.0.1 以外は 400 拒否');

        [$status, $cfgRes] = httpCall($port, '/api/config?scope=site', 'PUT', ['X-MghStudio-Token' => $token], json_encode(['site.defaultTitle' => '変更後タイトル']));
        expect($status === 200, 'mghsite.json 保存成功');
        $cfgJson = json_decode($cfgRes, true, flags: JSON_THROW_ON_ERROR);
        expect(($cfgJson['config']['raw']['site']['defaultTitle'] ?? '') === '変更後タイトル', 'mghsite.json 階層反映確認');

        // 6. /api/table グループ・コンテンツ CRUD & 並び替え（旧整数 option は 400 拒否）
        [$status] = httpCall($port, '/api/table/groups', 'POST', ['X-MghStudio-Token' => $token], json_encode([
            'group' => ['level' => 1, 'parent' => 'root', 'groupid' => 'badopt', 'caption' => '不正', 'option' => 4],
        ]));
        expect($status === 400, 'グループの旧整数 option は 400 拒否');

        [$status, $gRes] = httpCall($port, '/api/table/groups', 'POST', ['X-MghStudio-Token' => $token], json_encode([
            'group' => [
                'level' => 1,
                'parent' => 'root',
                'groupid' => 'news',
                'option' => ['menuDropdown' => false, 'menuBarPages' => false, 'groupMenuPages' => true],
                'contents' => [
                    'ja' => ['caption' => 'お知らせ', 'width' => 110],
                    'en' => ['caption' => 'News', 'width' => 130],
                ],
            ],
        ]));
        expect($status === 200, 'グループ追加成功');
        $gJson = json_decode($gRes, true, flags: JSON_THROW_ON_ERROR);
        expect(count($gJson['site']['groups']) === 3, 'グループ数が 3 になること');
        expect(($gJson['site']['groups'][2]['contents']['ja']['caption'] ?? '') === 'お知らせ'
            && ($gJson['site']['groups'][2]['contents']['en']['caption'] ?? '') === 'News',
            'groups[].contents が正しく保存・読み込みされること');

        [$status, $cRes] = httpCall($port, '/api/table/contents', 'POST', ['X-MghStudio-Token' => $token], json_encode([
            'content' => [
                'groupid' => 'news',
                'pageid' => 'news01',
                'template' => '${template}/page.html',
                'contents' => [
                    'ja' => ['caption' => '新着1', 'default' => true, 'content1' => 'contents/news01.html'],
                    'en' => ['caption' => 'News 1', 'content1' => 'contents/news01.html'],
                ],
            ],
        ]));
        expect($status === 200, 'コンテンツ追加成功');
        $cJson = json_decode($cRes, true, flags: JSON_THROW_ON_ERROR);
        expect($cJson['site']['check']['summary']['warningCount'] >= 1, '未作成 HTML 部品が W107 として自動検出されること');

        // 7. /api/asset 新規作成・パストラバーサル拒否・プレビュー確認
        [$status] = httpCall($port, '/api/asset?path=../conf/mghconfig.json');
        expect($status === 400, 'パストラバーサルは 400 拒否');

        $newsHtml = "<!DOCTYPE html>\n<html lang=\"ja\">\n<head>\n<meta charset=\"utf-8\">\n<title>新着ニュース</title>\n</head>\n<body>\n<p>テスト本文</p>\n</body>\n</html>\n";
        [$status, $aRes] = httpCall($port, '/api/asset', 'PUT', ['X-MghStudio-Token' => $token], json_encode([
            'path' => 'contents/news01.html',
            'content' => $newsHtml,
        ]));
        expect($status === 200, 'HTML 素材作成成功');
        $aJson = json_decode($aRes, true, flags: JSON_THROW_ON_ERROR);
        expect($aJson['check']['summary']['warningCount'] === 0, 'ファイル作成後に W107 が解消されること');

        // 8. プレビュー描画（runtime/data 状態ファイル更新・バナーローテーション・Simple Browser ヘッダー・既定ファビコン・個別ファイルプレビュー）
        [$status, $pageHtml, $pHeaders] = httpCall($port, '/preview/news01');
        expect($status === 200 && str_contains($pageHtml, '新着ニュース') && str_contains($pageHtml, 'テスト本文'), '結合ページプレビュー確認');
        expect(str_contains($pageHtml, 'サンプルバナー A'), '1 回目のプレビューで先頭バナーが表示されること');
        [$status2, $pageHtml2] = httpCall($port, '/preview/mgh?contentid=news01');
        expect($status2 === 200 && str_contains($pageHtml2, 'サンプルバナー B'), '2 回目のプレビューで次のバナーへローテートすること');
        [$statusEn, $pageHtmlEn] = httpCall($port, '/preview/news01/en');
        expect($statusEn === 200 && str_contains($pageHtmlEn, 'テスト本文') && str_contains($pageHtmlEn, 'href="../favicon.svg"'), '明示 contentid プレビュー（/preview/news01/en）が ../ 基準で描画されること');
        expect(str_contains($pageHtml, '<link rel="icon" type="image/svg+xml" href="./favicon.svg">'), 'サイト未設定時の既定ファビコン補完');
        [$pFavStatus, $pFavSvg, $pFavHeaders] = httpCall($port, '/preview/favicon.svg');
        expect($pFavStatus === 200 && str_contains($pFavHeaders['content-type'] ?? '', 'image/svg+xml')
            && str_contains($pFavSvg, 'aria-label="Merge HTML"'), 'プレビュー既定ファビコンに Merge HTML メインロゴを配信');
        expect(!isset($pHeaders['x-frame-options']) && !str_contains($pHeaders['content-security-policy'] ?? '', 'frame-ancestors'), 'プレビュー iframe の Simple Browser / IDE プレビュー対応ヘッダー');
        expect(is_file("$siteB/runtime/data/banner_counter.dat"), 'プレビュー描画で runtime/data/banner_counter.dat が更新されること');

        [$status, $tplPreview] = httpCall($port, '/preview/raw?path=template/default/page.html&markers=1');
        expect($status === 200 && str_contains($tplPreview, 'mgh:CONTENT type=&quot;body&quot;'), 'テンプレート mgh タグマーカー表示');

        [$status, $bannerPreview] = httpCall($port, '/preview/raw?path=contents/banner.html');
        expect($status === 200 && str_contains($bannerPreview, 'バナー #1') && str_contains($bannerPreview, 'バナー #2'), 'バナー区切りプレビュー');

        [$searchStatus, $searchHtml] = httpCall($port, '/preview/search?q=' . rawurlencode('テスト本文'));
        expect($searchStatus === 200 && str_contains($searchHtml, './news01') && str_contains($searchHtml, 'mghstudio-bridge'),
            'プレビュー /preview/search で記事本文が検索ヒットしブリッジ付きで返ること');

        // 9. SSE 自動リフレッシュ & CLI open (focus) テスト
        $sseSock = stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 3);
        expect(is_resource($sseSock), "SSE 接続失敗: $errstr");
        fwrite($sseSock, "GET /api/events HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nAccept: text/event-stream\r\n\r\n");
        stream_set_blocking($sseSock, false);
        $initChunk = readSseUntil($sseSock, 'event: connected', 2.0);
        expect(str_contains($initChunk, 'event: connected'), 'SSE connected イベント受信');

        [$code, $openOut, $openErr] = runCli([$studioCli, 'open', $siteB, '--content', 'news01'], $project);
        expect($code === 0 && str_contains($openOut, "contentid=news01"), "open コマンド失敗: $openOut $openErr");
        $focusChunk = readSseUntil($sseSock, 'event: focus', 2.0);
        expect(str_contains($focusChunk, 'event: focus') && str_contains($focusChunk, '"contentid":"news01"'), 'SSE focus イベント受信');

        // 外部編集（チャットによる直接編集相当）で SSE reload:asset が届くことを確認
        file_put_contents("$siteB/contents/news01.html", str_replace('テスト本文', '外部更新本文', $newsHtml));
        $assetChunk = readSseUntil($sseSock, 'event: reload:asset', 3.0);
        expect(str_contains($assetChunk, 'event: reload:asset') && str_contains($assetChunk, 'contents/news01.html'), '外部ファイル変更による SSE reload:asset 受信');

        // 外部による mghtable.json 変更で SSE reload:table が届くことを確認
        $tbl = json_decode((string) file_get_contents("$siteB/conf/mghtable.json"), true, flags: JSON_THROW_ON_ERROR);
        $tbl['pages'][1]['contents']['ja']['caption'] = '外部更新タイトル';
        file_put_contents("$siteB/conf/mghtable.json", json_encode($tbl, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        $tableChunk = readSseUntil($sseSock, 'event: reload:table', 3.0);
        expect(str_contains($tableChunk, 'event: reload:table'), '外部 mghtable.json 変更による SSE reload:table 受信');

        // 外部による mghsite.json 変更で SSE reload:config が届くことを確認
        $siteCfg = json_decode((string) file_get_contents("$siteB/conf/mghsite.json"), true, flags: JSON_THROW_ON_ERROR);
        $siteCfg['site']['defaultTitle'] = '外部更新サイト名';
        file_put_contents("$siteB/conf/mghsite.json", json_encode($siteCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        $cfgChunk = readSseUntil($sseSock, 'event: reload:config', 3.0);
        expect(str_contains($cfgChunk, 'event: reload:config'), '外部 mghsite.json 変更による SSE reload:config 受信');

        // 9.5. ヘッダーサイト切替・新規作成・確認付き削除テスト
        [$idxStatus, $idxHtml] = httpCall($port, '/');
        expect($idxStatus === 200
            && str_contains($idxHtml, 'id="site-select"')
            && str_contains($idxHtml, 'id="btn-new-site"')
            && str_contains($idxHtml, 'id="btn-delete-site"')
            && str_contains($idxHtml, 'id="modal-new-site"')
            && str_contains($idxHtml, 'id="modal-delete-site"'), 'ヘッダーサイト切替・新規作成・削除確認モーダル要素が存在すること');

        [$sitesStatus, $sitesRaw] = httpCall($port, '/api/sites');
        expect($sitesStatus === 200, 'GET /api/sites 失敗');
        $sitesData = json_decode($sitesRaw, true, flags: JSON_THROW_ON_ERROR);
        $siteNames = array_column($sitesData['sites'] ?? [], 'name');
        expect(in_array('siteA', $siteNames, true) && in_array('siteB', $siteNames, true), '同階層サイト（siteA / siteB）を自動検出');

        // サイト新規作成（自動切替 + SSE reload:site）
        $authHeaders = ['X-MghStudio-Token' => $token, 'Content-Type' => 'application/json; charset=utf-8'];
        [$createStatus, $createRaw] = httpCall($port, '/api/sites', 'POST', $authHeaders,
            json_encode(['name' => 'siteC', 'title' => '新規テストサイト'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        expect($createStatus === 200, "POST /api/sites 失敗: $createRaw");
        $createRes = json_decode($createRaw, true, flags: JSON_THROW_ON_ERROR);
        $siteC = $createRes['created'] ?? '';
        expect($siteC !== '' && is_file("$siteC/conf/mghsite.json") && ($createRes['site']['defaultTitle'] ?? '') === '新規テストサイト',
            '新規サイトパッケージ作成とタイトル反映・自動切替');
        $siteCreateChunk = readSseUntil($sseSock, 'event: reload:site', 2.0);
        expect(str_contains($siteCreateChunk, 'event: reload:site') && str_contains($siteCreateChunk, '"action":"create"'),
            'サイト作成時の SSE reload:site 受信');

        // サイト切替（siteA へ切替）
        $siteAPath = str_replace('\\', '/', (string) realpath($siteA));
        [$swStatus, $swRaw] = httpCall($port, '/api/sites/switch', 'POST', $authHeaders,
            json_encode(['path' => $siteAPath], JSON_THROW_ON_ERROR));
        expect($swStatus === 200, "POST /api/sites/switch 失敗: $swRaw");
        $swRes = json_decode($swRaw, true, flags: JSON_THROW_ON_ERROR);
        expect(($swRes['site']['siteName'] ?? '') === 'siteA', 'siteA へのサイト切替が反映されること');

        // サイト削除：confirm 未指定/false は拒否されディレクトリが残ること
        [$delRejectStatus] = httpCall($port, '/api/sites', 'DELETE', $authHeaders,
            json_encode(['path' => $siteC, 'confirm' => false], JSON_THROW_ON_ERROR));
        expect($delRejectStatus === 400 && is_dir($siteC), '確認なしサイト削除は 400 で拒否されること');

        // サイト削除：現在選択中サイト（siteC へ戻してから）を confirm: true で削除し、別サイトへ自動切替されること
        [$swBackC] = httpCall($port, '/api/sites/switch', 'POST', $authHeaders,
            json_encode(['path' => $siteC], JSON_THROW_ON_ERROR));
        expect($swBackC === 200, 'siteC への再切替');
        [$delStatus, $delRaw] = httpCall($port, '/api/sites', 'DELETE', $authHeaders,
            json_encode(['path' => $siteC, 'confirm' => true], JSON_THROW_ON_ERROR));
        clearstatcache(true, $siteC);
        expect($delStatus === 200 && !is_dir($siteC), "confirm: true でサイト削除完了 (status=$delStatus)");
        $delRes = json_decode($delRaw, true, flags: JSON_THROW_ON_ERROR);
        expect(in_array($delRes['site']['siteName'] ?? '', ['siteA', 'siteB'], true), '削除後に同階層の既存サイトへ自動切替されること');

        // 9.6. リリースコンフィグセット CRUD & mghtool release パッケージ作成 API テスト
        $relName = 'test-rel-' . bin2hex(random_bytes(3));
        $relOut = "$tmp/release-out";
        try {
            [$relListStatus, $relListRaw] = httpCall($port, '/api/releases');
            expect($relListStatus === 200, 'GET /api/releases 失敗');
            $relListJson = json_decode($relListRaw, true, flags: JSON_THROW_ON_ERROR);
            expect(is_array($relListJson['availableSites'] ?? null) && count($relListJson['availableSites']) >= 1, '利用可能サイト一覧が返ること');

            [$relSaveStatus, $relSaveRaw] = httpCall($port, '/api/releases', 'PUT', $authHeaders, json_encode([
                'config' => [
                    'configVer' => '2.0.0',
                    'release' => ['name' => $relName, 'description' => '自動テスト用', 'outputDir' => $relOut, 'httpsRedirect' => true],
                    'server' => ['origin' => 'https://example.sakura.ne.jp', 'dataDir' => '../data', 'upperLevelAccess' => false],
                    'sites' => [['siteDir' => str_replace('\\', '/', (string) realpath($siteB)), 'enabled' => true, 'default' => true]],
                    'log' => ['file' => '../logs/mghserver.log', 'maxSize' => 1024000],
                    'lock' => ['dir' => '${dataDir}/locks', 'retryCount' => 50, 'waitTime' => 0.2, 'timeOut' => 10],
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            expect($relSaveStatus === 200, "PUT /api/releases 失敗: $relSaveRaw");
            $relSaveJson = json_decode($relSaveRaw, true, flags: JSON_THROW_ON_ERROR);
            expect(($relSaveJson['saved']['config']['sites'][0]['default'] ?? false) === true,
                '既定サイト（default: true）がリリース設定へ保存されること');

            // 同一ホストで default: true が重複している場合は 400 エラーになること
            [$relDupStatus] = httpCall($port, '/api/releases', 'PUT', $authHeaders, json_encode([
                'config' => [
                    'configVer' => '2.0.0',
                    'release' => ['name' => $relName, 'description' => '重複テスト', 'outputDir' => $relOut, 'httpsRedirect' => true],
                    'server' => ['origin' => 'https://example.sakura.ne.jp', 'dataDir' => '../data', 'upperLevelAccess' => false],
                    'sites' => [
                        ['siteDir' => str_replace('\\', '/', (string) realpath($siteB)), 'enabled' => true, 'default' => true],
                        ['siteDir' => str_replace('\\', '/', (string) realpath($siteA)), 'enabled' => true, 'default' => true],
                    ],
                    'log' => ['file' => '../logs/mghserver.log', 'maxSize' => 1024000],
                    'lock' => ['dir' => '${dataDir}/locks', 'retryCount' => 50, 'waitTime' => 0.2, 'timeOut' => 10],
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            expect($relDupStatus === 400, "同一ホストの既定サイト重複が 400 で拒否されること (got $relDupStatus)");

            [$relBuildStatus, $relBuildRaw] = httpCall($port, '/api/releases/build', 'POST', $authHeaders, json_encode([
                'name' => $relName,
                'outputDir' => $relOut,
                'openExplorer' => false,
                'lang' => 'ja',
            ], JSON_THROW_ON_ERROR));
            expect($relBuildStatus === 200, "POST /api/releases/build 失敗: $relBuildRaw");
            $relBuildJson = json_decode($relBuildRaw, true, flags: JSON_THROW_ON_ERROR);
            $builtServerJson = json_decode((string) file_get_contents("$relOut/conf/mghserver.json"), true, flags: JSON_THROW_ON_ERROR);
            expect(($relBuildJson['ok'] ?? false) === true && is_file("$relOut/public/index.php") && is_file("$relOut/conf/mghserver.json")
                && ($builtServerJson['sites'][0]['default'] ?? false) === true
                && str_contains((string) ($relBuildJson['log'] ?? ''), '処理が完了しました'),
                'GUI API 経由（lang=ja）で 1 フォルダ完結の公開パッケージと default: true・日本語ログが生成されること');

            // 既定サイトなし（default 省略）で保存・更新できること
            [$relNoDefStatus, $relNoDefRaw] = httpCall($port, '/api/releases', 'PUT', $authHeaders, json_encode([
                'originalName' => $relName,
                'config' => [
                    'configVer' => '2.0.0',
                    'release' => ['name' => $relName, 'description' => '既定なしテスト', 'outputDir' => $relOut, 'httpsRedirect' => true],
                    'server' => ['origin' => 'https://example.sakura.ne.jp', 'dataDir' => '../data', 'upperLevelAccess' => false],
                    'sites' => [['siteDir' => str_replace('\\', '/', (string) realpath($siteB)), 'enabled' => true]],
                    'log' => ['file' => '../logs/mghserver.log', 'maxSize' => 1024000],
                    'lock' => ['dir' => '${dataDir}/locks', 'retryCount' => 50, 'waitTime' => 0.2, 'timeOut' => 10],
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            expect($relNoDefStatus === 200, "既定サイトなし保存に失敗: $relNoDefRaw");
            $relNoDefJson = json_decode($relNoDefRaw, true, flags: JSON_THROW_ON_ERROR);
            expect(!array_key_exists('default', $relNoDefJson['saved']['config']['sites'][0]),
                '既定サイトなしのとき default キーが省略されること');

            [$relBuildEnStatus, $relBuildEnRaw] = httpCall($port, '/api/releases/build', 'POST', $authHeaders, json_encode([
                'name' => $relName,
                'outputDir' => $relOut,
                'openExplorer' => false,
                'lang' => 'en',
            ], JSON_THROW_ON_ERROR));
            expect($relBuildEnStatus === 200, "POST /api/releases/build (en) 失敗: $relBuildEnRaw");
            $relBuildEnJson = json_decode($relBuildEnRaw, true, flags: JSON_THROW_ON_ERROR);
            expect(($relBuildEnJson['ok'] ?? false) === true && str_contains((string) ($relBuildEnJson['log'] ?? ''), 'process complete!'),
                'GUI API 経由（lang=en）で英語ログが生成されること');

            // 無関係な既存ディレクトリはリリースビルドで強制削除されないこと
            $unrelatedOut = "$tmp/unrelated-release-target";
            mkdir($unrelatedOut, 0777, true);
            file_put_contents("$unrelatedOut/important.txt", 'keep');
            [$relBadOutStatus] = httpCall($port, '/api/releases/build', 'POST', $authHeaders, json_encode([
                'name' => $relName,
                'outputDir' => $unrelatedOut,
                'openExplorer' => false,
                'lang' => 'ja',
            ], JSON_THROW_ON_ERROR));
            expect($relBadOutStatus === 500 && is_file("$unrelatedOut/important.txt"),
                '無関係な既存ディレクトリへのリリース出力は拒否されファイルが保護されること');
        } finally {
            httpCall($port, '/api/releases', 'DELETE', $authHeaders, json_encode(['name' => $relName], JSON_THROW_ON_ERROR));
        }

        // 9.6b. 静的リリースコンフィグセット（release.type = "static"）の保存・バリデーション・出力テスト
        $staticRelName = 'test-static-rel-' . bin2hex(random_bytes(3));
        $staticRelOut = "$tmp/static-release-out";
        try {
            [$stListStatus, $stListRaw] = httpCall($port, '/api/releases');
            expect($stListStatus === 200, 'GET /api/releases (static check) 失敗');
            $stListJson = json_decode($stListRaw, true, flags: JSON_THROW_ON_ERROR);
            $hasGroupsAndTargets = false;
            foreach ($stListJson['availableSites'] ?? [] as $av) {
                if (is_array($av['groups'] ?? null) && is_array($av['targets'] ?? null) && count($av['targets']) > 0) {
                    $hasGroupsAndTargets = true;
                    break;
                }
            }
            expect($hasGroupsAndTargets, 'GET /api/releases の availableSites に groups / targets が含まれること');

            // sites 空は 400 拒否
            [$stEmptySitesStatus] = httpCall($port, '/api/releases', 'PUT', $authHeaders, json_encode([
                'configVer' => '2.0.0',
                'release' => ['name' => $staticRelName, 'type' => 'static', 'description' => '異常系', 'outputDir' => $staticRelOut],
                'static' => ['pack' => true, 'clear' => false, 'sites' => []],
            ], JSON_THROW_ON_ERROR));
            expect($stEmptySitesStatus === 400, '静的リリース設定で sites 空は 400 拒否されること');

            // mode=group で groupId 空は 400 拒否
            [$stBadGroupStatus] = httpCall($port, '/api/releases', 'PUT', $authHeaders, json_encode([
                'configVer' => '2.0.0',
                'release' => ['name' => $staticRelName, 'type' => 'static', 'description' => '異常系', 'outputDir' => $staticRelOut],
                'static' => [
                    'pack' => true,
                    'clear' => false,
                    'sites' => [
                        ['siteDir' => '../../../sites/reference', 'mode' => 'group', 'groupId' => '', 'targetId' => ''],
                    ],
                ],
            ], JSON_THROW_ON_ERROR));
            expect($stBadGroupStatus === 400, '静的リリース設定で mode=group かつ groupId 空は 400 拒否されること');

            // 複数サイト（reference=all, tutorial=target）で保存
            [$stSaveStatus, $stSaveRaw] = httpCall($port, '/api/releases', 'PUT', $authHeaders, json_encode([
                'configVer' => '2.0.0',
                'release' => ['name' => $staticRelName, 'type' => 'static', 'description' => '静的テスト用', 'outputDir' => $staticRelOut],
                'static' => [
                    'pack' => true,
                    'clear' => true,
                    'sites' => [
                        ['siteDir' => '../../../sites/reference', 'mode' => 'all', 'groupId' => '', 'targetId' => ''],
                        ['siteDir' => '../../../sites/tutorial', 'mode' => 'target', 'groupId' => '', 'targetId' => 'top'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR));
            expect($stSaveStatus === 200, "PUT /api/releases (static) 失敗: $stSaveRaw");
            $stSaveJson = json_decode($stSaveRaw, true, flags: JSON_THROW_ON_ERROR);
            expect(($stSaveJson['saved']['config']['release']['type'] ?? '') === 'static'
                && !isset($stSaveJson['saved']['config']['server'])
                && count($stSaveJson['saved']['config']['static']['sites'] ?? []) === 2,
                '静的リリース設定は type=static かつ static.sites[] で保存され server セクションを含まないこと');

            // 静的ビルド実行（複数サイト、各サイト outputDir/<サイト名>/ 配下へ出力）
            [$stBuildStatus, $stBuildRaw] = httpCall($port, '/api/releases/build', 'POST', $authHeaders, json_encode([
                'name' => $staticRelName,
                'outputDir' => $staticRelOut,
                'openExplorer' => false,
                'lang' => 'ja',
            ], JSON_THROW_ON_ERROR));
            expect($stBuildStatus === 200, "POST /api/releases/build (static multi) 失敗: $stBuildRaw");
            $stBuildJson = json_decode($stBuildRaw, true, flags: JSON_THROW_ON_ERROR);
            expect(($stBuildJson['ok'] ?? false) === true
                && ($stBuildJson['type'] ?? '') === 'static'
                && ($stBuildJson['siteCount'] ?? 0) === 2
                && ($stBuildJson['fileCount'] ?? 0) > 0
                && is_file("$staticRelOut/reference/top.html")
                && is_file("$staticRelOut/tutorial/top.html")
                && str_contains((string) ($stBuildJson['log'] ?? ''), '処理が完了しました'),
                '静的リリースビルド (複数サイト) で各サイトフォルダ配下に HTML が生成されること');

            // 1 サイトのみでも常に outputDir/<サイト名>/ 配下へ出力されること
            $staticSingleOut = "$tmp/static-release-single";
            [$stSingleSaveStatus] = httpCall($port, '/api/releases', 'PUT', $authHeaders, json_encode([
                'configVer' => '2.0.0',
                'release' => ['name' => $staticRelName, 'type' => 'static', 'description' => '単一サイト単一ページ', 'outputDir' => $staticSingleOut],
                'static' => [
                    'pack' => false,
                    'clear' => true,
                    'sites' => [
                        ['siteDir' => '../../../sites/reference', 'mode' => 'target', 'groupId' => '', 'targetId' => 'top'],
                    ],
                ],
            ], JSON_THROW_ON_ERROR));
            expect($stSingleSaveStatus === 200, '静的リリース設定 (1サイト mode=target) の保存に成功すること');
            [$stSingleBuildStatus, $stSingleBuildRaw] = httpCall($port, '/api/releases/build', 'POST', $authHeaders, json_encode([
                'name' => $staticRelName,
                'outputDir' => $staticSingleOut,
                'openExplorer' => false,
                'lang' => 'en',
            ], JSON_THROW_ON_ERROR));
            expect($stSingleBuildStatus === 200, "POST /api/releases/build (static target) 失敗: $stSingleBuildRaw");
            $stSingleBuildJson = json_decode($stSingleBuildRaw, true, flags: JSON_THROW_ON_ERROR);
            expect(($stSingleBuildJson['ok'] ?? false) === true
                && ($stSingleBuildJson['siteCount'] ?? 0) === 1
                && is_file("$staticSingleOut/reference/top.html")
                && !is_file("$staticSingleOut/top.html")
                && str_contains((string) ($stSingleBuildJson['log'] ?? ''), 'process complete!'),
                '1 サイトのみの静的ビルドでも常に outputDir/<サイト名>/ 配下へ出力されること');
        } finally {
            httpCall($port, '/api/releases', 'DELETE', $authHeaders, json_encode(['name' => $staticRelName], JSON_THROW_ON_ERROR));
        }

        // stop コマンド用に siteB へ戻す
        $siteBPath = str_replace('\\', '/', (string) realpath($siteB));
        [$swBackB] = httpCall($port, '/api/sites/switch', 'POST', $authHeaders,
            json_encode(['path' => $siteBPath], JSON_THROW_ON_ERROR));
        expect($swBackB === 200, 'siteB への復帰切替');

        // 9.6c. configVer 2.0.0 互換と 2.1.0 変換 API テスト
        expect(str_contains($idxHtml, 'id="legacy-config-banner"')
            && str_contains($idxHtml, 'id="modal-config-upgrade"')
            && str_contains($idxHtml, 'id="btn-confirm-config-upgrade"'),
            '旧バージョン設定の変換確認バナー・モーダル要素が存在すること');
        $legacySite = "$tmp/legacy-site";
        exec('php ' . escapeshellarg(dirname(__DIR__) . '/index.php') . ' init ' . escapeshellarg($legacySite));
        $legacyCfgPath = "$legacySite/conf/mghsite.json";
        $legacyCfg = json_decode((string) file_get_contents($legacyCfgPath), true, flags: JSON_THROW_ON_ERROR);
        expect(($legacyCfg['configVer'] ?? '') === '2.1.0', 'init で生成される新規サイトの configVer は 2.1.0 であること');
        $legacyCfg['configVer'] = '2.0.0';
        unset($legacyCfg['responsive'], $legacyCfg['site']['templateTablet'], $legacyCfg['site']['templateMobile']);
        file_put_contents($legacyCfgPath, json_encode($legacyCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        [$swLegacy] = httpCall($port, '/api/sites/switch', 'POST', $authHeaders,
            json_encode(['path' => str_replace('\\', '/', (string) realpath($legacySite))], JSON_THROW_ON_ERROR));
        expect($swLegacy === 200, '旧バージョン (2.0.0) サイトへ切替できること');
        [$legacySiteStatus, $legacySiteRaw] = httpCall($port, '/api/site');
        $legacySiteJson = json_decode($legacySiteRaw, true, flags: JSON_THROW_ON_ERROR);
        expect($legacySiteStatus === 200 && ($legacySiteJson['configStatus']['needsUpgrade'] ?? false) === true,
            '2.0.0 サイト読み込み時に configStatus.needsUpgrade=true が返ること');
        [$upStatus, $upRaw] = httpCall($port, '/api/config/upgrade', 'POST', $authHeaders, json_encode(['scope' => 'site'], JSON_THROW_ON_ERROR));
        expect($upStatus === 200, "POST /api/config/upgrade 失敗: $upRaw");
        $upgradedDisk = json_decode((string) file_get_contents($legacyCfgPath), true, flags: JSON_THROW_ON_ERROR);
        expect(($upgradedDisk['configVer'] ?? '') === '2.1.0'
            && isset($upgradedDisk['responsive']['tabletMaxWidth'], $upgradedDisk['responsive']['mobileMaxWidth'])
            && array_key_exists('templateTablet', $upgradedDisk['site'])
            && array_key_exists('templateMobile', $upgradedDisk['site']),
            '変換 API により configVer 2.1.0 と responsive / templateTablet / templateMobile が書き込まれること');
        [$swBackB2] = httpCall($port, '/api/sites/switch', 'POST', $authHeaders,
            json_encode(['path' => $siteBPath], JSON_THROW_ON_ERROR));
        expect($swBackB2 === 200, 'siteB への再復帰切替');

        // 9.7. ファイル一覧・参照元解析・テンプレート付き新規作成・複数削除 API テスト
        expect(str_contains($idxHtml, 'id="left-tab-pages"')
            && str_contains($idxHtml, 'id="left-tab-files"')
            && str_contains($idxHtml, 'class="left-tab-icon"')
            && str_contains($idxHtml, 'id="btn-tree-expand-toggle"')
            && str_contains($idxHtml, 'id="btn-file-tree-expand-toggle"')
            && str_contains($idxHtml, 'id="file-tree-container"')
            && str_contains($idxHtml, 'id="btn-filter-unreferenced"')
            && str_contains($idxHtml, 'id="modal-new-file"')
            && str_contains($idxHtml, 'id="modal-delete-files"')
            && str_contains($idxHtml, 'src="/assets/vendor/ace/ace.js"')
            && str_contains($idxHtml, 'id="asset-ace-editor"')
            && str_contains($idxHtml, 'id="asset-syntax-status"')
            && str_contains($idxHtml, 'id="modal-syntax-warn"')
            && str_contains($idxHtml, 'id="btn-confirm-force-save"'),
            '左ペインタブ・ファイル一覧・Ace Editor・構文警告モーダル要素が存在すること');

        [$aceStatus, $aceBody, $aceHeaders] = httpCall($port, '/assets/vendor/ace/ace.js');
        expect($aceStatus === 200 && str_contains($aceHeaders['content-type'] ?? '', 'text/javascript') && strlen($aceBody) > 10000,
            'Ace Editor 本体 (/assets/vendor/ace/ace.js) が配信されること');
        [$wHtmlStatus] = httpCall($port, '/assets/vendor/ace/worker-html.js');
        [$wCssStatus] = httpCall($port, '/assets/vendor/ace/worker-css.js');
        expect($wHtmlStatus === 200 && $wCssStatus === 200, 'Ace 構文チェック用 Worker (HTML / CSS) が配信されること');
        [$aceBadStatus] = httpCall($port, '/assets/vendor/ace/../../index.html');
        expect($aceBadStatus === 404, 'Ace アセットのパストラバーサルは 404 拒否されること');
        expect(str_contains($headers['content-security-policy'] ?? '', "worker-src 'self' blob:"), 'CSP で Ace Worker (self / blob) が許可されていること');

        [$filesStatus, $filesRaw] = httpCall($port, '/api/files');
        expect($filesStatus === 200, "GET /api/files 失敗: $filesRaw");
        $filesData = json_decode($filesRaw, true, flags: JSON_THROW_ON_ERROR);
        $topDirs = [];
        foreach ($filesData['tree'] ?? [] as $node) {
            if (($node['type'] ?? '') === 'dir') {
                $topDirs[$node['name']] = $node['folderKind'] ?? '';
            }
        }
        expect(($topDirs['conf'] ?? '') === 'conf'
            && ($topDirs['contents'] ?? '') === 'contents'
            && ($topDirs['template'] ?? '') === 'template'
            && ($topDirs['runtime'] ?? '') === 'runtime',
            'フォルダ種別（conf / contents / template / runtime）が正しく判定されること');
        expect(count($filesData['references']['contents/news01.html'] ?? []) >= 1
            && count($filesData['references']['template/default/page.html'] ?? []) >= 1
            && count($filesData['references']['conf/mghtable.json'] ?? []) >= 1
            && count($filesData['references']['conf/mghsite.json'] ?? []) >= 1,
            'mghtable.json / mghsite.json からのファイル参照が逆引きされること');

        // 読み取り専用ファイル取得 & パストラバーサル拒否 & SVG raw 配信の sandbox CSP 検証
        [$fcStatus, $fcRaw] = httpCall($port, '/api/file-content?path=conf/mghsite.json');
        expect($fcStatus === 200 && str_contains($fcRaw, 'configVer'), 'GET /api/file-content で conf/mghsite.json を閲覧できること');
        [$fcBadStatus] = httpCall($port, '/api/file-content?path=../siteA/conf/mghsite.json');
        expect($fcBadStatus === 400, 'GET /api/file-content のパストラバーサルは 400 拒否');

        file_put_contents("$siteB/contents/test_icon.svg", '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        [$rawSvgStatus, , $rawSvgHeaders] = httpCall($port, '/api/file-raw?path=contents/test_icon.svg');
        $rawSvgCsp = $rawSvgHeaders['content-security-policy'] ?? '';
        expect($rawSvgStatus === 200 && str_contains($rawSvgCsp, "default-src 'none'") && str_contains($rawSvgCsp, 'sandbox'),
            'GET /api/file-raw の SVG 配信に厳格な sandbox CSP が付与されること');
        @unlink("$siteB/contents/test_icon.svg");

        // /api/asset の非許可拡張子・Windows 予約名拒否
        [$badAssetExtStatus] = httpCall($port, '/api/asset', 'PUT', $authHeaders, json_encode([
            'path' => 'contents/shell.php',
            'content' => '<?php echo 1;',
        ], JSON_THROW_ON_ERROR));
        expect($badAssetExtStatus === 400 && !is_file("$siteB/contents/shell.php"), 'PUT /api/asset は .php 等の非許可拡張子を 400 拒否');
        [$badAssetResStatus] = httpCall($port, '/api/asset', 'PUT', $authHeaders, json_encode([
            'path' => 'contents/CON.html',
            'content' => '<p>x</p>',
        ], JSON_THROW_ON_ERROR));
        expect($badAssetResStatus === 400, 'PUT /api/asset は Windows 予約ファイル名を 400 拒否');

        // テンプレート付き新規ファイル作成（HTML / CSS / JS）とエラー検証
        [$newNoTok] = httpCall($port, '/api/files', 'POST', [], json_encode(['path' => 'contents/unauth.html', 'templateKind' => 'html_content']));
        expect($newNoTok === 403, 'トークンなし POST /api/files は 403 拒否');
        [$newBadExt] = httpCall($port, '/api/files', 'POST', $authHeaders, json_encode(['path' => 'contents/bad.txt', 'templateKind' => 'css']));
        expect($newBadExt === 400, 'テンプレート種別と不一致の拡張子は 400 拒否');
        [$newTrav] = httpCall($port, '/api/files', 'POST', $authHeaders, json_encode(['path' => '../escape.html', 'templateKind' => 'html_content']));
        expect($newTrav === 400, 'POST /api/files のパストラバーサルは 400 拒否');

        [$crHtmlStatus, $crHtmlRaw] = httpCall($port, '/api/files', 'POST', $authHeaders, json_encode([
            'path' => 'contents/orphan_doc.html',
            'templateKind' => 'html_content',
            'title' => '孤立ドキュメント',
        ], JSON_UNESCAPED_UNICODE));
        expect($crHtmlStatus === 200 && is_file("$siteB/contents/orphan_doc.html") && str_contains((string) file_get_contents("$siteB/contents/orphan_doc.html"), '孤立ドキュメント'),
            'HTML テンプレート付き新規作成が成功すること');

        [$crCssStatus] = httpCall($port, '/api/files', 'POST', $authHeaders, json_encode([
            'path' => 'template/default/extra.css',
            'templateKind' => 'css',
            'title' => '追加スタイル',
        ], JSON_UNESCAPED_UNICODE));
        expect($crCssStatus === 200 && is_file("$siteB/template/default/extra.css") && str_contains((string) file_get_contents("$siteB/template/default/extra.css"), '@charset "utf-8";'),
            'CSS テンプレート付き新規作成が成功すること');

        [$crJsStatus, $crJsRaw] = httpCall($port, '/api/files', 'POST', $authHeaders, json_encode([
            'path' => 'template/default/extra.js',
            'templateKind' => 'js',
            'title' => '追加スクリプト',
        ], JSON_UNESCAPED_UNICODE));
        expect($crJsStatus === 200 && is_file("$siteB/template/default/extra.js") && str_contains((string) file_get_contents("$siteB/template/default/extra.js"), "'use strict';"),
            'JS テンプレート付き新規作成が成功すること');
        $crJsJson = json_decode($crJsRaw, true, flags: JSON_THROW_ON_ERROR);
        expect(($crJsJson['files']['summary']['unreferencedCount'] ?? 0) >= 3, '新規作成した未参照 3 ファイルが unreferenced としてカウントされること');

        // 既存ファイル上書き作成拒否
        [$dupStatus] = httpCall($port, '/api/files', 'POST', $authHeaders, json_encode([
            'path' => 'contents/orphan_doc.html',
            'templateKind' => 'html_content',
        ]));
        expect($dupStatus === 400, '既存ファイルの上書き新規作成は 400 拒否');

        // 複数ファイル削除：保護チェック・confirm チェック・一括削除確認
        [$delFilesNoConfirm] = httpCall($port, '/api/files', 'DELETE', $authHeaders, json_encode([
            'paths' => ['contents/orphan_doc.html'],
            'confirm' => false,
        ]));
        expect($delFilesNoConfirm === 400, 'confirm: false のファイル削除は 400 拒否');

        [$delProtected] = httpCall($port, '/api/files', 'DELETE', $authHeaders, json_encode([
            'paths' => ['conf/mghsite.json'],
            'confirm' => true,
        ]));
        expect($delProtected === 400 && is_file("$siteB/conf/mghsite.json"), 'conf/mghsite.json は保護対象として削除拒否されること');

        [$delMultiStatus, $delMultiRaw] = httpCall($port, '/api/files', 'DELETE', $authHeaders, json_encode([
            'paths' => ['contents/orphan_doc.html', 'template/default/extra.css', 'template/default/extra.js'],
            'confirm' => true,
        ]));
        expect($delMultiStatus === 200, "複数ファイル一括削除失敗: $delMultiRaw");
        clearstatcache();
        expect(!is_file("$siteB/contents/orphan_doc.html")
            && !is_file("$siteB/template/default/extra.css")
            && !is_file("$siteB/template/default/extra.js"),
            '選択した 3 ファイルが一括削除されること');

        fclose($sseSock);
    } finally {
        // 10. stop コマンドで停止確認
        [$stopCode, $stopOut, $stopErr] = runCli([$studioCli, 'stop', $siteB], $project);
        expect($stopCode === 0, "stop コマンド失敗: $stopOut $stopErr");
        expect(RuntimeState::load($siteB) === null, '停止後にランタイム状態ファイルが消去されること');
    }

    // 11. 実サイト（sites/reference/）に対する SiteStore 読み込み・描画・診断チェック
    $realStore = new SiteStore("$project/sites/reference", $project);
    $realSummary = $realStore->getSiteSummary();
    expect(count($realSummary['groups']) >= 10 && count($realSummary['contents']) >= 30, '実 sites/reference テーブル読込');
    $topPage = null;
    foreach ($realSummary['contents'] as $c) {
        if (($c['raw']['pageid'] ?? '') === 'top') {
            $topPage = $c;
            break;
        }
    }
    expect($topPage !== null && $topPage['refs']['template'] !== null && count($topPage['refs']['contents']) >= 1, 'top のテンプレート・コンテントリンク抽出');
    expect(($realSummary['check']['summary']['errorCount'] ?? -1) === 0, '同梱 sites/reference テーブルに診断エラーがないこと');
    $mergedReal = $realStore->renderMergedPage('top', 'http://127.0.0.1:5173');
    expect(str_contains($mergedReal, 'mghstudio-bridge') && str_contains($mergedReal, 'window.setLocation = function'), '実サイトページのマージ描画とメニュー遷移フック');

    echo "mghstudio tests passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e . "\n");
    $exitCode = 1;
} finally {
    removeDir($tmp);
}
exit($exitCode);
