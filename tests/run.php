<?php

declare(strict_types=1);

require dirname(__DIR__) . '/mghcore/bootstrap.php';
require dirname(__DIR__) . '/mghserver/web_content.php';

use MergeHtml\Core\MergeContext;
use function MergeHtml\Core\{discoverSitesFromDir, injectDefaultFavicon, loadConfig, loadCounter, withLock, writeText};
use function MergeHtml\Server\filterPageAssets;
use const MergeHtml\Core\{MGH_CONFIG_VER, MGH_SYSTEM_VER};

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function command(array $args, string $root, string $input = ''): array
{
    $child = proc_open([PHP_BINARY, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    expect(is_resource($child), 'Could not start CLI');
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($child), $output, $errors];
}

function request(string $address, string $path, string $method = 'GET', array $headers = [], string $body = ''): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => ['Host: ' . ($headers['Host'] ?? 'site.example'), ...array_values(array_diff_key($headers, ['Host' => true]))],
        'content' => $body,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 5,
    ]]);
    $content = @file_get_contents("http://$address$path", false, $context);
    expect(isset($http_response_header) || function_exists('http_get_last_response_headers'), "No HTTP response for $path");
    $headerLines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
    expect((bool) $headerLines, "No HTTP response for $path");
    $response = [];
    foreach (array_slice($headerLines, 1) as $line) {
        [$name, $value] = explode(':', $line, 2);
        $response[strtolower($name)] = trim($value);
    }
    return [(int) explode(' ', $headerLines[0])[1], (string) $content, $response];
}

function testWeb(string $project, string $fixture): void
{
    $webRoot = 'https://site.example/surasura';
    $unchanged = '<!DOCTYPE html><html lang="ja"><body><p>変更なし</p></body></html>';
    expect(filterPageAssets($unchanged, $webRoot) === $unchanged, 'Unmodified HTML is returned verbatim');

    $doctype = '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Frameset//EN">';
    $frames = $doctype . '<html><frameset><frame src="./frame.html"></frameset></html>';
    $filtered = filterPageAssets($frames, $webRoot);
    expect(str_starts_with($filtered, $doctype) && !str_contains($filtered, 'src="./frame.html"'),
        'Legacy frames are removed while the original doctype is retained');

    $listener = stream_socket_server('tcp://127.0.0.1:0');
    expect(is_resource($listener), 'Could not reserve a local HTTP port');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $log = "$fixture/server.log";
    $public = "$project/mghserver/public";
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $public, "$public/index.php"],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $project);
    expect(is_resource($server), 'Could not start PHP test server');
    fclose($pipes[0]);
    try {
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $socket = @stream_socket_client("tcp://$address", timeout: 0.1);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(20000);
        }
        expect($attempt < 50, 'Test server failed to start');
        $get = static fn(string $path, string $method = 'GET', array $headers = [], string $body = ''): array =>
            request($address, '/surasura' . $path, $method, $headers, $body);

        $before = file_get_contents("$fixture/state/counter.dat");
        [$legacyStatus, , $legacyHeaders] = $get('/mgh?contentid=top&contentid=article');
        expect($legacyStatus === 301 && ($legacyHeaders['location'] ?? '') === '/surasura/article',
            'Legacy /mgh?contentid=... redirects to clean URL using last contentid');
        [$status, $page, $headers] = $get('/article');
        expect($status === 200 && str_contains($page, '<main>記事</main>'), 'Clean content URL renders page');
        expect(str_contains($page, 'href="./stylesw?id=1&amp;mode=test#preview"'), 'Legacy stylesheet URL is rewritten');
        expect(!str_contains($page, 'external.example') && !str_contains($page, 'google.search.CustomSearchControl')
            && !str_contains($page, 'id="cse"'), 'External assets and the old search widget are filtered');
        expect(str_contains($page, 'showMenu();') && str_contains($page, './template/menu.js'), 'Local scripts are retained');
        expect(str_contains($page, 'const label = "日本語 <メニュー>";'), 'Inline script text remains UTF-8 and unescaped');
        expect(str_contains($headers['content-security-policy'], "frame-src 'none'")
            && $headers['x-content-type-options'] === 'nosniff', 'Protective headers are present');
        expect(str_contains($page, 'Visits: 000,000,043') && str_contains($page, 'Banner A')
            && str_contains($page, 'class="access_report"'), 'Web GET updates counter and renders banner and access report');
        expect(str_contains($page, 'class="mgh-search-box-form" action="./search"')
            && str_contains($page, 'placeholder="検索語"') && str_contains($page, '>探す</button>'),
            'SEARCH_BOX tag expands in web mode with options');
        $setCookie = $headers['set-cookie'] ?? '';
        $todayLog = "$fixture/state/access_" . date('Ymd') . '.log';
        expect(str_contains($setCookie, 'mgh_counter_key=')
            && str_contains($setCookie, 'Path=/surasura')
            && str_contains($setCookie, 'HttpOnly')
            && str_contains($setCookie, 'SameSite=Lax')
            && str_contains($setCookie, 'Secure')
            && str_contains($headers['cache-control'] ?? '', 'no-store')
            && file_get_contents("$fixture/state/counter.dat") !== $before
            && is_file($todayLog) && str_contains((string) file_get_contents($todayLog), ',article,'),
            'Web GET updates counter, access log, and emits Secure counter cookie with no-store');
        // Cookie 付き再訪問では重複加算されず、バナーがローテーションし、HEAD では状態更新されないこと
        $cookiePair = explode(';', $setCookie, 2)[0];
        [$revisitStatus, $revisitPage] = $get('/article', headers: ['Cookie: ' . $cookiePair]);
        expect($revisitStatus === 200 && str_contains($revisitPage, 'Visits: 000,000,043')
            && str_contains($revisitPage, 'Banner B'),
            'Counter cookie prevents duplicate increment while banner rotates on revisit');
        $afterRevisitCounter = file_get_contents("$fixture/state/counter.dat");
        $afterRevisitLog = file_get_contents($todayLog);
        expect($get('/top', 'HEAD')[1] === ''
            && file_get_contents("$fixture/state/counter.dat") === $afterRevisitCounter
            && file_get_contents($todayLog) === $afterRevisitLog,
            'HEAD has no response body and does not mutate state');
        expect($get('/unregistered')[0] === 404, 'Unregistered clean URL returns 404');
        expect($get('/mgh.cgi?contentid=top')[0] === 404 && $get('/stylesw.cgi?id=1')[0] === 404, 'Old CGI routes stay closed');
        expect($get('/stylesw?id=1&id=2')[1] === "body {}\n", 'First stylesheet ID wins');
        expect($get('/stylesw?id=1', headers: ['User-Agent: Mozilla'])[1] === "body {}\np {}", 'Browser-specific CSS');
        expect($get('/mgh', headers: ['Host' => 'other.example'])[0] === 400, 'Unexpected host is rejected');
        expect($get('/mgh', 'POST')[0] === 405 && $get('/stylesw', 'PUT')[0] === 405, 'Methods are restricted');
        expect($get('/mgh', 'POST', body: str_repeat('x', 8193))[0] === 413, 'Request body limit');
        expect($get('/mgh?q=' . str_repeat('x', 8192))[0] === 414, 'Query byte limit');
        expect($get('/mgh?' . implode('&', array_fill(0, 65, 'contentid=top')))[0] === 400, 'Query field limit');
        expect($get('/mgh?contentid=%FF')[0] === 400, 'Invalid UTF-8 query');
        expect($get('/index.html')[2]['location'] === '/surasura/top', 'Top page redirect');

        [$status, $image, $assetHeaders] = $get('/contents/image.png');
        expect($status === 200 && $image === 'published image', 'Published image is served');
        expect($get('/contents/image.png', headers: ['If-None-Match: ' . $assetHeaders['etag']])[0] === 304, 'Asset cache validation');
        [$status, $part] = $get('/contents/image.png', headers: ['Range: bytes=0-8']);
        expect($status === 206 && $part === 'published', 'Asset byte ranges');
        expect(str_contains($get('/contents/archive.zip')[2]['content-disposition'], 'attachment'), 'ZIP is an attachment');
        foreach (['private.png', 'raw.html', '.hidden.png'] as $name) {
            expect($get('/contents/' . $name)[0] === 404, "Unpublished asset: $name");
        }
        [$status, $page] = $get('/mgh?contentid=unregistered');
        expect($status === 200 && str_contains($page, 'E01001'), 'Unknown page has the legacy error document');

        [$searchStatus, $searchHtml] = $get('/search?q=' . rawurlencode('記事'));
        expect($searchStatus === 200 && str_contains($searchHtml, './article') && str_contains($searchHtml, '<mark>記事</mark>'),
            'Built-in /search route returns matching pages with highlights');
        [$emptySearchStatus, $emptySearchHtml] = $get('/search?q=' . rawurlencode('該当しないキーワードXYZ'));
        expect($emptySearchStatus === 200 && str_contains($emptySearchHtml, '見つかりませんでした'),
            'Built-in /search route handles zero hits safely');

        expect(str_contains($page, '<link rel="icon" type="image/svg+xml" href="./favicon.svg">'),
            'Default favicon tag is injected when site favicon is not configured');
        [$favStatus, $favBody, $favHeaders] = $get('/favicon.svg');
        expect($favStatus === 200 && str_contains($favHeaders['content-type'] ?? '', 'image/svg+xml')
            && str_contains($favBody, 'aria-label="Merge HTML"'), 'Default Merge HTML logo is served as /favicon.svg');
        [$rootFavStatus, $rootFavBody] = request($address, '/favicon.ico');
        expect($rootFavStatus === 200 && str_contains($rootFavBody, 'aria-label="Merge HTML"'),
            'Default Merge HTML logo is served as /favicon.ico fallback');
        $customIconHtml = '<html><head><link rel="icon" href="/custom.ico"></head><body></body></html>';
        expect(injectDefaultFavicon($customIconHtml, './favicon.svg') === $customIconHtml,
            'Existing site favicon link is preserved without overriding');

        // フォーム入力タグ・リテラル埋め込み（サニタイズ）・別画面共有（sessionStorage）テスト
        [$fInitStatus, $fInitHtml] = $get('/article');
        expect($fInitStatus === 200
            && str_contains($fInitHtml, 'src="./mghform.js"')
            && str_contains($fInitHtml, 'data-mgh-form-script="1"')
            && str_contains($fInitHtml, 'data-mgh-state="shared_profile"')
            && str_contains($fInitHtml, 'name="user_name"')
            && str_contains($fInitHtml, 'name="tags[]"')
            && str_contains($fInitHtml, 'data-mgh-value="1"')
            && str_contains($fInitHtml, 'data-mgh-name="user_name"')
            && str_contains($fInitHtml, '>Guest</span>'),
            'Form input tags, external mghform.js reference, and FORM_VALUE span expand properly');
        [$fJsStatus, $fJsBody] = $get('/mghform.js');
        expect($fJsStatus === 200
            && str_contains($fJsBody, '__mghFormStorageAttached')
            && str_contains($fJsBody, 'sessionStorage'),
            'External /mghform.js asset is served with 200 and uses sessionStorage');
        [$mJsStatus, $mJsBody] = $get('/mghmenu.js');
        expect($mJsStatus === 200 && str_contains($mJsBody, 'function setMenuData'),
            'External /mghmenu.js asset is served with 200');
        [$mCssStatus, $mCssBody] = $get('/mghmenu.css');
        expect($mCssStatus === 200 && str_contains($mCssBody, '.menu_bar'),
            'External /mghmenu.css asset is served with 200');
        [$sCssStatus, $sCssBody] = $get('/mghsearch.css');
        expect($sCssStatus === 200 && str_contains($sCssBody, '.mgh-search-box'),
            'External /mghsearch.css asset is served with 200');
        [$selCssStatus, $selCssBody] = $get('/mghselector.css');
        expect($selCssStatus === 200 && str_contains($selCssBody, '.mgh-selector'),
            'External /mghselector.css asset is served with 200');
        [$selJsStatus, $selJsBody] = $get('/mghselector.js');
        expect($selJsStatus === 200 && str_contains($selJsBody, '__mghSelectorAttached'),
            'External /mghselector.js asset is served with 200');

        // /<pageid>/<contentid> ルーティングと 404
        [$enStatus, $enHtml] = $get('/article/en');
        expect($enStatus === 200
            && str_contains($enHtml, '<main>Article</main>')
            && str_contains($enHtml, 'src="../mghmenu.js"')
            && str_contains($enHtml, 'href="../top/en"'),
            'Explicit /<pageid>/<contentid> route renders target pattern with ../ asset paths and inherited contentid');
        expect($get('/article/unknown')[0] === 404, 'Unknown contentid under valid pageid returns 404');

        // GET クエリパラメータでの初期復元と XSS サニタイズ
        $queryStr = http_build_query([
            'user_name' => '<script>alert("xss")</script>',
            'agree' => '1',
            'plan' => 'pro',
            'category' => 'news',
            'memo' => "Line 1\nLine 2",
        ]) . '&' . rawurlencode('tags[]') . '=php&' . rawurlencode('tags[]') . '=css';
        [$refStatus, $refHtml] = $get('/article?' . $queryStr);
        expect($refStatus === 200
            && !str_contains($refHtml, '<script>alert("xss")</script>')
            && (bool) preg_match('~name="user_name"[^>]*value="[^"]*alert\(&quot;xss&quot;\)[^"]*"~', $refHtml)
            && (bool) preg_match('~name="agree"[^>]*\bchecked\b~', $refHtml)
            && (bool) preg_match('~name="plan"[^>]*value="pro"[^>]*\bchecked\b~', $refHtml)
            && (bool) preg_match('~<option value="news"[^>]*\bselected\b[^>]*>お知らせ</option>~', $refHtml)
            && (bool) preg_match('~<option value="php"[^>]*\bselected\b[^>]*>PHP</option>~', $refHtml)
            && (bool) preg_match('~<option value="css"[^>]*\bselected\b[^>]*>CSS</option>~', $refHtml)
            && str_contains($refHtml, ">Line 1\nLine 2</textarea>")
            && str_contains($refHtml, '>&lt;script&gt;alert("xss")&lt;/script&gt;</span>'),
            'GET query restores all form controls (including multiline textarea) and sanitizes FORM_VALUE span');

        // 別画面（GET /top）でも type="value" と mghform.js が展開され、sessionStorage 経由で共有可能なこと
        [$otherStatus, $otherHtml] = $get('/top');
        expect($otherStatus === 200
            && str_contains($otherHtml, 'src="./mghform.js"')
            && str_contains($otherHtml, 'data-mgh-value="1"')
            && str_contains($otherHtml, 'data-mgh-state="shared_profile"')
            && str_contains($otherHtml, 'data-mgh-name="tags"'),
            'Different page with FORM_VALUE includes mghform.js and shared state spans');

        // サーバー側は読み取り専用（POST /article は 405 Method Not Allowed）
        [$postStatus] = $get('/article', 'POST', headers: [
            'Content-Type: application/x-www-form-urlencoded',
        ], body: 'user_name=test');
        expect($postStatus === 405, 'POST to content page is rejected with 405 (client-side sessionStorage mode)');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
}

