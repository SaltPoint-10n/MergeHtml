<?php

declare(strict_types=1);

namespace MergeHtml\Core;

const CONTENT_NOT_FOUND = 'content is not found.';

/**
 * タグの「名前=値」を抽出し、小文字の名前をキーとする連想配列を返す。
 *
 * @return array<string, string> 小文字のオプション名と、整形した指定値の組。
 */
function tagOptions(string $text): array
{
    preg_match_all('~(\w+)\s*=\s*("[^"]*"|\x27[^\x27]*\x27|\S+)~u', $text, $matches, PREG_SET_ORDER);
    $options = [];
    foreach ($matches as [, $name, $value]) {
        $options[strtolower($name)] = trimTagValue($value);
    }
    return $options;
}

/**
 * 1 ページの HTML を生成するための状態と処理をまとめる。
 *
 * Perl 版の共有変数にあったページ情報は、Web ではリクエストごと、CLI では出力ページごとの
 * インスタンスに保持する。親グループの経路、本文キャッシュ、応答用 Cookie も同じ単位で管理する。
 */
final class MergeContext
{
    public readonly array $pages;
    public readonly array $rawGroups;
    public readonly array $groups;
    public readonly array $page;
    public readonly array $content;
    public readonly string $pageId;
    public readonly string $contentId;
    public readonly ?string $explicitContentId;
    public readonly string $device;
    public readonly int $depth;
    public readonly array $group;
    public readonly array $route;
    /**
     * 状態更新時に追加される Cookie 名、値、有効期間（秒）の一覧。
     *
     * @var list<array{string, string, int}>
     */
    public array $responseCookies = [];

    private readonly string $rootUrl;
    private readonly string $currentUrl;
    private array $cache = [];

    /**
     * 設定、管理テーブル、ページ／コンテンツ指定（"pageid" または "pageid/contentid"）から生成対象とリンクの基準を決める。
     *
     * @param array $config パス解決済みの実行時設定。
     * @param array $tables groups と pages を含む管理テーブル。
     * @param string $targetId 生成対象の "pageid" または "pageid/contentid"。省略時は空文字。
     * @param bool $local true なら静的生成、false なら Web 応答。
     * @param string $address リクエスト元のアドレス。
     * @param array<string, string> $cookies 受信 Cookie。
     * @param bool $writeState カウンタやログなどの状態ファイルの更新を許可する。
     * @param array<string, int> $bannerPositions 読み取り専用時に使用するメモリ上のバナー表示位置。
     */
    public function __construct(
        public readonly array $config,
        array $tables,
        string $targetId = '',
        public readonly bool $local = false,
        public readonly string $address = '',
        public readonly array $cookies = [],
        public readonly bool $writeState = true,
        public array $bannerPositions = [],
        public readonly array $requestValues = [],
        string $device = 'pc',
    ) {
        $this->device = normalizeDevice($device);
        $this->pages = $tables['pages'] ?? [];
        $this->rawGroups = $tables['groups'] ?? [];
        [$reqPageId, $reqContentId] = parseTargetId($targetId);
        $this->explicitContentId = $reqContentId;
        $this->depth = ($reqContentId !== null && $reqContentId !== '') ? 1 : 0;
        $this->page = $reqPageId !== '' ? findRow($this->pages, 'pageid', $reqPageId) : [];
        $this->content = $this->page !== [] ? resolvePageContent($this->page, $reqContentId) : [];
        $this->pageId = (string) ($this->content['pageid'] ?? '');
        $this->contentId = (string) ($this->content['contentid'] ?? '');
        $resolvedCid = $this->contentId !== '' ? $this->contentId : null;
        $this->groups = array_map(
            static fn(array $g): array => resolveGroupContent($g, $resolvedCid),
            $this->rawGroups
        );
        $groupId = $this->content['groupid'] ?? null;
        $this->group = findRow($this->groups, 'groupid', $groupId !== '' ? $groupId : null);
        $this->route = groupRoute($this->groups, $groupId !== '' ? $groupId : null);
        $this->rootUrl = $local ? $config['docRoot'] : rtrim($config['webRoot'], '/');
        $baseCurrent = $local ? $config['htmlOutputDir'] : $this->rootUrl;
        $this->currentUrl = $this->depth > 0 && $reqPageId !== ''
            ? rtrim($baseCurrent, '/') . '/' . $reqPageId
            : $baseCurrent;
    }

