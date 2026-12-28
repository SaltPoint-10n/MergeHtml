<?php

declare(strict_types=1);

namespace MergeHtml\Server;

use InvalidArgumentException;
use MergeHtml\Core\MergeContext;
use function MergeHtml\Core\{
    canonicalPath,
    defaultLogoSvgPath,
    injectDefaultFavicon,
    loadConfig,
    loadConfigJson,
    readUtf8,
    renderSearchPage,
    resolveServerConfigPath,
    selectServerSite
};

require_once dirname(__DIR__) . '/mghcore/bootstrap.php';
require_once __DIR__ . '/web_content.php';

const MAX_REQUEST_BYTES = 8192;
const MAX_QUERY_FIELDS = 64;

/**
 * ブラウザー判定に応じて、テンプレートの CSS を選別して返す。
 *
 * ID が 1 の場合に公開素材から対象テンプレート配下の style.css（未配置時は互換の surasura/style.css）を読む。
 * User-Agent に MSIE があれば IE の行を選び、MSIE がなく Mozilla があれば MF の行を選ぶ。
 * 対象外の ID または CSS ファイルの欠落時は空文字を返す。
 *
 * @param string $assetRoot 公開素材のルートディレクトリ。
 * @param string $id CSS の識別子。
 * @param string $userAgent リクエストの User-Agent ヘッダー値。
 * @param string $templateDir サイト設定の template 値（例: ./template/default）。
 */
function stylesw(string $assetRoot, string $id, string $userAgent, string $templateDir = ''): string
{
    if ($id !== '1') {
        return '';
    }
    $candidates = [];
    if ($templateDir !== '') {
        $norm = trim(str_replace('\\', '/', $templateDir));
        $norm = preg_replace('~^(?:\./)+~', '', $norm) ?? $norm;
        $norm = trim($norm, '/');
        if ($norm === 'template') {
            $candidates[] = 'style.css';
        } elseif (str_starts_with($norm, 'template/')) {
            $sub = ltrim(substr($norm, strlen('template/')), '/');
            if ($sub !== '') {
                $candidates[] = "$sub/style.css";
            }
        }
    }
    if (!in_array('surasura/style.css', $candidates, true)) {
        $candidates[] = 'surasura/style.css';
    }
    $file = null;
    foreach ($candidates as $candidate) {
        $file = publicAssetPath($assetRoot . '/template', $candidate);
        if ($file !== null) {
            break;
        }
    }
    if ($file === null) {
        return '';
    }
    $browser = str_contains($userAgent, 'MSIE') ? 'IE' : (str_contains($userAgent, 'Mozilla') ? 'MF' : '');
    $lines = preg_split('~(?<=\n)~', readUtf8($file), -1, PREG_SPLIT_NO_EMPTY);
    $css = '';
    foreach ($lines as $line) {
        if (!preg_match('~#(IE|MF)(.*)~i', $line, $match)) {
            $css .= $line;
        } elseif (strtoupper($match[1]) === $browser) {
            $css .= $match[2];
        }
    }
    return $css;
}

/**
 * GET と HEAD のクエリを UTF-8 のフォーム形式で解析する。
 * 名前も値も URL デコードし、値に含まれる =、空値、同名パラメーターの順序を保持する。
 *
 * @return array<int|string, list<string>>
 * @throws InvalidArgumentException 項目数の上限超過や、不正な UTF-8 を検出した場合。
 */
function queryValues(string $query): array
{
    $fields = $query === '' ? [] : explode('&', $query);
    if (count($fields) > MAX_QUERY_FIELDS || !preg_match('//u', $query)) {
        throw new InvalidArgumentException('Invalid query string');
    }
    $values = [];
    foreach ($fields as $field) {
        if ($field === '') {
            continue;
        }
        [$name, $value] = array_pad(explode('=', $field, 2), 2, '');
        $name = urldecode($name);
        $value = urldecode($value);
        if (!preg_match('//u', $name) || !preg_match('//u', $value)) {
            throw new InvalidArgumentException('Invalid query encoding');
        }
        $values[$name][] = $value;
    }
    return $values;
}