function testCli(string $project, string $fixture): void
{
    @unlink("$fixture/state/access_" . date('Ymd') . '.log');
    @unlink("$fixture/state/banner.dat");
    $cli = "$project/mghtool/index.php";
    [$status, $output, $errors] = command([$cli, 'check', '-gcr'], $fixture);
    expect($status === 0 && $errors === '' && str_contains($output, 'E102')
        && str_contains($output, 'route is right.'), "CLI table checks\n$errors");

    [$status, , $errors] = command([$cli, 'merge', 'article', '--output=output'], $fixture, "n\n");
    expect($status === 0 && !is_dir("$fixture/output"), "CLI confirmation\n$errors");
    $yesterday = new DateTimeImmutable('yesterday');
    $entry = ';# ' . $yesterday->format('Y/m/d') . ' 12:00:00,localhost,root>section,';
    writeText("$fixture/state/access_{$yesterday->format('Ymd')}.log", "{$entry}article,ja,記事一覧\n{$entry}article,ja,記事一覧\n{$entry}top,ja,トップ\n");
    [$status, , $errors] = command([$cli, 'merge', '-pf', 'article', '--output=output', '--encode=UTF-8'], $fixture);
    expect($status === 0 && $errors === '', "CLI packing\n$errors");
    $page = file_get_contents("$fixture/output/article.html");
    expect(str_contains($page, '<TITLE>試験 - 記事一覧</TITLE>')
        && str_contains($page, '<h1>部品タイトル / 部品タイトル</h1>')
        && str_contains($page, '<p>Parent: ルート</p>')
        && str_contains($page, 'Replace: &lt;済&gt;')
        && !str_contains($page, 'hidden section')
        && str_contains($page, 'src="./mghmenu.js"')
        && str_contains($page, 'href="./mghmenu.css"')
        && str_contains($page, 'src="./mghform.js"')
        && is_file("$fixture/output/mghmenu.js")
        && is_file("$fixture/output/mghmenu.css")
        && is_file("$fixture/output/mghform.js")
        && str_contains($page, 'href="./top.html"')
        && str_contains($page, 'class="pg_menu"')
        && str_contains($page, 'setMenuData(1,"root","section","記事一覧",7,0,"./article.html","");')
        && str_contains($page, 'src="./image/asset.png"')
        && str_contains($page, 'src="./image/asset%281%29.png"')
        && str_contains($page, 'rel="icon" type="image/svg+xml" href="data:image/svg+xml')
        && str_contains($page, 'Visits: 000,000,000'), 'Static HTML tag expansion and packing');
    expect(is_file("$fixture/output/article/ja.html")
        && is_file("$fixture/output/article/en.html")
        && str_contains(file_get_contents("$fixture/output/article/en.html"), '<main>Article</main>')
        && str_contains(file_get_contents("$fixture/output/article/en.html"), 'src="../image/asset.png"')
        && str_contains(file_get_contents("$fixture/output/article/en.html"), 'src="../mghmenu.js"'),
        'Static merge emits <pageid>/<contentid>.html with ../ packed asset references');
    expect(file_get_contents("$fixture/output/image/asset.png") === 'first image'
        && file_get_contents("$fixture/output/image/asset(1).png") === 'second image'
        && str_contains(file_get_contents("$fixture/output/local.css"), '@import "./nested.css"')
        && str_contains(file_get_contents("$fixture/output/nested.css"), 'url(./image/asset.png)'), 'Recursive CSS and collision handling');
    expect(str_contains($page, 'Banner A'), 'First banner is rendered');
    expect(str_contains($page, 'mgh-search-box')
        && str_contains($page, 'data-mgh-static-search="1"')
        && str_contains($page, 'action="#"')
        && str_contains($page, 'src="./mghsearch.js"')
        && str_contains($page, 'href="./mghsearch.css"')
        && is_file("$fixture/output/mghsearch.js")
        && is_file("$fixture/output/mghsearch.css"), 'SEARCH_BOX renders static dummy form and copies mghsearch.js/css in static CLI output');
    writeText("$fixture/output/obsolete.txt", 'remove');
    writeText("$fixture/output/image/obsolete.txt", 'remove');
    writeText("$fixture/output/keep/nested.txt", 'keep');
    [$status, , $errors] = command([$cli, 'merge', '-apcf', '-o', 'output'], $fixture);
    expect($status === 0 && $errors === '' && is_file("$fixture/output/top.html") && is_file("$fixture/output/article.html")
        && !is_file("$fixture/output/.html") && !is_file("$fixture/output/obsolete.txt")
        && !is_file("$fixture/output/image/obsolete.txt") && is_file("$fixture/output/keep/nested.txt"), "CLI all pages and clear\n$errors");
    expect(str_contains(file_get_contents("$fixture/output/top.html"), 'Banner B'), 'Persisted banner position is reused');
    $report = file_get_contents("$fixture/state/report.dat");
    expect(is_file("$fixture/state/access_" . date('Ymd') . '.log')
        && str_contains($report, ',000000002,root>section,article,ja,') && !str_contains($report, ',top,'),
        'CLI writes access logs and cumulative report data');

    // --output 未指定時はカレントディレクトリ直下の ./html へ出力されること
    [$status, , $errors] = command([$cli, 'merge', '-f', 'top'], $fixture);
    expect($status === 0 && $errors === '' && is_file("$fixture/html/top.html"), "CLI default output ./html\n$errors");

    // mghtool 7 言語対応（デフォルト英語・--lang / -l 指定・全キー網羅・不正言語拒否）
    $enDict = require "$project/mghtool/lang/en.php";
    $enKeys = array_keys($enDict);
    sort($enKeys);
    foreach (['ja', 'zh-CN', 'es', 'fr', 'de', 'pt'] as $langCode) {
        $langDict = require "$project/mghtool/lang/$langCode.php";
        $langKeys = array_keys($langDict);
        sort($langKeys);
        expect($langKeys === $enKeys, "mghtool/lang/$langCode.php must have the exact same keys as en.php");
    }

    [$status, $helpEn, $errors] = command([$cli, '--help'], $fixture);
    expect($status === 0 && $errors === '' && str_contains($helpEn, 'Merge HTML CLI Usage'), "CLI default language is English\n$errors");

    [$status, $helpJa, $errors] = command([$cli, '--help', '--lang=ja'], $fixture);
    expect($status === 0 && $errors === '' && str_contains($helpJa, 'Merge HTML コマンドツールの使い方'), "CLI --help --lang=ja\n$errors");

    [$status, $checkJa, $errors] = command([$cli, '--lang', 'ja', 'check', '-gcr'], $fixture);
    expect($status === 0 && $errors === '' && str_contains($checkJa, 'ルート構造は正常です'), "CLI --lang ja check -gcr\n$errors");

    [$status, $checkZh, $errors] = command([$cli, 'check', '-r', '--lang=zh-CN'], $fixture);
    expect($status === 0 && $errors === '' && str_contains($checkZh, '路径结构正常'), "CLI --lang=zh-CN check -r\n$errors");

    [$status, $checkFr, $errors] = command([$cli, 'check', '-r', '-l', 'fr'], $fixture);
    expect($status === 0 && $errors === '' && str_contains($checkFr, 'la route est valide'), "CLI -l fr check -r\n$errors");

    [$status, , $badLangErr] = command([$cli, '--lang=xx', '--help'], $fixture);
    expect($status === 1 && str_contains($badLangErr, 'Unsupported language'), "CLI rejects unsupported --lang=xx\n$badLangErr");
}

function savedReport(): string
{
    $date = (new DateTimeImmutable('yesterday'))->format('Y/m/d');
    return ";# $date,000000003,root>section,article,ja,Section,<a href=\"./mgh?contentid=article\">Saved ranking</a>,Section\n";
}