    /**
     * 現在の階層深度に応じた相対パスの基準プレフィックス（"./" または "../"）を返す。
     */
    public function assetPrefix(): string
    {
        return $this->depth > 0 ? str_repeat('../', $this->depth) : './';
    }

    /**
     * コア組み込みアセットやルート直下エンドポイントへの相対 URL を返す。
     */
    public function assetUrl(string $name): string
    {
        return $this->assetPrefix() . ltrim($name, './');
    }

    /**
     * pageid と任意の contentid から、生成モードと現在深度に合った相対リンクを返す。
     * $inheritContentId が true かつ $contentId 省略時は、現在の明示 contentid が遷移先に存在すれば引き継ぐ。
     */
    public function pageUrl(string $pageId, ?string $contentId = null, bool $inheritContentId = false): string
    {
        $resolvedContentId = $contentId;
        if (($resolvedContentId === null || $resolvedContentId === '') && $inheritContentId && $this->explicitContentId !== null) {
            $targetPage = findRow($this->pages, 'pageid', $pageId);
            if ($targetPage !== [] && pageHasContentId($targetPage, $this->explicitContentId)) {
                $resolvedContentId = $this->explicitContentId;
            }
        }
        $prefix = $this->assetPrefix();
        $encodedPage = rawurlencode($pageId);
        if ($resolvedContentId !== null && $resolvedContentId !== '') {
            $encodedContent = rawurlencode($resolvedContentId);
            return $this->local
                ? "{$prefix}{$encodedPage}/{$encodedContent}.html"
                : "{$prefix}{$encodedPage}/{$encodedContent}";
        }
        return $this->local
            ? "{$prefix}{$encodedPage}.html"
            : "{$prefix}{$encodedPage}";
    }

    /**
     * "[pageid]" または "[pageid]/[contentid]" を URL エンコードし、生成モードに合った相対リンクを返す。
     * contentid 省略時は現在の明示 contentid を遷移先へ引き継ぐ（存在しなければデフォルトへフォールバック）。
     */
    public function contentUrl(string $target, bool $inheritContentId = true): string
    {
        [$pid, $cid] = parseTargetId($target);
        return $this->pageUrl($pid, $cid, $inheritContentId);
    }

    /**
     * 素材パスを現在のルートを基準に解決し、設定に合わせた表示用の参照先を返す。
     */
    public function resourceUrl(string $value): string
    {
        return $this->displayPath(absolutePath($this->rootUrl, $value));
    }

    /**
     * CONTENT type="url" タグを、現在の生成モードに合ったページ URL に変換する。
     */
    public function expandContentUrls(string $text): string
    {
        return preg_replace_callback('~<!-- *mgh:CONTENT\b(.*?)-->~i', function (array $match): string {
            $options = tagOptions($match[1]);
            $type = strtolower($options['type'] ?? '');
            if ($type !== 'url' || !isset($options['target']) || $options['target'] === '') {
                return $match[0];
            }
            return $this->contentUrl($options['target']);
        }, $text);
    }

    /**
     * docRoot を基準にテンプレートや本文のローカルファイルを解決する。
     * 対象がローカルファイルとして扱えない場合や、upperLevelAccess の許可範囲外なら null を返す。
     */
    public function contentPath(string $value): ?string
    {
        $path = absolutePath($this->config['docRoot'], $value);
        // upperLevelAccess はローカルパスの範囲を指定する。URL スキームは対象外。
        if (str_contains($path, "\0") || preg_match('~^(?![a-z]:/)[a-z][a-z0-9+.-]*:~i', $path)) {
            return null;
        }
        // リンク先を含む実体パスを解決してから、許可範囲を判定する。
        $path = canonicalPath($path);
        if (!$this->config['upperLevelAccess'] && !pathWithin($path, $this->config['docRoot'])) {
            return null;
        }
        return $path;
    }

    private function displayPath(string $value): string
    {
        return $this->config['convAbsolutePath'] ? $value : relativePath($value, $this->currentUrl);
    }