/**
 * ステータスと Content-Type を設定する。本文は HEAD 以外の応答に書き出す。
 */
function respond(int $status, string $body = '', string $type = 'text/plain; charset=utf-8'): void
{
    http_response_code($status);
    header('Content-Type: ' . $type);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $body;
    }
}

/**
 * 許可済みの素材を配信する。ZIP は添付ファイルとして扱う。
 * 条件付きリクエストと単一のバイト範囲指定を処理する。
 */
function streamAsset(string $path): void
{
    $file = @fopen($path, 'rb');
    if ($file === false) {
        respond(404, 'Not Found');
        return;
    }
    try {
        $stat = fstat($file);
        $size = $stat['size'];
        $modified = $stat['mtime'];
        $lastModified = gmdate('D, d M Y H:i:s', $modified) . ' GMT';
        $etag = '"' . hash('sha256', "$path|$size|$modified") . '"';
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        header('Content-Type: ' . ASSET_TYPES[$extension]);
        header('Last-Modified: ' . $lastModified);
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=300');
        header('Accept-Ranges: bytes');
        if ($extension === 'svg') {
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }
        if ($extension === 'zip') {
            $name = basename(str_replace('\\', '/', $path));
            $fallback = preg_replace('~[^a-zA-Z0-9._()-]~', '_', $name);
            header("Content-Disposition: attachment; filename=\"$fallback\"; filename*=UTF-8''" . rawurlencode($name));
        }
        $condition = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        $since = strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
        if (
            $condition === '*' || ($condition !== null && in_array($etag, preg_split('~\s*,\s*~', str_replace('W/', '', $condition)), true))
            || ($condition === null && $since !== false && $since >= $modified)
        ) {
            http_response_code(304);
            return;
        }
        $start = 0;
        $length = $size;
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        $ifRange = $_SERVER['HTTP_IF_RANGE'] ?? '';
        if ($range !== '' && ($ifRange === '' || $ifRange === $etag || $ifRange === $lastModified)) {
            if (!preg_match('~^bytes=(\d*)-(\d*)$~D', $range, $ends) || ($ends[1] === '' && $ends[2] === '')) {
                header("Content-Range: bytes */$size");
                respond(416, 'Requested Range Not Satisfiable');
                return;
            }
            $start = $ends[1] === '' ? max(0, $size - (int) $ends[2]) : (int) $ends[1];
            $end = $ends[1] !== '' && $ends[2] !== '' ? min((int) $ends[2], $size - 1) : $size - 1;
            if ($start > $end || fseek($file, $start) !== 0) {
                header("Content-Range: bytes */$size");
                respond(416, 'Requested Range Not Satisfiable');
                return;
            }
            $length = $end - $start + 1;
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        header('Content-Length: ' . $length);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD' && $length > 0) {
            stream_copy_to_stream($file, fopen('php://output', 'wb'), $length);
        }
    } finally {
        fclose($file);
    }
}

/**
 * 設定を読み込み、Merge HTML のリクエストを処理する。
 *
 * $configFile が省略された場合、設定ローダーが環境変数と既定パスを調べる。
 * mghserver.json に sites 配列がある場合は Host と URL パスから対象サイトを自動選択し、
 * enabled が false のサイトには HTTP 503 を返す。
 * Perl CGI から移行したページと CSS 切替は、PHP の共通入口で /mgh と /stylesw に振り分ける。
 * 旧 CGI の URL には 404 を返す。
 * 受け付けるホスト名と URL のプレフィックスは webRoot から取得する。
 *
 * @param string|null $configFile 設定 JSON のパス。
 * @param string|null $mghHome 運用ルートディレクトリ（conf/ の探索基準）。
 * @throws InvalidArgumentException webRoot がホストを含む HTTP(S) URL ではない場合。
 * @throws \RuntimeException 設定または管理テーブルを読み込めない場合。
 * @throws \JsonException 設定または管理テーブルの JSON が不正な場合。
 */