function testState(string $project, string $fixture): void
{
    // 分離構成の既定ロード（conf/mghserver.json + sites/reference/conf/mghsite.json）
    $savedCfgEnv = getenv('MGH_CONFIG');
    $savedSrvEnv = getenv('MGH_SERVER_CONFIG');
    putenv('MGH_CONFIG');
    putenv('MGH_SERVER_CONFIG');
    [$separatedConfig] = loadConfig(siteDir: "$project/sites/reference");
    expect(MGH_SYSTEM_VER === '2.1.0' && MGH_CONFIG_VER === '2.1.0'
        && $separatedConfig['mghConfigVer'] === '2.1.0'
        && $separatedConfig['cmdToolEncode'] === 'UTF-8'
        && str_ends_with($separatedConfig['docRoot'], '/sites/reference')
        && str_ends_with($separatedConfig['lockFilePath'], '/sites/reference/runtime/locks')
        && $separatedConfig['webRoot'] === 'http://127.0.0.1:5000/reference'
        && $separatedConfig['defaultTitle'] === 'Merge HTML 2.1.0 reference',
        'Separated config (mghserver.json + mghsite.json) loads and resolves paths');

    // siteDir の単一サイト / 親フォルダ自動判別
    expect(count(discoverSitesFromDir("$project/sites/reference")) === 1, 'discoverSitesFromDir single site');
    expect(count(discoverSitesFromDir("$project/sites")) >= 2, 'discoverSitesFromDir parent folder');

    if ($savedCfgEnv !== false) {
        putenv("MGH_CONFIG=$savedCfgEnv");
    }
    if ($savedSrvEnv !== false) {
        putenv("MGH_SERVER_CONFIG=$savedSrvEnv");
    }

    // MGH_CONFIG による階層 mghsite.json ロード
    [$config, $tables] = loadConfig();
    foreach (\MergeHtml\Core\BOOLEAN_CONFIG_KEYS as $key) {
        expect(is_bool($config[$key]), "Boolean config $key should be loaded as bool");
    }
    expect($config['convImgPath'] === true && $config['convAbsolutePath'] === false
        && $config['upperLevelAccess'] === false, 'Boolean config defaults match expected true/false values');

    // configVer 未記載 / サポート外バージョンの拒否
    $baseSite = json_decode(file_get_contents("$fixture/config.json"), true, flags: JSON_THROW_ON_ERROR);
    foreach (['missing' => null, 'unsupported' => '1.0.0'] as $label => $badVer) {
        $bad = $baseSite;
        if ($badVer === null) {
            unset($bad['configVer']);
        } else {
            $bad['configVer'] = $badVer;
        }
        $badPath = "$fixture/config-bad-ver-$label.json";
        writeText($badPath, json_encode($bad, JSON_THROW_ON_ERROR));
        $rejectedVer = false;
        try {
            loadConfig($badPath);
        } catch (RuntimeException $e) {
            $rejectedVer = str_contains($e->getMessage(), 'Unsupported configVer');
        }
        expect($rejectedVer, "configVer ($label) is rejected with unsupported version error");
    }

    // 0/1 真偽値互換と不正文字列拒否
    $legacy = $baseSite;
    $legacy['pathConvert']['absolute'] = 1;
    $legacy['counter']['commaSeparate'] = 0;
    $legacy['site']['topPage'] = '${WEB_ROOT}/legacy-top.html';
    writeText("$fixture/config-legacy-bool.json", json_encode($legacy, JSON_THROW_ON_ERROR));
    [$legacyConfig] = loadConfig("$fixture/config-legacy-bool.json");
    expect($legacyConfig['convAbsolutePath'] === true && $legacyConfig['commaSeparate'] === false
        && $legacyConfig['topPage'] === 'https://site.example/surasura/legacy-top.html',
        'Legacy 0/1 boolean config values and uppercase placeholders remain supported');

    $invalid = $legacy;
    $invalid['pathConvert']['img'] = 'false';
    writeText("$fixture/config-invalid-bool.json", json_encode($invalid, JSON_THROW_ON_ERROR));
    $rejected = false;
    try {
        loadConfig("$fixture/config-invalid-bool.json");
    } catch (RuntimeException) {
        $rejected = true;
    }
    expect($rejected, 'Non-boolean string is rejected for boolean config keys');

    $config['accessCounter'] = "$fixture/state/legacy.dat";
    $date = (new DateTimeImmutable())->modify('-1 day')->format('Y/m/d');
    writeText($config['accessCounter'], "#$date\n#50\n#5\n#9\n#127.0.0.1\n");
    $first = new MergeContext($config, $tables, 'article', address: '127.0.0.1');
    $first->mergeHtml();
    $cookie = $first->responseCookies[0];
    $refresh = new MergeContext($config, $tables, 'article', address: '127.0.0.2', cookies: [$cookie[0] => $cookie[1]]);
    $refresh->mergeHtml();
    expect(loadCounter($config['accessCounter']) === [date('Y/m/d'), 51, 9, 1, ['127.0.0.1']], 'Counter rollover and cookie deduplication');
    $config['lockRetryCount'] = 0;
    $blocked = withLock($config, 'accesscounter', static fn() =>
        withLock($config, 'accesscounter', static fn(): string => 'should not run'));
    expect($blocked === null, 'Concurrent writer cannot acquire a held lock');
}