    /**
     * HTML からタイトルと本文を取り出す。
     *
     * 本文範囲のタグがあればその位置を使い、取り込んだ本文の参照パスを変換する。
     * 正常に読めたファイルは解決済みパスでキャッシュする。読めた行がない場合や
     * 先頭行の形式が一致しない場合は、タイトルと本文の両方に未検出の文言を返す。
     *
     * @param string $value 素材の参照パスを変換する基準となる、本文ファイルの指定値。
     * @param string $path 解決済みのローカルファイルパス。
     * @return array{title: string, content: string}
     */
    private function readContent(string $value, string $path): array
    {
        if (isset($this->cache[$path])) {
            return $this->cache[$path];
        }
        $lines = readLines($path);
        $rule = $this->config['docTypeRule'] ?? '';
        if (!$lines || ($rule !== '' && !preg_match(configuredRegex($rule), $lines[0]))) {
            return ['title' => CONTENT_NOT_FOUND, 'content' => CONTENT_NOT_FOUND];
        }
        $title = $body = '';
        $titleActive = $bodyActive = false;
        foreach ($lines as $line) {
            // TITLE の開始から終了までを取り出す。
            if (stripos($line, '<TITLE>') !== false) {
                $title = '';
                $titleActive = true;
            }
            if ($titleActive) {
                $title .= $line;
                if (stripos($line, '</TITLE>') !== false) {
                    $title = str_ireplace(['<TITLE>', '</TITLE>', "\n"], '', $title);
                    $titleActive = false;
                }
            }
            // BODY または本文範囲の開始タグで、それまでの本文を捨てて取り込み直す。
            if (stripos($line, '<BODY>') !== false) {
                $body = $line = '';
                $bodyActive = true;
            }
            if (preg_match('~<!--\s*mgh-st:BODY\s*-->~i', $line)) {
                $body = '';
                $bodyActive = true;
            }
            if ($bodyActive && stripos($line, '</BODY>') !== false) {
                break;
            }
            $body .= $line;
            if ($bodyActive && preg_match('~<!--\s*mgh-ed:BODY\s*-->~i', $line)) {
                break;
            }
        }
        return $this->cache[$path] = [
            'title' => $title,
            'content' => $this->convertPaths($body, absolutePath($this->rootUrl, $value)),
        ];
    }

    /**
     * 取り込み元ファイルの docRoot 相対パスを基準に、HTML 断片内の相対参照を変換する。
     */
    public function convertSourcePaths(string $text, string $source): string
    {
        return $this->convertPaths($text, absolutePath($this->rootUrl, $source));
    }

    /**
     * HTML と CSS 中の相対参照を、元のファイル位置を基準に変換する。
     *
     * $base は読み込んだファイルのパスまたは URL。対象の属性と絶対表記の
     * 使用は設定に従う。外部 URL、ルートからのパス、アンカーは保持する。
     */
    private function convertPaths(string $text, string $base): string
    {
        $convert = function (string $value) use ($base): string {
            $value = trimTagValue($value);
            if ($value === '' || preg_match('~^(?:/|\#|[\w+.-]+:)~', $value)) {
                return $value;
            }
            return $this->displayPath(absolutePath($base, $value, true));
        };
        // HTML タグ内の二重引用符付き属性から、設定で有効な参照だけを書き換える。
        $attributes = [];
        foreach (['src' => 'convImgPath', 'background' => 'convBackgroundPath', 'href' => 'convHrefPath'] as $name => $flag) {
            if ($this->config[$flag]) {
                $attributes[] = $name;
            }
        }
        if ($attributes) {
            $pattern = '~(?<![\w:-])(' . implode('|', $attributes) . ')(\s*=\s*")([^"]*)(")~i';
            $text = preg_replace_callback('~<[^>]+>~', static function (array $tag) use ($pattern, $convert): string {
                if (str_starts_with($tag[0], '<!--')) {
                    return $tag[0];
                }
                return preg_replace_callback($pattern, static fn(array $match): string =>
                $match[1] . $match[2] . $convert($match[3]) . $match[4], $tag[0]);
            }, $text);
        }
        if ($this->config['convUrlPath']) {
            $text = preg_replace_callback('~(?<![\w-])url\s*\(([^)]+)\)~i', static fn(array $match): string =>
            'url(' . $convert($match[1]) . ')', $text);
        }
        return $text;
    }