function run(?string $configFile = null, ?string $mghHome = null): void
{
    // 共通の保護ヘッダーはルーティングの前に設定し、エラー応答にも適用する。
    header_remove('X-Powered-By');
    header('Content-Security-Policy: ' . CONTENT_SECURITY_POLICY);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');

    $host = $_SERVER['HTTP_HOST'] ?? '';
    $path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0]);

    $explicitConfig = $configFile ?: (getenv('MGH_CONFIG') ?: null);
    if ($explicitConfig !== null && $explicitConfig !== '') {
        [$config, $tables] = loadConfig($explicitConfig, mghHome: $mghHome);
    } else {
        $serverConfigPath = resolveServerConfigPath(mghHome: $mghHome);
        $serverOverride = null;
        $serverOverrideDir = null;
        $selectedSiteDir = null;
        if (is_file($serverConfigPath)) {
            $serverData = loadConfigJson($serverConfigPath);
            $selection = selectServerSite($serverData, dirname($serverConfigPath), $host, $path);
            if ($selection['status'] === 'host_mismatch') {
                respond(400, 'Invalid Host');
                return;
            }
            if ($selection['status'] === 'not_found') {
                respond(404, 'Not Found');
                return;
            }
            if ($selection['status'] === 'disabled') {
                header('Retry-After: 300');
                respond(503, 'Service Unavailable');
                return;
            }
            $serverOverride = $selection['entry'];
            $serverOverrideDir = $selection['serverDir'];
            $selectedSiteDir = $selection['siteDir'];
        }
        [$config, $tables] = loadConfig(null, $selectedSiteDir, $serverOverride, $serverOverrideDir, $mghHome);
    }

    $base = parse_url((string) ($config['webRoot'] ?? ''));
    if (!$base || !in_array(strtolower($base['scheme'] ?? ''), ['http', 'https'], true) || empty($base['host'])) {
        throw new InvalidArgumentException('webRoot must be an HTTP(S) URL with a host');
    }
    if (!preg_match('~^' . preg_quote($base['host'], '~') . '(?::\d+)?$~iD', $host)) {
        respond(400, 'Invalid Host');
        return;
    }
    // 宣言された本文長と生のクエリ文字列を別々に制限する。
    $query = $_SERVER['QUERY_STRING'] ?? '';
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if (strlen($query) > MAX_REQUEST_BYTES) {
        respond(414, 'URI Too Long');
        return;
    }
    $prefix = rtrim(rawurldecode($base['path'] ?? ''), '/');
    $top = rtrim($base['path'] ?? '', '/') . '/top';
    $redirect = in_array($path, ['/', $prefix . '/', $prefix . '/index.html'], true);
    $prefixRedirect = $prefix !== '' && $path === $prefix;
    $route = substr($path, strlen($prefix));
    $hasPrefix = str_starts_with($path, $prefix . '/');
    $asset = [];
    $assetRoute = $hasPrefix && preg_match('~^/(contents|template)/(.+)$~sD', $route, $asset);
    $faviconRoute = in_array($path, ['/favicon.ico', $prefix . '/favicon.svg', $prefix . '/favicon.ico', $prefix . '/favicon.png'], true);
    $coreAssets = [
        '/mghform.js' => 'application/javascript; charset=utf-8',
        '/mghmenu.js' => 'application/javascript; charset=utf-8',
        '/mghmenu.css' => 'text/css; charset=utf-8',
        '/mghsearch.css' => 'text/css; charset=utf-8',
        '/mghselector.css' => 'text/css; charset=utf-8',
        '/mghselector.js' => 'application/javascript; charset=utf-8',
    ];
    $coreJsRoute = $hasPrefix && isset($coreAssets[$route]);
    $reservedRoute = $hasPrefix && in_array($route, ['/mgh', '/stylesw', '/search'], true);
    $registeredPages = [];
    foreach ($tables['pages'] ?? [] as $row) {
        $pid = $row['pageid'] ?? '';
        $contentsMap = $row['contents'] ?? null;
        if (is_string($pid) && $pid !== '' && is_array($contentsMap) && $contentsMap !== []) {
            $registeredPages[$pid] = $contentsMap;
        }
    }
    $cleanTargetId = null;
    if (!$redirect && !$prefixRedirect && !$assetRoute && !$faviconRoute && !$coreJsRoute && !$reservedRoute && $hasPrefix) {
        if (preg_match('~^/([^/]+)$~sD', $route, $cleanMatch) && isset($registeredPages[$cleanMatch[1]])) {
            $cleanTargetId = $cleanMatch[1];
        } elseif (
            preg_match('~^/([^/]+)/([^/]+)$~sD', $route, $cleanMatch)
            && isset($registeredPages[$cleanMatch[1]][$cleanMatch[2]])
            && is_array($registeredPages[$cleanMatch[1]][$cleanMatch[2]])
        ) {
            $cleanTargetId = $cleanMatch[1] . '/' . $cleanMatch[2];
        }
    }
    if ($contentLength > MAX_REQUEST_BYTES) {
        respond(413, 'Content Too Large');
        return;
    }
    if (!$redirect && !$prefixRedirect && !$assetRoute && !$faviconRoute && !$coreJsRoute && !$reservedRoute && $cleanTargetId === null) {
        respond(404, 'Not Found');
        return;
    }
    // 読み取り専用 Web サーバーとして GET と HEAD（および OPTIONS）のみを許可する。
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $allowHeader = 'GET, HEAD, OPTIONS';
    if ($method === 'OPTIONS') {
        header('Allow: ' . $allowHeader);
        respond(200);
        return;
    }
    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: ' . $allowHeader);
        respond(405, 'Method Not Allowed');
        return;
    }
    // トップ入口から既定のトップコンテンツへ転送する。
    if ($redirect || $prefixRedirect) {
        if ($prefixRedirect) {
            $top = rtrim($base['path'], '/') . '/' . ($query === '' ? '' : '?' . $query);
        }
        header('Location: ' . $top, true, $prefixRedirect ? 308 : 302);
        return;
    }
    // contents と template の素材は公開素材ルートから配信する。未設定時は docRoot を使う。
    $assetRoot = rtrim(canonicalPath(($config['webAssetRoot'] ?? '') ?: $config['docRoot']), '/');
    if ($faviconRoute) {
        $requestedName = basename($path);
        $candidates = in_array($requestedName, ['favicon.svg', 'favicon.ico', 'favicon.png'], true)
            ? array_values(array_unique([$requestedName, 'favicon.svg', 'favicon.ico', 'favicon.png']))
            : ['favicon.svg', 'favicon.ico', 'favicon.png'];
        foreach ($candidates as $candidate) {
            $iconFile = "$assetRoot/$candidate";
            if (is_file($iconFile) && !is_link($iconFile)) {
                streamAsset($iconFile);
                return;
            }
        }
        $logo = defaultLogoSvgPath();
        if (!is_file($logo)) {
            respond(404, 'Not Found');
            return;
        }
        header('Cache-Control: public, max-age=86400');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        respond(200, readUtf8($logo), 'image/svg+xml; charset=utf-8');
        return;
    }
    if ($coreJsRoute) {
        $scriptPath = dirname(__DIR__) . '/mghcore/assets/' . basename($route);
        if (!is_file($scriptPath)) {
            respond(404, 'Not Found');
            return;
        }
        header('Cache-Control: public, max-age=86400');
        respond(200, readUtf8($scriptPath), $coreAssets[$route]);
        return;
    }
    if ($assetRoute) {
        $file = publicAssetPath("$assetRoot/{$asset[1]}", $asset[2]);
        if ($file === null) {
            respond(404, 'Not Found');
            return;
        }
        streamAsset($file);
        return;
    }
    try {
        $values = queryValues($query);
    } catch (InvalidArgumentException) {
        respond(400, 'Invalid Query');
        return;
    }
    if ($route === '/stylesw') {
        // 同名の ID が複数ある場合は最初の値を使い、User-Agent に対応する UTF-8 の CSS を返す。
        header('Vary: User-Agent');
        header('Cache-Control: public, max-age=300');
        respond(200, stylesw($assetRoot, $values['id'][0] ?? '', $_SERVER['HTTP_USER_AGENT'] ?? '', (string) ($config['template'] ?? '')), 'text/css; charset=utf-8');
        return;
    }
    if ($route === '/search') {
        $qList = $values['q'] ?? [''];
        $device = \MergeHtml\Core\detectDevice($values, $_COOKIE, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), (string) ($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? ''));
        $context = new MergeContext($config, $tables, '', writeState: false, device: $device);
        $html = renderSearchPage($context, (string) end($qList));
        header('Vary: User-Agent');
        respond(200, injectDefaultFavicon($html, './favicon.svg', $assetRoot), 'text/html; charset=utf-8');
        return;
    }
    if ($cleanTargetId !== null) {
        $canWriteState = $method === 'GET' && (bool) ($config['writeState'] ?? true);
        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $device = \MergeHtml\Core\detectDevice($values, $_COOKIE, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), (string) ($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? ''));
        $context = new MergeContext(
            $config,
            $tables,
            $cleanTargetId,
            address: $remoteAddress,
            cookies: $_COOKIE,
            writeState: $canWriteState,
            requestValues: $values,
            device: $device,
        );
        $html = filterPageAssets($context->mergeHtml(), $config['webRoot']);
        $cookiePath = $prefix !== '' ? $prefix : '/';
        $isHttps = strtolower($base['scheme'] ?? '') === 'https'
            || (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off');
        foreach ($context->responseCookies as [$cookieName, $cookieValue, $maxAge]) {
            $cookieHeader = sprintf(
                'Set-Cookie: %s=%s; Max-Age=%d; Path=%s; HttpOnly; SameSite=Lax%s',
                $cookieName,
                $cookieValue,
                $maxAge,
                $cookiePath,
                $isHttps ? '; Secure' : ''
            );
            header($cookieHeader, false);
        }
        header('Vary: User-Agent');
        header('Cache-Control: private, no-store');
        respond(200, injectDefaultFavicon($html, $context->assetUrl('favicon.svg'), $assetRoot), 'text/html; charset=utf-8');
        return;
    }
    // 旧 URL（/mgh?contentid=<id> または /mgh?pageid=<id>）: 登録済み ID はクリーン URL へ 301 リダイレクトする。
    $ids = $values['pageid'] ?? $values['contentid'] ?? [''];
    $targetId = (string) end($ids);
    [$reqPid, $reqCid] = \MergeHtml\Core\parseTargetId($targetId);
    if ($reqPid !== '' && isset($registeredPages[$reqPid])) {
        if ($reqCid === null) {
            header('Location: ' . rtrim($base['path'] ?? '', '/') . '/' . rawurlencode($reqPid), true, 301);
            return;
        }
        if (isset($registeredPages[$reqPid][$reqCid]) && is_array($registeredPages[$reqPid][$reqCid])) {
            header('Location: ' . rtrim($base['path'] ?? '', '/') . '/' . rawurlencode($reqPid) . '/' . rawurlencode($reqCid), true, 301);
            return;
        }
    }
    $context = new MergeContext($config, $tables, $targetId, writeState: false);
    // 未登録 ID のエラー画面は、従来の CGI との互換性のため HTTP 200 の HTML として返す。
    $html = filterPageAssets($context->mergeHtml(), $config['webRoot']);
    respond(200, injectDefaultFavicon($html, './favicon.svg', $assetRoot), 'text/html; charset=utf-8');
}