function createMinimalSitePackage(string $dir, string $title, string $bodyText, string $templateName = 'custom', string $endpoint = ''): void
{
    $siteConfig = [
        'configVer' => '2.0.0',
        'site' => [
            'endpoint' => $endpoint,
            'topPage' => '/index.html',
            'docRoot' => '..',
            'webAssetRoot' => '',
            'tableFile' => 'mghtable.json',
            'template' => "./template/$templateName",
            'defaultTitle' => $title,
            'docTypeRule' => '^<!DOCTYPE html>$',
        ],
        'pathConvert' => [
            'img' => true,
            'background' => true,
            'href' => true,
            'url' => true,
            'absolute' => false,
        ],
        'replaceWord' => new stdClass(),
        'counter' => [
            'file' => '../runtime/data/counter.dat',
            'useCookie' => true,
            'ipRestriction' => true,
            'commaSeparate' => true,
            'fixedNumber' => 9,
        ],
        'banner' => [
            'counterFile' => '../runtime/data/banner_counter.dat',
        ],
        'accessReport' => [
            'logFile' => '',
            'logCount' => 31,
            'reportFile' => '../runtime/data/access_report.dat',
            'sumDays' => 7,
            'excludeContents' => ['top'],
        ],
    ];
    writeText("$dir/conf/mghsite.json", json_encode($siteConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $table = [
        'version' => '2.1.0',
        'groups' => [
            ['level' => 0, 'parent' => '', 'groupid' => 'root', 'caption' => 'Root'],
            ['level' => 1, 'parent' => 'root', 'groupid' => 'main', 'caption' => 'Main'],
        ],
        'pages' => [
            [
                'groupid' => 'main',
                'pageid' => 'top',
                'template' => '${template}/page.html',
                'contents' => [
                    'ja' => ['caption' => 'Top', 'default' => true, 'body' => 'contents/top.html'],
                ],
            ],
        ],
    ];
    writeText("$dir/conf/mghtable.json", json_encode($table, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    writeText("$dir/template/$templateName/page.html", "<!DOCTYPE html>\n<html>\n<head>\n<title>$title</title>\n</head>\n<body>\n<main><!-- mgh:CONTENT type=\"body\" key=\"body\" --></main>\n<p>Visits: <!-- mgh:ACCESS type=\"count\" range=\"total\" --></p>\n</body>\n</html>\n");
    writeText("$dir/template/$templateName/style.css", "/* $templateName */\n#MF.mf-only {}\n");
    writeText("$dir/contents/top.html", "<!DOCTYPE html>\n<html>\n<head>\n<title>$title</title>\n</head>\n<body>\n<p>$bodyText</p>\n</body>\n</html>\n");
}

function testMenuBarGroupId(string $fixture): void
{
    $config = [
        'docRoot' => "$fixture/source",
        'webRoot' => '/',
        'htmlOutputDir' => "$fixture/output",
    ];
    $tables = [
        'groups' => [
            ['groupid' => 'root', 'parent' => '', 'level' => 0, 'caption' => 'ルート'],
            ['groupid' => 'guide', 'parent' => 'root', 'level' => 1, 'caption' => 'はじめに',
                'option' => ['menuDropdown' => false, 'menuBarPages' => false, 'groupMenuPages' => false],
                'width' => 100, 'url' => '<!-- mgh:CONTENT type="url" target="guide_top" -->', 'target' => '_top'],
            ['groupid' => 'reference', 'parent' => 'root', 'level' => 1, 'caption' => 'リファレンス',
                'option' => ['menuDropdown' => true, 'menuBarPages' => false, 'groupMenuPages' => false],
                'width' => 120, 'url' => '<!-- mgh:CONTENT type="url" target="ref_tags_page" -->', 'target' => '_top'],
            ['groupid' => 'ref_tags', 'parent' => 'reference', 'level' => 2, 'caption' => 'mgh タグ',
                'option' => ['menuDropdown' => true, 'menuBarPages' => true, 'groupMenuPages' => false],
                'width' => 140, 'url' => '<!-- mgh:CONTENT type="url" target="ref_tags_page" -->', 'target' => '_top'],
            ['groupid' => 'ref_tags_sub', 'parent' => 'ref_tags', 'level' => 3, 'caption' => '詳細タグ',
                'option' => ['menuDropdown' => false, 'menuBarPages' => false, 'groupMenuPages' => false],
                'width' => 160, 'url' => '<!-- mgh:CONTENT type="url" target="ref_sub_page" -->', 'target' => '_top'],
            ['groupid' => 'ref_cli', 'parent' => 'reference', 'level' => 2, 'caption' => 'CLI',
                'option' => ['menuDropdown' => false, 'menuBarPages' => false, 'groupMenuPages' => false],
                'width' => 110, 'url' => '<!-- mgh:CONTENT type="url" target="ref_cli_page" -->', 'target' => '_top'],
        ],
        'pages' => [
            ['pageid' => 'guide_top', 'groupid' => 'guide', 'template' => 'template/page.html',
                'contents' => ['ja' => ['caption' => 'ガイドトップ', 'default' => true]]],
            ['pageid' => 'ref_tags_page', 'groupid' => 'ref_tags', 'template' => 'template/page.html',
                'contents' => ['ja' => ['caption' => 'タグ一覧', 'default' => true]]],
            ['pageid' => 'ref_tags_hidden', 'groupid' => 'ref_tags', 'template' => 'template/page.html',
                'option' => ['hideInMenu' => true],
                'contents' => ['ja' => ['caption' => '非表示ページ', 'default' => true]]],
            ['pageid' => 'ref_sub_page', 'groupid' => 'ref_tags_sub', 'template' => 'template/page.html',
                'contents' => ['ja' => ['caption' => '詳細ページ', 'default' => true]]],
            ['pageid' => 'ref_cli_page', 'groupid' => 'ref_cli', 'template' => 'template/page.html',
                'contents' => ['ja' => ['caption' => 'CLI 概要', 'default' => true]]],
        ],
    ];

    // 1. 配下ページ（level 3 の ref_tags_sub）で groupid="reference" を展開
    $subCtx = new MergeHtml\Core\MergeContext($config, $tables, 'ref_sub_page', false);
    $subHtml = MergeHtml\Core\renderMenus($subCtx, '<!-- mgh:MENU type="bar" groupid="reference" -->');
    expect(str_contains($subHtml, 'id="menubar_group_id" type="hidden" value="ref_tags"')
        && str_contains($subHtml, '<TD class="menu_select" id="ref_tags_1"')
        && str_contains($subHtml, '<TD class="menu" id="ref_cli_3"')
        && !str_contains($subHtml, 'id="guide_3"')
        && !str_contains($subHtml, 'id="reference_1"')
        && !str_contains($subHtml, 'setMenuData(1,"root","guide"')
        && !str_contains($subHtml, 'setMenuData(1,"root","reference"')
        && str_contains($subHtml, 'setMenuData(2,"reference","ref_tags"')
        && str_contains($subHtml, 'setMenuData(3,"ref_tags",""," タグ一覧"')
        && !str_contains($subHtml, '非表示ページ')
        && str_contains($subHtml, 'setMenuData(3,"ref_tags","ref_tags_sub"')
        && str_contains($subHtml, 'setMenuData(2,"reference","ref_cli"'),
        'bar tag with groupid renders direct children as buttons, descendants/pages in setMenuData, and highlights active child');

    // 2. 別ブランチのページ（guide）で groupid="reference" を展開すると選択状態なし
    $guideCtx = new MergeHtml\Core\MergeContext($config, $tables, 'guide_top', false);
    $guideSubHtml = MergeHtml\Core\renderMenus($guideCtx, '<!-- MGH:MENU TYPE="BAR" GROUPID="reference" -->');
    expect(str_contains($guideSubHtml, 'id="menubar_group_id" type="hidden" value=""')
        && !str_contains($guideSubHtml, 'class="menu_select"')
        && str_contains($guideSubHtml, '<TD class="menu" id="ref_tags_1"'),
        'bar tag with uppercase GROUPID renders with empty selection on unrelated branch');

    // 3. 存在しない groupid 指定時は空文字を返す
    $missingHtml = MergeHtml\Core\renderMenus($subCtx, 'before<!-- mgh:MENU type="bar" groupid="no_such_group" -->after');
    expect($missingHtml === 'beforeafter', 'bar tag with unknown groupid renders empty string');

    // 4. 同一ページに groupid なし + groupid="reference" の 2 段バーを配置しても競合しない
    $dualHtml = MergeHtml\Core\renderMenus(
        $subCtx,
        '<!-- mgh:MENU type="bar" --><!-- mgh:MENU type="bar" groupid="reference" -->'
    );
    expect(substr_count($dualHtml, 'src="./mghmenu.js"') === 1
        && str_contains($dualHtml, 'id="menubar_group_id" type="hidden" value="reference"')
        && str_contains($dualHtml, 'id="menu_item" class="memu_item"')
        && str_contains($dualHtml, 'id="menubar_group_id_1" type="hidden" value="ref_tags"')
        && str_contains($dualHtml, 'id="menu_item_box_1" class="memu_item"')
        && str_contains($dualHtml, 'id="b1_ref_tags_1"')
        && str_contains($dualHtml, 'setMenuBar(1);')
        && str_contains($dualHtml, 'menuMouseOver(7, event, 1)')
        && str_contains($dualHtml, 'menuBoxMouseOver(event, 1)'),
        'multiple bar tags on same page share single mghmenu.js and isolate DOM IDs, indices, and menuData scopes');
}

function testContentSwitchingAndSelector(string $fixture): void
{
    $config = [
        'docRoot' => "$fixture/source",
        'webRoot' => 'https://site.example/',
        'htmlOutputDir' => "$fixture/output",
        'convImgPath' => true,
        'convBackgroundPath' => true,
        'convHrefPath' => true,
        'convUrlPath' => true,
        'absolute' => false,
        'defaultTitle' => 'SwitchTest',
        'topPage' => './top',
        'docTypeRule' => '.*',
        'replaceWord' => [],
    ];
    $tables = [
        'groups' => [
            ['groupid' => 'root', 'parent' => '', 'level' => 0, 'caption' => 'Root'],
            ['groupid' => 'main', 'parent' => 'root', 'level' => 1, 'caption' => 'Main',
                'option' => ['menuDropdown' => true, 'menuBarPages' => true, 'groupMenuPages' => true],
                'url' => '<!-- mgh:CONTENT type="url" target="top" -->'],
        ],
        'pages' => [
            [
                'groupid' => 'main',
                'pageid' => 'top',
                'template' => 'template/page.html',
                'contents' => [
                    'ja' => ['caption' => 'トップ(JA)', 'default' => true, 'body' => 'contents/body.html'],
                    'en' => ['caption' => 'Top(EN)', 'body' => 'contents/body.html'],
                ],
            ],
            [
                'groupid' => 'main',
                'pageid' => 'about',
                'template' => 'template/page.html',
                'contents' => [
                    'ja' => ['caption' => '概要(JA)', 'body' => 'contents/body.html'],
                    'en' => ['caption' => 'About(EN)', 'body' => 'contents/body.html'],
                ],
            ],
            [
                'groupid' => 'main',
                'pageid' => 'ja_only',
                'template' => 'template/page.html',
                'contents' => [
                    'ja' => ['caption' => '日本語のみ', 'body' => 'contents/body.html'],
                ],
            ],
        ],
    ];

    // 1. default: true および未指定時先頭フォールバック
    $ctxTopDefault = new MergeHtml\Core\MergeContext($config, $tables, 'top', false);
    expect($ctxTopDefault->pageId === 'top' && $ctxTopDefault->contentId === 'ja' && $ctxTopDefault->depth === 0,
        'Default contentid resolves via default: true');

    $ctxAboutDefault = new MergeHtml\Core\MergeContext($config, $tables, 'about', false);
    expect($ctxAboutDefault->pageId === 'about' && $ctxAboutDefault->contentId === 'ja',
        'When no default: true is specified, first key in contents hash is selected');

    // 2. 明示 contentid (top/en) のメニュー引き継ぎ・フォールバック・相対パス (../)
    $ctxTopEn = new MergeHtml\Core\MergeContext($config, $tables, 'top/en', false);
    expect($ctxTopEn->pageId === 'top' && $ctxTopEn->contentId === 'en' && $ctxTopEn->depth === 1,
        'Explicit pageid/contentid sets depth=1 and resolves target pattern');
    expect($ctxTopEn->assetUrl('mghmenu.js') === '../mghmenu.js', 'depth=1 uses ../ asset prefix');
    expect($ctxTopEn->contentUrl('about') === '../about/en',
        'contentUrl without contentid inherits current explicit contentid when available on target page');
    expect($ctxTopEn->contentUrl('ja_only') === '../ja_only',
        'contentUrl without contentid falls back to default when target page lacks current contentid');
    expect($ctxTopEn->contentUrl('about/ja') === '../about/ja',
        'Explicit pageid/contentid in contentUrl is preserved');

    $menuHtml = MergeHtml\Core\renderMenus($ctxTopEn, '<!-- mgh:MENU type="content" -->');
    expect(str_contains($menuHtml, 'href="../top/en"') && str_contains($menuHtml, 'Top(EN)')
        && str_contains($menuHtml, 'href="../about/en"') && str_contains($menuHtml, 'About(EN)')
        && str_contains($menuHtml, 'href="../ja_only"') && str_contains($menuHtml, '日本語のみ'),
        'content menu inherits current contentid caption & URL and falls back to default');

    // 3. 静的出力モード (local=true) のサブディレクトリ URL
    $ctxLocalEn = new MergeHtml\Core\MergeContext($config, $tables, 'top/en', true);
    expect($ctxLocalEn->contentUrl('about') === '../about/en.html'
        && $ctxLocalEn->contentUrl('ja_only') === '../ja_only.html',
        'Static mode generates ../<pageid>/<contentid>.html and ../<pageid>.html');

    // 4. mgh:SELECTOR (contentid / button & dropdown)
    $selBtnHtml = MergeHtml\Core\renderSelectorTags(
        $ctxTopEn,
        '<head><link rel="stylesheet" href="../style.css"></head><body><!-- mgh:SELECTOR selectkey="contentid" type="button" class="lang-bar" selectkeys="ja:日本語,en:English" --></body>'
    );
    expect(str_contains($selBtnHtml, 'href="../mghselector.css"')
        && str_contains($selBtnHtml, 'class="mgh-selector mgh-selector-buttons lang-bar"')
        && str_contains($selBtnHtml, '<a class="mgh-selector-btn" href="../top/ja">日本語</a>')
        && str_contains($selBtnHtml, '<a class="mgh-selector-btn mgh-selector-active" href="../top/en" aria-current="page">English</a>'),
        'mgh:SELECTOR type="button" highlights active contentid and links to pageid/contentid');

    $selDropUnmatched = MergeHtml\Core\renderSelectorTags(
        $ctxTopEn,
        '<body><!-- mgh:SELECTOR selectkey="contentid" type="dropdown" selectkeys="ja:日本語,fr:Français" --></body>'
    );
    expect(str_contains($selDropUnmatched, '<option value="" selected></option>')
        && !str_contains($selDropUnmatched, 'value="../top/ja" selected')
        && str_contains($selDropUnmatched, 'src="../mghselector.js"'),
        'mgh:SELECTOR type="dropdown" leaves selection empty when no key matches and injects mghselector.js');

    // 5. mgh:SELECTOR (pageid / dropdown & button)
    $selPageDrop = MergeHtml\Core\renderSelectorTags(
        $ctxTopEn,
        '<body><!-- mgh:SELECTOR selectkey="pageid" type="dropdown" selectkeys="top:Home,about:About,ja_only:JA Only" --></body>'
    );
    expect(str_contains($selPageDrop, '<option value="../top/en" selected>Home</option>')
        && str_contains($selPageDrop, '<option value="../about/en">About</option>')
        && str_contains($selPageDrop, '<option value="../ja_only">JA Only</option>'),
        'mgh:SELECTOR selectkey="pageid" inherits contentid where available and selects current pageid');

    // 6. groups[].contents によるメニュー・パンくず・mgh:GROUP・width の contentid 連動
    $multiLangTables = $tables;
    $multiLangTables['groups'] = [
        [
            'groupid' => 'root',
            'parent' => '',
            'level' => 0,
            'contents' => [
                'ja' => ['caption' => 'ルート(JA)'],
                'en' => ['caption' => 'Root(EN)'],
            ],
        ],
        [
            'groupid' => 'main',
            'parent' => 'root',
            'level' => 1,
            'option' => ['menuDropdown' => true, 'menuBarPages' => true, 'groupMenuPages' => true],
            'url' => '<!-- mgh:CONTENT type="url" target="top" -->',
            'contents' => [
                'ja' => ['caption' => 'メイン(JA)', 'width' => 110, 'subtitle' => '日本語サブ'],
                'en' => ['caption' => 'Main(EN)', 'width' => 155, 'subtitle' => 'English Sub'],
            ],
        ],
    ];
    $ctxGroupJa = new MergeHtml\Core\MergeContext($config, $multiLangTables, 'top');
    $ctxGroupEn = new MergeHtml\Core\MergeContext($config, $multiLangTables, 'top/en');
    expect(($ctxGroupJa->group['caption'] ?? '') === 'メイン(JA)'
        && ($ctxGroupJa->group['width'] ?? 0) === 110
        && ($ctxGroupEn->group['caption'] ?? '') === 'Main(EN)'
        && ($ctxGroupEn->group['width'] ?? 0) === 155,
        'groups[].contents resolves caption and width according to active contentid');

    $barJa = MergeHtml\Core\renderMenus($ctxGroupJa, '<!-- mgh:MENU type="bar" -->');
    $barEn = MergeHtml\Core\renderMenus($ctxGroupEn, '<!-- mgh:MENU type="bar" -->');
    expect(str_contains($barJa, 'width:110px;">メイン(JA)')
        && str_contains($barEn, 'width:155px;">Main(EN)'),
        'menu bar reflects groups[].contents caption and width for ja and en');

    $routeEn = MergeHtml\Core\renderMenus($ctxGroupEn, '<!-- mgh:MENU type="route" -->');
    expect(str_contains($routeEn, 'Root(EN)') && str_contains($routeEn, 'Main(EN)') && str_contains($routeEn, 'Top(EN)'),
        'breadcrumb route uses groups[].contents captions for active contentid');

    // フォールバック: contentid 未定義時はトップレベル caption または contents 先頭へフォールバック
    $fallbackGroup = [
        'groupid' => 'fb',
        'parent' => 'root',
        'level' => 1,
        'contents' => [
            'en' => ['caption' => 'First(EN)'],
            'ja' => ['caption' => 'Second(JA)'],
        ],
    ];
    $resolvedFb = MergeHtml\Core\resolveGroupContent($fallbackGroup, 'fr');
    expect(($resolvedFb['caption'] ?? '') === 'First(EN)',
        'resolveGroupContent falls back to first contents entry when contentid is missing and top-level caption is absent');

    // 7. pages[].contents.<cid>.template 上書き と mgh:IMPORT の pageid / contentid 条件展開
    $condDir = "$fixture/cond_import";
    writeText("$condDir/template/common.html", "<!DOCTYPE html>\n<html><head><title>Common</title></head><body>\n"
        . "<!-- mgh:IMPORT type=\"body\" src=\"template/hdr.en.html\" contentid=\"en\" -->\n"
        . "<!-- mgh:IMPORT type=\"body\" src=\"template/hdr.ja.html\" contentid=\"ja\" -->\n"
        . "<!-- mgh:IMPORT type=\"body\" src=\"template/only_about_en.html\" pageid=\"about\" contentid=\"en\" -->\n"
        . "<!-- mgh:IMPORT type=\"body\" src=\"template/only_top.html\" pageid=\"top\" -->\n"
        . "<!-- mgh:BANNER type=\"rotation\" src=\"template/bnr.en.html\" count=\"1\" contentid=\"en\" -->\n"
        . "<!-- mgh:BANNER type=\"rotation\" src=\"template/bnr.ja.html\" count=\"1\" contentid=\"ja\" -->\n"
        . "<!-- mgh:CONTENT value=\"caption\" --><!-- mgh:CONTENT url=\"top\" --><!-- mgh:GROUP value=\"caption\" --><!-- mgh:IMPORT body=\"template/hdr.ja.html\" -->\n"
        . "</body></html>\n");
    writeText("$condDir/template/alt_en.html", "<!DOCTYPE html>\n<html><head><title>AltEN</title></head><body><main>ALT-EN-TPL</main></body></html>\n");
    writeText("$condDir/template/hdr.en.html", "<!DOCTYPE html>\n<html><head><title>HE</title></head><body>\n<!-- mgh-st:BODY -->\n<header>HDR-EN</header>\n<!-- mgh-ed:BODY -->\n</body></html>\n");
    writeText("$condDir/template/hdr.ja.html", "<!DOCTYPE html>\n<html><head><title>HJ</title></head><body>\n<!-- mgh-st:BODY -->\n<header>HDR-JA</header>\n<!-- mgh-ed:BODY -->\n</body></html>\n");
    writeText("$condDir/template/only_about_en.html", "<!DOCTYPE html>\n<html><head><title>AE</title></head><body>\n<!-- mgh-st:BODY -->\n<span>ABOUT-EN-ONLY</span>\n<!-- mgh-ed:BODY -->\n</body></html>\n");
    writeText("$condDir/template/only_top.html", "<!DOCTYPE html>\n<html><head><title>OT</title></head><body>\n<!-- mgh-st:BODY -->\n<span>TOP-ONLY</span>\n<!-- mgh-ed:BODY -->\n</body></html>\n");
    writeText("$condDir/template/bnr.en.html", "<!-- mgh-st:BANNER -->\n<span>BNR-EN</span>\n<!-- mgh-ed:BANNER -->\n");
    writeText("$condDir/template/bnr.ja.html", "<!-- mgh-st:BANNER -->\n<span>BNR-JA</span>\n<!-- mgh-ed:BANNER -->\n");
    $condConfig = array_merge($config, [
        'docRoot' => MergeHtml\Core\canonicalPath($condDir),
        'docTypeRule' => '^<!DOCTYPE html>$',
        'upperLevelAccess' => false,
        'convImgPath' => false,
        'convBackPath' => false,
        'convHrefPath' => false,
        'convUrlPath' => false,
        'convAbsolutePath' => false,
        'defaultTitle' => '',
        'topPage' => '/index.html',
        'replaceWord' => [],
        'accessCounter' => "$fixture/state/counter.dat",
        'accessCounterLock' => "$fixture/state/counter.lock",
        'accessCounterCookie' => false,
        'accessCounterIp' => false,
        'accessCounterComma' => false,
        'accessCounterFixed' => 0,
        'accessLogFile' => '',
        'accessReportFile' => '',
        'bannerCounter' => '',
    ]);
    $condTables = [
        'groups' => [
            ['groupid' => 'root', 'parent' => '', 'level' => 0, 'caption' => 'Root'],
            ['groupid' => 'main', 'parent' => 'root', 'level' => 1, 'caption' => 'Main'],
        ],
        'pages' => [
            [
                'groupid' => 'main',
                'pageid' => 'top',
                'template' => 'template/common.html',
                'contents' => [
                    'ja' => ['caption' => 'Top JA', 'default' => true],
                    'en' => ['caption' => 'Top EN', 'template' => 'template/alt_en.html'],
                ],
            ],
            [
                'groupid' => 'main',
                'pageid' => 'about',
                'template' => 'template/common.html',
                'contents' => [
                    'ja' => ['caption' => 'About JA', 'default' => true],
                    'en' => ['caption' => 'About EN'],
                ],
            ],
        ],
    ];
    $htmlTopJa = (new MergeHtml\Core\MergeContext($condConfig, $condTables, 'top', false, writeState: false))->mergeHtml();
    $htmlTopEn = (new MergeHtml\Core\MergeContext($condConfig, $condTables, 'top/en', false, writeState: false))->mergeHtml();
    $htmlAboutEn = (new MergeHtml\Core\MergeContext($condConfig, $condTables, 'about/en', false, writeState: false))->mergeHtml();
    $htmlAboutJa = (new MergeHtml\Core\MergeContext($condConfig, $condTables, 'about/ja', false, writeState: false))->mergeHtml();
    expect(str_contains($htmlTopEn, 'ALT-EN-TPL') && !str_contains($htmlTopEn, 'HDR-JA'),
        'contents.<cid>.template overrides page-level template');
    expect(str_contains($htmlTopJa, 'HDR-JA') && str_contains($htmlTopJa, 'TOP-ONLY')
        && !str_contains($htmlTopJa, 'HDR-EN') && !str_contains($htmlTopJa, 'ABOUT-EN-ONLY'),
        'mgh:IMPORT matches contentid=ja and pageid=top and skips non-matching imports');
    expect(str_contains($htmlAboutEn, 'HDR-EN') && str_contains($htmlAboutEn, 'ABOUT-EN-ONLY') && str_contains($htmlAboutEn, 'BNR-EN')
        && !str_contains($htmlAboutEn, 'HDR-JA') && !str_contains($htmlAboutEn, 'TOP-ONLY') && !str_contains($htmlAboutEn, 'BNR-JA'),
        'mgh:IMPORT and mgh:BANNER support pageid + contentid conditions');
    expect(str_contains($htmlAboutJa, 'HDR-JA') && str_contains($htmlAboutJa, 'BNR-JA')
        && !str_contains($htmlAboutJa, 'ABOUT-EN-ONLY') && !str_contains($htmlAboutJa, 'TOP-ONLY') && !str_contains($htmlAboutJa, 'BNR-EN'),
        'mgh:IMPORT and mgh:BANNER skip non-matching conditions');
    expect(str_contains($htmlTopJa, '<!-- mgh:CONTENT value="caption" -->')
        && str_contains($htmlTopJa, '<!-- mgh:CONTENT url="top" -->')
        && str_contains($htmlTopJa, '<!-- mgh:GROUP value="caption" -->')
        && str_contains($htmlTopJa, '<!-- mgh:IMPORT body="template/hdr.ja.html" -->'),
        'legacy mgh:CONTENT, mgh:GROUP and mgh:IMPORT syntax without type attribute is not expanded');
}

function testAccessReportContentIdFiltering(string $fixture): void
{
    $reportDir = "$fixture/report_filter_test";
    $logPattern = "$reportDir/access_%s.log";
    $reportFile = "$reportDir/access_report.dat";
    $lockDir = "$reportDir/locks";
    mkdir($lockDir, 0777, true);

    $tables = [
        'groups' => [
            [
                'level' => 0,
                'parent' => '',
                'groupid' => 'root',
                'url' => "<!-- mgh:CONTENT type='url' target='top' -->",
                'target' => '_top',
                'contents' => [
                    'en' => ['caption' => 'Home'],
                    'ja' => ['caption' => 'トップ'],
                ],
            ],
            [
                'level' => 1,
                'parent' => 'root',
                'groupid' => 'docs',
                'url' => "<!-- mgh:CONTENT type='url' target='guide' -->",
                'target' => '_top',
                'contents' => [
                    'en' => ['caption' => 'Docs, EN'],
                    'ja' => ['caption' => 'ドキュメント'],
                ],
            ],
        ],
        'pages' => [
            [
                'groupid' => 'docs',
                'pageid' => 'top',
                'template' => 'tpl.html',
                'contents' => [
                    'en' => ['caption' => 'Top EN', 'default' => true],
                    'ja' => ['caption' => 'トップ JA'],
                ],
            ],
            [
                'groupid' => 'docs',
                'pageid' => 'guide',
                'template' => 'tpl.html',
                'contents' => [
                    'en' => ['caption' => 'Guide, Intro & Setup', 'default' => true],
                    'ja' => ['caption' => 'ガイド入門'],
                ],
            ],
            [
                'groupid' => 'docs',
                'pageid' => 'faq',
                'template' => 'tpl.html',
                'contents' => [
                    'en' => ['caption' => 'FAQ EN', 'default' => true],
                    'ja' => ['caption' => 'よくある質問'],
                ],
            ],
        ],
    ];
    $config = [
        'docRoot' => $reportDir,
        'webRoot' => '/site',
        'htmlOutputDir' => $reportDir,
        'lockFilePath' => $lockDir,
        'lockWaitTime' => 1,
        'lockRetryCount' => 3,
        'lockTimeOut' => 10,
        'accessLogFile' => $logPattern,
        'accessLogCount' => 31,
        'accessReportFile' => $reportFile,
        'accessReportSumDays' => 1,
        'accessReportNotSumContent' => 'top,faq/ja',
        'accessCounter' => '',
        'bannerCounterFile' => '',
        'upperLevelAccess' => false,
    ];

    // 1. writeAccessLog が 6 列 (pageid, contentid, ページ名) を記録すること（カンマ含む名称もそのまま）
    $ctxWrite = new MergeContext($config, $tables, 'guide/en', false, '127.0.0.1');
    MergeHtml\Core\writeAccessLog($ctxWrite);
    $todayLog = sprintf($logPattern, date('Ymd'));
    $todayLogBody = file_get_contents($todayLog);
    expect(str_contains($todayLogBody, ',root>docs,guide,en,Guide, Intro & Setup'),
        "writeAccessLog writes 6 columns including contentid and caption with comma\n$todayLogBody");

    // 2. 昨日ログを用意して createAccessReport を実行
    $yesterday = new DateTimeImmutable('yesterday');
    $prefix = ';# ' . $yesterday->format('Y/m/d') . ' 10:00:00,127.0.0.1,root>docs,';
    writeText(
        sprintf($logPattern, $yesterday->format('Ymd')),
        "{$prefix}guide,en,Guide, Logged EN\n"
        . "{$prefix}guide,en,Guide, Logged EN\n"
        . "{$prefix}guide,ja,ガイド（ログ名）\n"
        . "{$prefix}guide,ja,ガイド（ログ名）\n"
        . "{$prefix}guide,ja,ガイド（ログ名）\n"
        . "{$prefix}faq,en,FAQ EN\n"
        . "{$prefix}faq,ja,よくある質問\n"
        . "{$prefix}top,en,Top EN\n"
    );
    MergeHtml\Core\createAccessReport($ctxWrite);
    $reportBody = file_get_contents($reportFile);
    expect(
        str_contains($reportBody, ',000000003,root>docs,guide,ja,')
        && str_contains($reportBody, 'ガイド（ログ名）')
        && str_contains($reportBody, ',000000002,root>docs,guide,en,')
        && str_contains($reportBody, 'Guide&#44; Logged EN')
        && str_contains($reportBody, 'Docs&#44; EN')
        && str_contains($reportBody, ',000000001,root>docs,faq,en,')
        && !str_contains($reportBody, ',top,')
        && !str_contains($reportBody, ',faq,ja,'),
        "createAccessReport aggregates per (pageid, contentid), uses logged caption, escapes commas, and honors excludeContents\n$reportBody"
    );

    // 3. 既定 (pageids="*" contentids="") : 同一 pageid の en/ja を合算 (guide = 3+2 = 5) し、現在 contentid (ja) の表示・引き継ぎリンクになること
    $ctxJa = new MergeContext($config, $tables, 'guide/ja', false, '127.0.0.1', [], false);
    $htmlDefault = $ctxJa->expandContentUrls(
        MergeHtml\Core\renderAccessReport($ctxJa, '<!-- mgh:ACCESS type="report" days="1" top="5" view="detail" title="1" -->')
    );
    expect(
        str_contains($htmlDefault, '>5</TD>')
        && str_contains($htmlDefault, 'ガイド（ログ名）')
        && str_contains($htmlDefault, 'href="../guide/ja"')
        && !str_contains($htmlDefault, 'Guide&#44; Logged EN')
        && str_contains($htmlDefault, 'FAQ EN'),
        "Default report (pageids='*' contentids='') sums across contentids per pageid\n$htmlDefault"
    );

    // 4. contentids="*" : (pageid, contentid) ごとに別行で順位付けされ、それぞれのページ名・pageid/contentid リンクが出ること
    $htmlAll = $ctxJa->expandContentUrls(
        MergeHtml\Core\renderAccessReport($ctxJa, '<!-- mgh:ACCESS type="report" days="1" top="5" view="detail" contentids="*" -->')
    );
    expect(
        str_contains($htmlAll, '>3</TD>')
        && str_contains($htmlAll, 'ガイド（ログ名）')
        && str_contains($htmlAll, '>2</TD>')
        && str_contains($htmlAll, 'Guide&#44; Logged EN')
        && str_contains($htmlAll, 'href="../guide/en"')
        && str_contains($htmlAll, 'href="../guide/ja"'),
        "contentids='*' distinguishes each (pageid, contentid) row\n$htmlAll"
    );

    // 5. contentids="${contentid}" : 現在表示中ページの contentid (ja) のみ表示
    $htmlCurrentJa = $ctxJa->expandContentUrls(
        MergeHtml\Core\renderAccessReport($ctxJa, '<!-- mgh:ACCESS type="report" days="1" top="5" view="detail" contentids="${contentid}" -->')
    );
    expect(
        str_contains($htmlCurrentJa, 'ガイド（ログ名）')
        && !str_contains($htmlCurrentJa, 'Guide&#44; Logged EN')
        && !str_contains($htmlCurrentJa, 'FAQ EN'),
        "contentids='\${contentid}' filters to current page's contentid (ja)\n$htmlCurrentJa"
    );

    // 6. pageids と contentids の AND 指定 (pageids="faq" contentids="en,ja")
    $htmlAnd = $ctxJa->expandContentUrls(
        MergeHtml\Core\renderAccessReport($ctxJa, '<!-- mgh:ACCESS type="report" days="1" top="5" view="detail" pageids="faq" contentids="en,ja" -->')
    );
    expect(
        str_contains($htmlAnd, 'FAQ EN')
        && !str_contains($htmlAnd, 'ガイド（ログ名）')
        && !str_contains($htmlAnd, 'Guide&#44; Logged EN'),
        "pageids and contentids apply AND filtering\n$htmlAnd"
    );

    // 7. pageids="" contentids="*" : pageid を合算して contentid 単位 (en = 2+1 = 3, ja = 3) で集計
    $htmlByCid = MergeHtml\Core\renderAccessReport($ctxJa, '<!-- mgh:ACCESS type="report" days="1" top="5" view="detail" pageids="" contentids="*" -->');
    expect(
        str_contains($htmlByCid, '>3</TD>')
        && str_contains($htmlByCid, '>ja</TD>')
        && str_contains($htmlByCid, '>en</TD>'),
        "pageids='' contentids='*' sums across pageids per contentid\n$htmlByCid"
    );
}

function testMultiSiteDeployment(string $project, string $fixture): void
{
    $srcSites = "$fixture/release_src";
    createMinimalSitePackage("$srcSites/alpha", 'Alpha v1', 'ALPHA-REV-1', 'alpha_tpl', '/alpha');
    createMinimalSitePackage("$srcSites/alpha-blog", 'Alpha Blog', 'ALPHA-BLOG-BODY', 'blog_tpl', '/alpha/blog');
    createMinimalSitePackage("$srcSites/beta", 'Beta Root', 'BETA-ROOT-BODY', 'beta_tpl', '/beta');
    createMinimalSitePackage("$srcSites/maint", 'Maint Site', 'MAINT-BODY', 'maint_tpl', '/maint');
    writeText("$srcSites/alpha/runtime/data/local_only.dat", 'should-not-be-bundled');

    $deployDir = "$fixture/deploy/prod-pkg";
    $releaseCfgPath = "$fixture/release-prod.json";
    $releaseConfig = [
        'configVer' => '2.0.0',
        'release' => [
            'name' => 'prod-pkg',
            'description' => 'Multi-site release test',
            'outputDir' => $deployDir,
            'httpsRedirect' => true,
        ],
        'server' => [
            'origin' => 'https://alpha.example',
            'dataDir' => '../data',
            'upperLevelAccess' => false,
        ],
        'sites' => [
            ['siteDir' => "$srcSites/alpha", 'enabled' => true],
            ['siteDir' => "$srcSites/alpha-blog", 'enabled' => true],
            ['siteDir' => "$srcSites/beta", 'enabled' => true, 'origin' => 'https://beta.example', 'endpoint' => ''],
            ['siteDir' => "$srcSites/maint", 'enabled' => false, 'origin' => 'https://maint.example', 'endpoint' => ''],
        ],
        'log' => ['file' => '../logs/mghserver.log', 'maxSize' => 1024000],
        'lock' => ['dir' => '${dataDir}/locks', 'retryCount' => 50, 'waitTime' => 0.2, 'timeOut' => 10],
    ];
    writeText($releaseCfgPath, json_encode($releaseConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    $cli = "$project/mghtool/index.php";
    $savedCfg = getenv('MGH_CONFIG');
    $savedSrv = getenv('MGH_SERVER_CONFIG');
    putenv('MGH_CONFIG');
    putenv('MGH_SERVER_CONFIG');
    try {
        [$exit, $stdout, $stderr] = command([$cli, 'release', '-f', "--config=$releaseCfgPath"], $project);
        expect($exit === 0 && $stderr === '' && str_contains($stdout, 'process complete!'), "mghtool release succeeded\n$stderr");

        // 無関係な既存ファイルを含むディレクトリは -f 指定時でも削除拒否されること
        $unrelatedDir = "$fixture/unrelated-dir";
        writeText("$unrelatedDir/keep.txt", "do-not-delete\n");
        [$badRelExit] = command([$cli, 'release', '-f', "--config=$releaseCfgPath", "--output=$unrelatedDir"], $project);
        expect($badRelExit !== 0 && is_file("$unrelatedDir/keep.txt"), 'release refuses to clear non-release directory even with -f');

        // 同一ホストで default: true が重複しているリリース設定は拒否されること
        $dupDefaultCfg = $releaseConfig;
        $dupDefaultCfg['sites'][0]['default'] = true;
        $dupDefaultCfg['sites'][1]['default'] = true;
        $dupDefaultCfgPath = "$fixture/release-dup-default.json";
        writeText($dupDefaultCfgPath, json_encode($dupDefaultCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        [$dupDefExit] = command([$cli, 'release', '-f', "--config=$dupDefaultCfgPath", "--output=$fixture/deploy-dup-default"], $project);
        expect($dupDefExit !== 0, 'release rejects duplicate default: true for the same host');

        // default: true 指定時に生成される conf/mghserver.json へ引き継がれること
        $defReleaseCfg = $releaseConfig;
        $defReleaseCfg['sites'][0]['default'] = true;
        $defReleaseCfg['release']['outputDir'] = "$fixture/deploy-with-default";
        $defReleaseCfgPath = "$fixture/release-with-default.json";
        writeText($defReleaseCfgPath, json_encode($defReleaseCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        [$defRelExit, , $defRelErr] = command([$cli, 'release', '-f', "--config=$defReleaseCfgPath"], $project);
        expect($defRelExit === 0, "release with default: true succeeded\n$defRelErr");
        $defServerJson = json_decode((string) file_get_contents("$fixture/deploy-with-default/conf/mghserver.json"), true, flags: JSON_THROW_ON_ERROR);
        expect(($defServerJson['sites'][0]['default'] ?? false) === true && !array_key_exists('default', $defServerJson['sites'][1]),
            'release writes default: true only for the selected default site in conf/mghserver.json');
    } finally {
        if ($savedCfg !== false) {
            putenv("MGH_CONFIG=$savedCfg");
        }
        if ($savedSrv !== false) {
            putenv("MGH_SERVER_CONFIG=$savedSrv");
        }
    }

    // 1 フォルダ完結パッケージ構成と保護 .htaccess・runtime/ 除外の検証
    expect(is_file("$deployDir/.htaccess")
        && is_file("$deployDir/public/index.php")
        && is_file("$deployDir/public/.htaccess")
        && is_file("$deployDir/conf/mghserver.json")
        && is_file("$deployDir/app/mghserver/boot.php")
        && is_file("$deployDir/app/mghcore/assets/logo.svg")
        && is_file("$deployDir/app/vendor/autoload.php")
        && is_file("$deployDir/sites/alpha/conf/mghsite.json"), 'release generates 1-folder package layout');
    foreach (['conf', 'app', 'sites', 'data', 'logs'] as $priv) {
        expect(is_file("$deployDir/$priv/.htaccess"), "release protects $priv/.htaccess");
    }
    expect(!is_dir("$deployDir/sites/alpha/runtime")
        && !is_dir("$deployDir/app/mghstudio")
        && !is_dir("$deployDir/app/mghtool"), 'release excludes runtime and dev-only files');

    // release.type: "static" コンフィグセットの CLI 複数サイト出力検証（常に outputDir/<サイト名>/ 配下へ出力）
    $staticDeployDir = "$fixture/deploy-static";
    $staticReleaseCfgPath = "$fixture/release-static.json";
    $staticReleaseCfg = [
        'configVer' => MGH_CONFIG_VER,
        'release' => [
            'name' => 'multi-static',
            'type' => 'static',
            'description' => 'Static multi-site release test',
            'outputDir' => $staticDeployDir,
        ],
        'static' => [
            'pack' => true,
            'clear' => true,
            'sites' => [
                ['siteDir' => "$srcSites/alpha", 'mode' => 'all', 'groupId' => '', 'targetId' => ''],
                ['siteDir' => "$srcSites/beta", 'mode' => 'target', 'groupId' => '', 'targetId' => 'top'],
            ],
        ],
    ];
    writeText($staticReleaseCfgPath, json_encode($staticReleaseCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    [$staticRelExit, $staticRelOut, $staticRelErr] = command([$cli, 'release', '-f', "--config=$staticReleaseCfgPath"], $project);
    expect($staticRelExit === 0 && $staticRelErr === '' && str_contains($staticRelOut, 'process complete!')
        && str_contains($staticRelOut, 'sites  : 2')
        && is_file("$staticDeployDir/alpha/top.html")
        && is_file("$staticDeployDir/beta/top.html"),
        "mghtool release static multi-site config succeeded\n$staticRelOut\n$staticRelErr");

    // レスポンシブ機能（デバイス判定・テンプレート切替・mgh:MENU ハンバーガー/エクスパンダー・各タグ属性）
    $respSiteDir = "$fixture/responsive_site";
    \MergeHtml\Core\ensureDirectory("$respSiteDir/conf");
    \MergeHtml\Core\ensureDirectory("$respSiteDir/template/pc");
    \MergeHtml\Core\ensureDirectory("$respSiteDir/template/tablet");
    \MergeHtml\Core\ensureDirectory("$respSiteDir/template/mobile");
    \MergeHtml\Core\ensureDirectory("$respSiteDir/contents");
    writeText("$respSiteDir/conf/mghsite.json", json_encode([
        'configVer' => '2.1.0',
        'site' => [
            'endpoint' => '/resp',
            'topPage' => '/index.html',
            'docRoot' => '..',
            'tableFile' => 'mghtable.json',
            'template' => './template/pc',
            'templateTablet' => './template/tablet',
            'templateMobile' => './template/mobile',
            'defaultTitle' => 'Responsive Site',
            'docTypeRule' => '^<!DOCTYPE html>$',
            'writeState' => false,
        ],
        'responsive' => ['enabled' => true, 'tabletMaxWidth' => 900, 'mobileMaxWidth' => 600],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    writeText("$respSiteDir/conf/mghtable.json", json_encode([
        'version' => '2.1.0',
        'groups' => [
            ['level' => 0, 'parent' => '', 'groupid' => 'root', 'option' => ['menuDropdown' => false, 'menuBarPages' => false, 'groupMenuPages' => false], 'contents' => ['ja' => ['caption' => 'Root', 'url' => '', 'target' => '_top']]],
            ['level' => 1, 'parent' => 'root', 'groupid' => 'g1', 'option' => ['menuDropdown' => true, 'menuBarPages' => true, 'groupMenuPages' => true], 'contents' => ['ja' => ['caption' => 'Group1', 'url' => '', 'target' => '_top']]],
        ],
        'pages' => [
            ['groupid' => 'g1', 'pageid' => 'top', 'template' => '${template}/page.html', 'contents' => ['ja' => ['caption' => 'Top', 'default' => true, 'content1' => 'contents/top.html', 'content_sp' => 'contents/top_sp.html']]],
        ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    writeText("$respSiteDir/contents/top.html", "<!DOCTYPE html>\n<html><head><title>PC</title></head>\n<body>\n<!-- mgh-st:BODY -->\nPC-BODY\n<!-- mgh-ed:BODY -->\n</body></html>\n");
    writeText("$respSiteDir/contents/top_sp.html", "<!DOCTYPE html>\n<html><head><title>SP</title></head>\n<body>\n<!-- mgh-st:BODY -->\nSP-BODY\n<!-- mgh-ed:BODY -->\n</body></html>\n");
    writeText("$respSiteDir/template/pc/page.html", "<!DOCTYPE html><html><head><title>T</title></head><body>PC-TPL <!-- mgh:MENU type=\"bar\" mobile_mode=\"hamburger\" hamburger_label=\"Menu\" hamburger_title=\"SiteTitle\" --> <!-- mgh:MENU type=\"group\" mobile_mode=\"expander\" expander_default=\"open\" --> <!-- mgh:SEARCH type=\"box\" mobile_mode=\"toggle\" --> <!-- mgh:SELECTOR selectkey=\"contentid\" selectkeys=\"ja:JA\" type=\"button\" mobile_type=\"dropdown\" --> <!-- mgh:CONTENT type=\"body\" key=\"content1\" key_mobile=\"content_sp\" --> <!-- mgh:FORM name=\"note\" type=\"text\" mobile_fullwidth=\"true\" mobile_size=\"10\" --></body></html>\n");
    writeText("$respSiteDir/template/tablet/page.html", "<!DOCTYPE html><html><head><title>T</title></head><body>TABLET-TPL <!-- mgh:CONTENT type=\"body\" key=\"content1\" --></body></html>\n");
    writeText("$respSiteDir/template/mobile/page.html", "<!DOCTYPE html><html><head><title>T</title></head><body>MOBILE-TPL <!-- mgh:CONTENT type=\"body\" key=\"content1\" key_mobile=\"content_sp\" --> <!-- mgh:FORM name=\"note\" type=\"text\" mobile_fullwidth=\"true\" mobile_size=\"10\" --></body></html>\n");
    [$respCfg, $respTbl] = loadConfig(filename: "$respSiteDir/conf/mghsite.json");
    $pcHtml = (new MergeContext($respCfg, $respTbl, 'top', local: true, device: 'pc'))->mergeHtml();
    $tabHtml = (new MergeContext($respCfg, $respTbl, 'top', local: true, device: 'tablet'))->mergeHtml();
    $mobHtml = (new MergeContext($respCfg, $respTbl, 'top', local: true, device: 'mobile'))->mergeHtml();
    expect(str_contains($pcHtml, 'PC-TPL'), 'resp: PC-TPL');
    expect(str_contains($pcHtml, 'PC-BODY'), 'resp: PC-BODY');
    expect(str_contains($pcHtml, 'mgh-menu-bar-mobile-hamburger'), 'resp: hamburger class');
    expect(str_contains($pcHtml, 'data-mgh-hamburger-toggle="1"'), 'resp: hamburger button');
    expect(str_contains($pcHtml, 'role="dialog" aria-modal="true"'), 'resp: hamburger dialog role');
    expect(str_contains($pcHtml, 'mgh-hamburger-dialog') && str_contains($pcHtml, 'data-mgh-hamburger-close="1"'), 'resp: hamburger dialog close controls');
    expect(str_contains($pcHtml, '<span class="mgh-hb-bar-title">SiteTitle</span>'), 'resp: hamburger bar title');
    expect(str_contains($pcHtml, 'mgh-menu-group-mobile-expander mgh-is-open'), 'resp: group expander open');
    expect(str_contains($pcHtml, 'mgh-search-mobile-toggle'), 'resp: search toggle');
    expect(str_contains($pcHtml, 'mgh-selector-has-mobile'), 'resp: selector mobile');
    expect(str_contains($pcHtml, 'max-width: 600px'), 'resp: mobile breakpoint');
    expect(str_contains($pcHtml, 'max-width: 900px'), 'resp: tablet breakpoint');
    expect(str_contains($tabHtml, 'TABLET-TPL'), 'resp: TABLET-TPL');
    expect(str_contains($mobHtml, 'MOBILE-TPL'), 'resp: MOBILE-TPL');
    expect(str_contains($mobHtml, 'SP-BODY'), 'resp: SP-BODY');
    expect(str_contains($mobHtml, 'mgh-mobile-fullwidth'), 'resp: mobile fullwidth');
    expect(str_contains($mobHtml, 'size="10"'), 'resp: mobile size');
    expect(\MergeHtml\Core\detectDevice(['device' => 'mobile'], [], 'Mozilla/5.0') === 'mobile'
        && \MergeHtml\Core\detectDevice([], ['mgh_device' => 'tablet'], 'Mozilla/5.0') === 'tablet'
        && \MergeHtml\Core\detectDevice([], [], 'Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X)') === 'mobile'
        && \MergeHtml\Core\detectDevice([], [], 'Mozilla/5.0 (iPad; CPU OS 16_0 like Mac OS X)') === 'tablet'
        && \MergeHtml\Core\detectDevice([], [], 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)') === 'pc',
        'detectDevice resolves query, cookie, and UA priority correctly');

    // 永続カウンタと世代切替先を用意
    writeText("$deployDir/data/alpha/counter.dat", '#' . date('Y/m/d') . "\n#99\n#10\n#5\n#\n");
    createMinimalSitePackage("$deployDir/sites/alpha-v2", 'Alpha v2', 'ALPHA-REV-2', 'alpha_tpl', '/alpha');

    // 生成された public/index.php をそのまま起動して HTTP 検証
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    expect(is_resource($listener), 'Could not reserve port for multi-site test');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $log = "$fixture/multisite-server.log";

    $env = getenv();
    unset($env['MGH_CONFIG'], $env['MGH_SITE_DIR'], $env['MGH_SITE_CONFIG'], $env['MGH_SERVER_CONFIG'], $env['MGH_SERVER_ORIGIN'], $env['MGH_DOC_ROOT'], $env['MGH_DATA_DIR'], $env['MGH_HOME']);
    $server = proc_open(
        [PHP_BINARY, '-S', $address, '-t', "$deployDir/public", "$deployDir/public/index.php"],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        $deployDir,
        $env
    );
    expect(is_resource($server), 'Could not start multi-site test server');
    fclose($pipes[0]);
    try {
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $socket = @stream_socket_client("tcp://$address", timeout: 0.1);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(20000);
        }
        expect($attempt < 50, 'Multi-site test server failed to start');

        // 1. alpha（サブパス）＋ dataDir 自動リマップによる永続カウンタ読込・自動更新・HTTPS Secure Cookie
        [$status, $body, $alphaHeaders] = request($address, '/alpha/top', headers: ['Host' => 'alpha.example']);
        expect($status === 200 && str_contains($body, 'ALPHA-REV-1') && str_contains($body, 'Visits: 000,000,100')
            && str_contains($alphaHeaders['set-cookie'] ?? '', 'Path=/alpha')
            && str_contains($alphaHeaders['set-cookie'] ?? '', 'Secure'),
            'Multi-site alpha renders rev1, increments counter in separated dataDir, and sets Secure cookie for HTTPS origin');
        [$legacyMultiStatus, , $legacyMultiHeaders] = request($address, '/alpha/mgh?contentid=top', headers: ['Host' => 'alpha.example']);
        expect($legacyMultiStatus === 301 && ($legacyMultiHeaders['location'] ?? '') === '/alpha/top',
            'Legacy multi-site /mgh?contentid=... redirects to clean URL');

        // 2. template 基準の stylesw 汎用解決
        [$cssStatus, $cssBody] = request($address, '/alpha/stylesw?id=1', headers: ['Host' => 'alpha.example', 'User-Agent: Mozilla']);
        expect($cssStatus === 200 && str_contains($cssBody, '/* alpha_tpl */') && str_contains($cssBody, '.mf-only'),
            'stylesw resolves template-specific style.css dynamically');

        // 3. 最長プレフィックス一致（/alpha/blog が /alpha より優先される）
        [$blogStatus, $blogBody] = request($address, '/alpha/blog/top', headers: ['Host' => 'alpha.example']);
        expect($blogStatus === 200 && str_contains($blogBody, 'ALPHA-BLOG-BODY'), 'Longest-prefix multi-site routing works');

        // 4. 独自ドメインルート公開（beta.example、endpoint: "" 上書き）
        [$betaStatus, $betaBody] = request($address, '/top', headers: ['Host' => 'beta.example']);
        expect($betaStatus === 200 && str_contains($betaBody, 'BETA-ROOT-BODY'), 'Root-domain multi-site routing works');

        // 5. メンテナンス停止（enabled: false -> 503）
        [$maintStatus, , $maintHeaders] = request($address, '/top', headers: ['Host' => 'maint.example']);
        expect($maintStatus === 503 && ($maintHeaders['retry-after'] ?? '') === '300', 'Disabled site returns HTTP 503');

        // 6. 未登録ホスト 400 / 既知ホストの未登録パス 404 / 複数サイト既定なし時のルート 404 / フォールバック SVG の sandbox CSP
        expect(request($address, '/top', headers: ['Host' => 'unknown.example'])[0] === 400, 'Unknown host returns 400');
        expect(request($address, '/', headers: ['Host' => 'alpha.example'])[0] === 404, 'Multi-site root without default site returns 404');
        [$favStatus, , $favHeaders] = request($address, '/alpha/favicon.svg', headers: ['Host' => 'alpha.example']);
        expect($favStatus === 200 && str_contains($favHeaders['content-security-policy'] ?? '', 'sandbox'),
            'Fallback favicon SVG sets sandbox CSP');

        // 7. コア URL サニタイズ・レポート属性エスケープ・カウンタ IP サニタイズの検証
        expect(\MergeHtml\Core\sanitizeNavigationUrl('javascript:alert(1)') === '', 'sanitizeNavigationUrl blocks javascript: URLs');
        expect(\MergeHtml\Core\sanitizeNavigationUrl('  JaVaScRiPt:alert(1)') === '', 'sanitizeNavigationUrl blocks mixed-case javascript: URLs');
        expect(\MergeHtml\Core\sanitizeNavigationUrl('data:text/html,<script>') === '', 'sanitizeNavigationUrl blocks data: URLs');
        expect(str_contains(\MergeHtml\Core\reportGroupLink(['caption' => 'G', 'url' => 'https://example.com/" onclick="alert(1)', 'target' => '_top']), '&quot;'),
            'reportGroupLink escapes double quotes in URLs');
        expect(!str_contains(\MergeHtml\Core\reportGroupLink(['caption' => 'G', 'url' => 'javascript:alert(1)', 'target' => '_top']), '<A '),
            'reportGroupLink blocks javascript: URLs');
        expect(request($address, '/not-registered', headers: ['Host' => 'alpha.example'])[0] === 404, 'Unmatched path on known host returns 404');

        // 7. 無停止世代切替（siteDir を書き換えて即反映＆dataDir 永続カウンタ維持）
        $serverJson = json_decode((string) file_get_contents("$deployDir/conf/mghserver.json"), true, flags: JSON_THROW_ON_ERROR);
        $serverJson['sites'][0]['siteDir'] = '../sites/alpha-v2';
        writeText("$deployDir/conf/mghserver.json", json_encode($serverJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        [$v2Status, $v2Body] = request($address, '/alpha/top', headers: ['Host' => 'alpha.example']);
        expect($v2Status === 200 && str_contains($v2Body, 'ALPHA-REV-2') && str_contains($v2Body, 'Visits: 000,000,100'),
            'Switching siteDir updates revision immediately while preserving dataDir state');

        // 8. 既定サイト（default: true）設定時のルート / リダイレクト・/favicon.ico・無効時 503・重複エラー検証
        $serverJson['sites'][0]['default'] = true;
        writeText("$deployDir/conf/mghserver.json", json_encode($serverJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        [$rootDefStatus, , $rootDefHeaders] = request($address, '/', headers: ['Host' => 'alpha.example']);
        expect($rootDefStatus === 302 && ($rootDefHeaders['location'] ?? '') === '/alpha/top',
            'Multi-site root / redirects to default site top page');
        [$rootFavStatus] = request($address, '/favicon.ico', headers: ['Host' => 'alpha.example']);
        expect($rootFavStatus === 200, 'Multi-site /favicon.ico resolves from default site');
        expect(request($address, '/alpha/blog/top', headers: ['Host' => 'alpha.example'])[0] === 200,
            'Non-default site under same host still routes normally');

        $serverJson['sites'][0]['enabled'] = false;
        writeText("$deployDir/conf/mghserver.json", json_encode($serverJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        [$defMaintStatus, , $defMaintHeaders] = request($address, '/', headers: ['Host' => 'alpha.example']);
        expect($defMaintStatus === 503 && ($defMaintHeaders['retry-after'] ?? '') === '300',
            'Disabled default site returns HTTP 503 on root /');

        $serverJson['sites'][0]['enabled'] = true;
        writeText("$deployDir/conf/mghserver.json", json_encode($serverJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $dupCheckConfig = $serverJson;
        $dupCheckConfig['sites'][1]['default'] = true;
        $dupThrew = false;
        try {
            \MergeHtml\Core\selectServerSite($dupCheckConfig, "$deployDir/conf", 'alpha.example', '/');
        } catch (\RuntimeException) {
            $dupThrew = true;
        }
        expect($dupThrew, 'selectServerSite throws RuntimeException when multiple default sites exist for the same host');

        // 8. site.writeState = false に設定したサイトでは GET でも状態更新・Set-Cookie を行わないこと
        $alphaV2CfgPath = "$deployDir/sites/alpha-v2/conf/mghsite.json";
        $alphaV2Cfg = json_decode((string) file_get_contents($alphaV2CfgPath), true, flags: JSON_THROW_ON_ERROR);
        $alphaV2Cfg['site']['writeState'] = false;
        writeText($alphaV2CfgPath, json_encode($alphaV2Cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        writeText("$deployDir/data/alpha/counter.dat", '#' . date('Y/m/d') . "\n#200\n#10\n#5\n#\n");
        [$roStatus, $roBody, $roHeaders] = request($address, '/alpha/top', headers: ['Host' => 'alpha.example']);
        expect($roStatus === 200 && str_contains($roBody, 'Visits: 000,000,200') && !isset($roHeaders['set-cookie']),
            'site.writeState=false keeps counter read-only without emitting Set-Cookie');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
}

$project = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/mergehtml-test-' . bin2hex(random_bytes(8));
$result = 0;
try {
    $siteConfig = [
        'configVer' => '2.0.0',
        'site' => [
            'endpoint' => '/surasura',
            'topPage' => '/index.html',
            'docRoot' => 'source',
            'webAssetRoot' => 'public',
            'tableFile' => 'table.json',
            'template' => 'template',
            'defaultTitle' => '試験',
            'docTypeRule' => '^<!DOCTYPE HTML PUBLIC.+?>',
        ],
        'pathConvert' => [
            'img' => true,
            'background' => true,
            'href' => true,
            'url' => true,
            'absolute' => false,
        ],
        'replaceWord' => ['SAMPLE' => '<済>'],
        'counter' => [
            'file' => 'state/counter.dat',
            'useCookie' => true,
            'ipRestriction' => true,
            'commaSeparate' => true,
            'fixedNumber' => 9,
        ],
        'banner' => [
            'counterFile' => 'state/banner.dat',
        ],
        'accessReport' => [
            'logFile' => 'state/access_%s.log',
            'logCount' => 31,
            'reportFile' => 'state/report.dat',
            'sumDays' => 7,
            'excludeContents' => ['top'],
        ],
    ];
    writeText("$fixture/config.json", json_encode($siteConfig, JSON_THROW_ON_ERROR));
    $serverConfig = [
        'configVer' => '2.0.0',
        'server' => [
            'origin' => 'https://site.example',
            'siteDir' => '.',
            'upperLevelAccess' => false,
        ],
        'log' => [
            'file' => 'state/diagnostic.log',
            'maxSize' => 1024000,
        ],
        'lock' => [
            'dir' => 'state/locks',
            'retryCount' => 50,
            'waitTime' => 0.2,
            'timeOut' => 10,
        ],
    ];
    writeText("$fixture/mghserver.json", json_encode($serverConfig, JSON_THROW_ON_ERROR));
    $groups = [
        ['groupid' => 'root', 'parent' => '', 'level' => 0, 'caption' => 'ルート'],
        ['groupid' => 'section', 'parent' => 'root', 'level' => 1, 'caption' => '記事一覧',
            'option' => ['menuDropdown' => true, 'menuBarPages' => true, 'groupMenuPages' => true],
            'url' => '<!-- mgh:CONTENT type="url" target="article" -->'],
    ];
    $pages = [];
    foreach (['top' => 'トップ', 'article' => '記事'] as $id => $caption) {
        $pages[] = [
            'pageid' => $id,
            'groupid' => 'section',
            'template' => '$' . '{template}/page.html',
            'contents' => [
                'ja' => ['caption' => $caption, 'default' => true, 'body' => 'contents/body.html'],
                'en' => ['caption' => $id === 'top' ? 'Top' : 'Article', 'body' => 'contents/body.html'],
            ],
        ];
    }
    $pages[] = ['groupid' => 'section'];
    writeText("$fixture/table.json", json_encode(['version' => '2.1.0', 'groups' => $groups, 'pages' => $pages], JSON_THROW_ON_ERROR));
    writeText("$fixture/source/template/page.html", <<<'HTML'
        <!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">
        <html><head><title>Test</title>
        <link rel="stylesheet" href="../stylesw.cgi?id=1&amp;mode=test#preview">
        <link rel="stylesheet" href="./local.css">
        <link rel="stylesheet" href="https://external.example/old.css">
        <script src="https://external.example/old.js"></script>
        <script src="./menu.js"></script></head><body>
        <iframe src="https://external.example/frame"></iframe>
        <div id="cse"><div>Old search</div></div>
        <script>google.search.CustomSearchControl();</script>
        <script>const label = "日本語 <メニュー>"; showMenu();</script>
        <!-- mgh:MENU type="bar" --><!-- mgh:MENU type="content" --><!-- MGH:menu TYPE="ROUTE" -->
        <!-- MGH:menu TYPE="GROUP" LEVEL="1" EXPAND="OPEN" --><!-- mgh:menu type="page" -->
        <main><!-- mgh:CONTENT type='value' key='caption' --></main>
        <a href="<!-- mgh:CONTENT type='url' target='top' -->">Home</a>
        <h1><!-- MGH:content TYPE="TITLE" KEY="body" --> / <!-- mgh:import type="title" src="contents/body.html" --></h1>
        <p>Parent: <!-- MGH:group TYPE="VALUE" KEY="caption" LEVEL="0" --></p>
        <p>Replace: SAMPLE</p>
        <img src="./asset.png">
        <!-- mgh:CONTENT type="body" key="body" -->
        <p>Visits: <!-- MGH:access TYPE="COUNT" RANGE="TOTAL" --></p>
        <!-- mgh:ACCESS type="report" view="SIMPLE" -->
        <!-- MGH:banner TYPE="ROTATION" SRC="contents/banner.html" -->
        <!-- mgh:SEARCH type="BOX" placeholder="検索語" button="探す" -->
        <form method="post" action="./article">
          <!-- mgh:FORM type="text" state="shared_profile" name="user_name" value="" -->
          <!-- MGH:form TYPE="CHECKBOX" STATE="shared_profile" NAME="agree" VALUE="1" LABEL="同意する" -->
          <!-- mgh:FORM type="radio" state="shared_profile" name="plan" value="free" label="Free" checked="true" -->
          <!-- mgh:FORM type="radio" state="shared_profile" name="plan" value="pro" label="Pro" -->
          <!-- mgh:FORM type="select" state="shared_profile" name="category" options="all:すべて,news:お知らせ" value="all" -->
          <!-- mgh:FORM type="list" state="shared_profile" name="tags" options="php:PHP,js:JS,css:CSS" size="3" -->
          <!-- mgh:FORM type="textarea" state="shared_profile" name="memo" rows="3" cols="30" -->
        </form>
        <p>Hello: <!-- mgh:FORM type="value" state="shared_profile" name="user_name" default="Guest" --></p>
        <p>Tags: <!-- MGH:form TYPE="VALUE" STATE="shared_profile" NAME="tags" DEFAULT="none" --></p>
        </body></html>
        HTML);
    writeText("$fixture/source/contents/body.html", <<<'HTML'
        <!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">
        <TITLE>部品タイトル</TITLE>
        <BODY>
        <!-- MGH-ST:body -->
        <!-- MGH-ST:comment -->
        <p>hidden section</p>
        <!-- mgh-ed:COMMENT -->
        <img src="./asset.png">
        <!-- mgh-ed:Body -->
        </BODY>
        HTML);
    writeText("$fixture/source/contents/banner.html", "<!-- MGH-ST:banner -->\n<p>Banner A</p>\n<BR>\n<p>Banner B</p>\n<!-- mgh-ed:BANNER -->\n");
    writeText("$fixture/source/template/asset.png", 'first image');
    writeText("$fixture/source/contents/asset.png", 'second image');
    writeText("$fixture/source/template/local.css", '@import "./nested.css";');
    writeText("$fixture/source/template/nested.css", 'body {background: url(./asset.png)}');
    writeText("$fixture/source/contents/private.png", 'private asset');
    writeText("$fixture/public/contents/raw.html", 'source HTML');
    writeText("$fixture/public/contents/image.png", 'published image');
    writeText("$fixture/public/contents/archive.zip", 'download');
    writeText("$fixture/public/contents/.hidden.png", 'hidden image');
    writeText("$fixture/public/template/menu.js", 'function showMenu() {}');
    writeText("$fixture/public/template/surasura/style.css", "body {}\n#MFp {}\n#IEa {}\n");
    writeText("$fixture/state/counter.dat", '#' . date('Y/m/d') . "\n#42\n#5\n#7\n#\n");
    writeText("$fixture/state/report.dat", savedReport());

    putenv("MGH_CONFIG=$fixture/config.json");
    putenv("MGH_SERVER_CONFIG=$fixture/mghserver.json");
    putenv('MGH_DOC_ROOT');
    testWeb($project, $fixture);
    testCli($project, $fixture);
    testState($project, $fixture);
    testMenuBarGroupId($fixture);
    testContentSwitchingAndSelector($fixture);
    testAccessReportContentIdFiltering($fixture);
    $multilineBanner = "$fixture/source/contents/banner_multiline.html";
    writeText($multilineBanner, "<!-- mgh-st:BANNER -->\n\t\t<!-- header comment -->\n\t\t<BR>\n\t\t<a href=\"https://example.com/\">\n\t\t\t<img alt=\"\"\n\t\t\t\tsrc=\"https://example.com/a.png\"></a>\n\t\t<BR>\n\t\t<!-- empty -->\n\t\t<BR>\n<!-- mgh-ed:BANNER -->\n");
    $parsedBanners = MergeHtml\Core\readBanners($multilineBanner);
    expect(count($parsedBanners) === 1
        && $parsedBanners[0] === '<a href="https://example.com/"> <img alt="" src="https://example.com/a.png"></a>',
        'readBanners ignores tabbed comment-only items and preserves multiline HTML attributes');
    testMultiSiteDeployment($project, $fixture);

    // Packer が upperLevelAccess=false 時に docRoot 外ファイルをコピーしないこと
    require_once "$project/mghtool/cli.php";
    $outsideSecret = "$fixture/outside_secret.txt";
    writeText($outsideSecret, 'SECRET_DATA');
    $packOut = "$fixture/pack-boundary-out";
    MergeHtml\Core\ensureDirectory($packOut);
    $packer = new MergeHtml\Tool\Packer($packOut, new MergeHtml\Tool\Console(), "$fixture/source", false);
    $packedHtml = $packer->packFile('<a href="../outside_secret.txt">secret</a>', "$packOut/page.html");
    expect(!is_file("$packOut/outside_secret.txt") && str_contains($packedHtml, '../outside_secret.txt'),
        'Packer must not copy files outside docRoot when upperLevelAccess is false');

    echo "Web, CLI, state and multi-site deployment tests passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error . "\n");
    if (is_file("$fixture/server.log")) {
        fwrite(STDERR, file_get_contents("$fixture/server.log"));
    }
    $result = 1;
} finally {
    if (is_dir($fixture)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($fixture);
    }
}
exit($result);