    /**
     * 本文取り込み、テーブル値、ナビゲーション、状態表示のタグを展開する。
     * 既存テンプレートの HTML コメントをタグとして解釈し、対応する置換ルールを適用する。
     *
     * 取り込み先に含まれるタグも最大 100 回まで処理する。取り込み先のファイルが
     * 存在しないときは生成中の HTML を未検出の文言に置き換える。
     * メニュー、カウンタ、レポート、バナーの処理後にページ URL を展開する。
     */
    private function expandTags(string $text): string
    {
        $missing = false;
        // 本文・タイトルを取り込むか、管理テーブルの値を展開する。
        $expand = function (array $match) use (&$missing): string {
            $name = strtoupper($match[1]);
            $options = tagOptions($match[2]);
            if ($name === 'CONTENT') {
                $type = strtolower($options['type'] ?? '');
                $key = $options['key'] ?? null;
                if ($this->device === 'mobile' && !empty($options['key_mobile'])) {
                    $mobileKey = $options['key_mobile'];
                    if (isset($this->content[$mobileKey]) && (string) $this->content[$mobileKey] !== '') {
                        $key = $mobileKey;
                    }
                } elseif (($this->device === 'tablet' || $this->device === 'mobile') && !empty($options['key_tablet'])) {
                    $tabletKey = $options['key_tablet'];
                    if (isset($this->content[$tabletKey]) && (string) $this->content[$tabletKey] !== '') {
                        $key = $tabletKey;
                    }
                }
                if ($type === 'value' && $key !== null && $key !== '') {
                    return wrapWithDeviceVisibility(escapeText($this->content[$key] ?? ''), $options, 'span');
                }
                if (($type === 'title' || $type === 'body') && $key !== null && $key !== '') {
                    $isTitle = $type === 'title';
                    $file = (string) ($this->content[$key] ?? '');
                    $path = $this->contentPath($file);
                    if ($path === null) {
                        return CONTENT_NOT_FOUND;
                    }
                    if (!is_file($path)) {
                        $missing = true;
                        return CONTENT_NOT_FOUND;
                    }
                    $out = $this->readContent($file, $path)[$isTitle ? 'title' : 'content'];
                    return wrapWithDeviceVisibility($out, $options, $isTitle ? 'span' : 'div');
                }
                return $match[0];
            }
            if ($name === 'GROUP') {
                $type = strtolower($options['type'] ?? '');
                $key = $options['key'] ?? null;
                if ($type !== 'value' || $key === null || $key === '') {
                    return $match[0];
                }
                $level = (int) ($options['level'] ?? count($this->route) - 1);
                return wrapWithDeviceVisibility(escapeText($this->route[$level][$key] ?? ''), $options, 'span');
            }
            if ($name === 'IMPORT') {
                $type = strtolower($options['type'] ?? '');
                $file = $options['src'] ?? '';
                if ($this->device === 'mobile' && !empty($options['src_mobile'])) {
                    $file = $options['src_mobile'];
                } elseif (($this->device === 'tablet' || $this->device === 'mobile') && !empty($options['src_tablet'])) {
                    $file = $options['src_tablet'];
                }
                if (($type === 'title' || $type === 'body') && $file !== '') {
                    if (isset($options['pageid']) && $options['pageid'] !== $this->pageId) {
                        return '';
                    }
                    if (isset($options['contentid']) && $options['contentid'] !== $this->contentId) {
                        return '';
                    }
                    $isTitle = $type === 'title';
                    $path = $this->contentPath($file);
                    if ($path === null) {
                        return CONTENT_NOT_FOUND;
                    }
                    if (!is_file($path)) {
                        $missing = true;
                        return CONTENT_NOT_FOUND;
                    }
                    $out = $this->readContent($file, $path)[$isTitle ? 'title' : 'content'];
                    return wrapWithDeviceVisibility($out, $options, $isTitle ? 'span' : 'div');
                }
                return $match[0];
            }
            return $match[0];
        };
        $pattern = '~<!-- *mgh:(IMPORT|CONTENT|GROUP)\b(.*?)-->~i';
        // 取り込んだ本文のタグも展開する。循環参照は繰り返しの上限で打ち切る。
        for ($iteration = 0; $iteration < 100; ++$iteration) {
            $updated = preg_replace_callback($pattern, $expand, $text);
            if ($missing) {
                $text = CONTENT_NOT_FOUND;
                break;
            }
            if ($updated === $text) {
                break;
            }
            $text = $updated;
        }
        $text = renderMenus($this, $text);
        $text = renderCounter($this, $text);
        $text = renderAccessReport($this, $text);
        $text = renderBanners($this, $text);
        $text = renderSearchBox($this, $text);
        $text = renderFormTags($this, $text);
        $text = renderSelectorTags($this, $text);
        return $this->expandContentUrls($text);
    }

    /**
     * デバイス（pc / tablet / mobile）に応じたテンプレート相対パスを解決する。
     * 優先順位: mobile → tablet → pc。
     */
    public function resolveTemplateForDevice(): string
    {
        $pcTpl = (string) ($this->content['template'] ?? '');
        if (!($this->config['responsiveEnabled'] ?? true) || $this->device === 'pc') {
            return $pcTpl;
        }
        $trySiteOverride = function (string $deviceTplDir) use ($pcTpl): ?string {
            $pcDir = rtrim(str_replace('\\', '/', (string) ($this->config['template'] ?? '')), '/');
            $devDir = rtrim(str_replace('\\', '/', trim($deviceTplDir)), '/');
            if ($pcDir === '' || $devDir === '' || $pcTpl === '') {
                return null;
            }
            $normPcTpl = str_replace('\\', '/', $pcTpl);
            $normPcDir = ltrim($pcDir, './');
            $normTplCheck = ltrim($normPcTpl, './');
            if ($normPcDir !== '' && str_starts_with($normTplCheck, $normPcDir . '/')) {
                $relSuffix = substr($normTplCheck, strlen($normPcDir) + 1);
                $candidate = $devDir . '/' . $relSuffix;
                $resolved = $this->contentPath($candidate);
                if ($resolved !== null && is_file($resolved)) {
                    return $candidate;
                }
            }
            return null;
        };

        if ($this->device === 'mobile') {
            $explicitMobile = trim((string) ($this->content['templateMobile'] ?? ''));
            if ($explicitMobile !== '') {
                return $explicitMobile;
            }
            $siteMobile = $trySiteOverride((string) ($this->config['templateMobile'] ?? ''));
            if ($siteMobile !== null) {
                return $siteMobile;
            }
        }
        // tablet または mobile フォールバック
        $explicitTablet = trim((string) ($this->content['templateTablet'] ?? ''));
        if ($explicitTablet !== '') {
            return $explicitTablet;
        }
        $siteTablet = $trySiteOverride((string) ($this->config['templateTablet'] ?? ''));
        if ($siteTablet !== null) {
            return $siteTablet;
        }
        return $pcTpl;
    }

    /**
     * 現在のコンテンツをマージした HTML を返す。
     *
     * 設定に従って日別アクセスログを処理し、テンプレートのパスとタイトルを
     * 変換してからタグと置換ワードを適用する。テンプレートを参照できない場合は
     * E01001 を含むエラー HTML を返す。
     */
    public function mergeHtml(): string
    {
        if ($this->writeState) {
            writeAccessLog($this);
        }
        $template = $this->resolveTemplateForDevice();
        $path = $this->contentPath($template);
        if ($path === null || !is_file($path)) {
            return $this->errorPage('E01001');
        }
        $text = $this->convertPaths(implode(readLines($path)), absolutePath($this->rootUrl, $template));
        $title = $this->config['defaultTitle'] ?? '';
        if ($title !== '') {
            if (!empty($this->group['caption'])) {
                $title .= ' - ' . $this->group['caption'];
            }
            $text = preg_replace_callback('~<TITLE>.+?</TITLE>~i', static fn(): string =>
            '<TITLE>' . escapeText($title) . '</TITLE>', $text);
        }
        $text = $this->expandTags($text);
        $text = injectResponsiveStyles($text, $this->config);
        foreach ($this->config['replaceWord'] ?? [] as $key => $value) {
            $text = preg_replace_callback(configuredRegex((string) $key), static fn(): string => escapeText($value), $text);
        }
        return $text;
    }

    /**
     * 設定に従ってエラーコードを記録し、トップへのリンクとコードを含むエラー HTML を返す。
     * エラーコードは生成した HTML のコメントに埋め込む。Web の応答ヘッダーは配信側で設定し、
     * 同じエラー HTML を CLI の静的出力にも使う。
     */
    private function errorPage(string $code): string
    {
        writeLog($this, $code);
        $title = escapeText($this->config['defaultTitle']);
        $top = escapeAttribute($this->config['topPage']);
        return '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN">' . "\n"
            . '<HTML><HEAD><META http-equiv="Content-Type" content="text/html; charset=UTF-8">'
            . "<TITLE>$title</TITLE></HEAD><BODY><H3>$title</H3>"
            . '指定されたページ見つかりませんでした。<BR>'
            . "<A href=\"$top\" target=\"_top\">>>トップページに戻る</A><BR>"
            . "<!-- $code --></BODY></HTML>\n";
    }
}
