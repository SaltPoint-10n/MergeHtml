<?php

declare(strict_types=1);

namespace MergeHtml\Core;

/**
 * サイト内の管理テーブル（グループ・コンテンツ）と本文 HTML を対象とした組み込み全文検索。
 */

const SEARCH_MAX_QUERY_CHARS = 200;
const SEARCH_MAX_TERMS = 8;
const SEARCH_DEFAULT_LIMIT = 50;

/**
 * 検索クエリを空白（半角・全角）で分割し、最大件数以内の検索語リストを返す。
 *
 * @return list<string>
 */
function parseSearchTerms(string $query): array
{
    $trimmed = trim($query);
    if ($trimmed === '') {
        return [];
    }
    if (function_exists('mb_substr')) {
        $trimmed = mb_substr($trimmed, 0, SEARCH_MAX_QUERY_CHARS, 'UTF-8');
    } else {
        $trimmed = substr($trimmed, 0, SEARCH_MAX_QUERY_CHARS);
    }
    $parts = preg_split('~[\s\x{3000}]+~u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $terms = [];
    $seen = [];
    foreach ($parts as $part) {
        $key = function_exists('mb_strtolower') ? mb_strtolower($part, 'UTF-8') : strtolower($part);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $terms[] = $part;
        if (count($terms) >= SEARCH_MAX_TERMS) {
            break;
        }
    }
    return $terms;
}

/**
 * HTML 文字列から検索対象のプレーンテキストを抽出する。
 */
function extractSearchableText(string $html): string
{
    if (preg_match('~<!--\s*mgh-st:BODY\s*-->(.*?)<!--\s*mgh-ed:BODY\s*-->~is', $html, $m)) {
        $body = $m[1];
    } elseif (preg_match('~<body\b[^>]*>(.*?)</body>~is', $html, $m)) {
        $body = $m[1];
    } else {
        $body = $html;
    }
    $body = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $body) ?? $body;
    $body = preg_replace('~<!--.*?-->~s', ' ', $body) ?? $body;
    $text = strip_tags($body);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('~[\s\x{3000}]+~u', ' ', $text) ?? $text;
    return trim($text);
}

/**
 * テキスト文字列内のキーワードを <mark> でハイライトした安全な HTML を返す。
 *
 * @param list<string> $terms
 */
function highlightSearchTerms(string $text, array $terms): string
{
    $escaped = escapeText($text);
    if ($terms === [] || $escaped === '') {
        return $escaped;
    }
    $escapedTerms = [];
    foreach ($terms as $term) {
        $e = escapeText($term);
        if ($e !== '') {
            $escapedTerms[] = preg_quote($e, '~');
        }
    }
    if ($escapedTerms === []) {
        return $escaped;
    }
    usort($escapedTerms, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
    $pattern = '~(' . implode('|', $escapedTerms) . ')~iu';
    return preg_replace($pattern, '<mark>$1</mark>', $escaped) ?? $escaped;
}

/**
 * 本文から最初にヒットした語の前後の抜粋を作成し、ハイライト済み HTML を返す。
 *
 * @param list<string> $terms
 */
function buildSearchSnippet(string $text, array $terms, int $maxLength = 140): string
{
    if ($text === '') {
        return '';
    }
    $useMb = function_exists('mb_strlen') && function_exists('mb_stripos') && function_exists('mb_substr');
    $len = $useMb ? mb_strlen($text, 'UTF-8') : strlen($text);
    $pos = null;
    foreach ($terms as $term) {
        $found = $useMb ? mb_stripos($text, $term, 0, 'UTF-8') : stripos($text, $term);
        if ($found !== false && ($pos === null || $found < $pos)) {
            $pos = $found;
        }
    }
    $start = $pos === null ? 0 : max(0, $pos - 40);
    $slice = $useMb ? mb_substr($text, $start, $maxLength, 'UTF-8') : substr($text, $start, $maxLength);
    $prefix = $start > 0 ? '…' : '';
    $suffix = ($start + ($useMb ? mb_strlen($slice, 'UTF-8') : strlen($slice))) < $len ? '…' : '';
    return $prefix . highlightSearchTerms($slice, $terms) . $suffix;
}

/**
 * 管理テーブルのコンテンツ一覧からキーワードに一致するページを AND 検索して返す。
 *
 * @return array{
 *   query: string,
 *   terms: list<string>,
 *   total: int,
 *   items: list<array{contentid: string, caption: string, groupPath: string, url: string, snippetHtml: string, score: int}>
 * }
 */
function searchSite(MergeContext $context, string $query, int $limit = SEARCH_DEFAULT_LIMIT): array
{
    $trimmed = trim($query);
    if (function_exists('mb_substr')) {
        $trimmed = mb_substr($trimmed, 0, SEARCH_MAX_QUERY_CHARS, 'UTF-8');
    } else {
        $trimmed = substr($trimmed, 0, SEARCH_MAX_QUERY_CHARS);
    }
    $terms = parseSearchTerms($trimmed);
    if ($terms === []) {
        return ['query' => $trimmed, 'terms' => [], 'total' => 0, 'items' => []];
    }

    $useMb = function_exists('mb_stripos');
    $hits = [];
    $seq = 0;
    foreach ($context->pages as $page) {
        $pageId = trim((string) ($page['pageid'] ?? ''));
        $contentsMap = $page['contents'] ?? null;
        if ($pageId === '' || !is_array($contentsMap) || $contentsMap === []) {
            continue;
        }
        $groupId = $page['groupid'] ?? null;
        $rawRoute = groupRoute($context->rawGroups, is_string($groupId) ? $groupId : null);
        $defaultCid = defaultContentId($page);

        foreach ($contentsMap as $cid => $cEntry) {
            if (!is_array($cEntry)) {
                continue;
            }
            $row = resolvePageContent($page, (string) $cid);
            if ($row === []) {
                continue;
            }
            $groupNames = [];
            foreach ($rawRoute as $rawGroup) {
                $g = resolveGroupContent($rawGroup, (string) $cid);
                if ((int) ($g['level'] ?? 0) > 0 && !empty($g['caption'])) {
                    $groupNames[] = (string) $g['caption'];
                }
            }
            $groupPath = implode(' > ', $groupNames);
            $caption = (string) ($row['caption'] ?? '');

            $bodyParts = [];
            foreach ($row as $key => $val) {
                if (!is_string($val) || $val === '' || $key === 'pageid' || $key === 'contentid' || $key === 'groupid' || $key === 'caption' || $key === 'template') {
                    continue;
                }
                if (preg_match('~^banner~i', (string) $key) || !preg_match('~\.html?$~i', $val)) {
                    continue;
                }
                $filePath = $context->contentPath($val);
                if ($filePath !== null && is_file($filePath)) {
                    try {
                        $bodyParts[] = extractSearchableText(readUtf8($filePath));
                    } catch (\Throwable) {
                        // 読み込み不可ファイルはスキップ
                    }
                }
            }
            $bodyText = trim(implode(' ', $bodyParts));

            $score = 0;
            $matchedAll = true;
            foreach ($terms as $term) {
                $inCaption = $caption !== '' && (($useMb ? mb_stripos($caption, $term, 0, 'UTF-8') : stripos($caption, $term)) !== false);
                $inGroup = $groupPath !== '' && (($useMb ? mb_stripos($groupPath, $term, 0, 'UTF-8') : stripos($groupPath, $term)) !== false);
                $inBody = $bodyText !== '' && (($useMb ? mb_stripos($bodyText, $term, 0, 'UTF-8') : stripos($bodyText, $term)) !== false);
                if (!$inCaption && !$inGroup && !$inBody) {
                    $matchedAll = false;
                    break;
                }
                if ($inCaption) {
                    $score += 10;
                }
                if ($inGroup) {
                    $score += 5;
                }
                if ($inBody) {
                    $score += 3;
                }
            }
            if (!$matchedAll) {
                continue;
            }

            $cidStr = (string) $cid;
            $isDefault = ($cidStr === $defaultCid);
            $url = $isDefault
                ? $context->pageUrl($pageId, null, false)
                : $context->pageUrl($pageId, $cidStr, false);
            $hits[] = [
                'pageid' => $pageId,
                'contentid' => $cidStr,
                'caption' => $caption !== '' ? $caption : $pageId,
                'groupPath' => $groupPath,
                'url' => $url,
                'snippetHtml' => buildSearchSnippet($bodyText, $terms),
                'score' => $score,
                '_order' => $seq++,
            ];
        }
    }

    usort($hits, static fn(array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['_order'] <=> $b['_order']));
    $total = count($hits);
    $items = [];
    foreach (array_slice($hits, 0, max(1, $limit)) as $item) {
        unset($item['_order']);
        $items[] = $item;
    }

    return [
        'query' => $trimmed,
        'terms' => $terms,
        'total' => $total,
        'items' => $items,
    ];
}

/**
 * <!-- mgh:SEARCH type="box" ... --> タグを検索フォーム HTML に展開する。
 * スタイルはインライン出力せず、コア内蔵 CSS（./mghsearch.css）またはテンプレート側 CSS で装飾する。
 * 静的 HTML 生成（$context->local === true）時は見た目を維持したダミーフォームを出力し、
 * 送信時に外部コアアセット JS（./mghsearch.js）で利用不可メッセージを表示する。
 */
function renderSearchBox(MergeContext $context, string $text): string
{
    if (!preg_match('~<!--\s*mgh:SEARCH\b~i', $text)) {
        return $text;
    }
    $expanded = false;
    $staticExpanded = false;
    $text = preg_replace_callback('~<!--\s*mgh:SEARCH\b(.*?)-->~i', static function (array $match) use ($context, &$expanded, &$staticExpanded): string {
        $options = tagOptions($match[1]);
        $searchType = strtolower(trim((string) ($options['type'] ?? 'box')));
        if ($searchType !== '' && $searchType !== 'box') {
            return $match[0];
        }
        $expanded = true;
        $placeholder = escapeAttribute($options['placeholder'] ?? 'サイト内検索...');
        $button = escapeText($options['button'] ?? '検索');
        $extraClass = trim((string) ($options['class'] ?? ''));
        $mobileMode = strtolower(trim((string) ($options['mobile_mode'] ?? '')));
        $tabletMode = strtolower(trim((string) ($options['tablet_mode'] ?? '')));
        $visClasses = responsiveVisibilityClasses($options);
        $boxClass = escapeAttribute($extraClass !== '' ? "mgh-search-box $extraClass" : 'mgh-search-box');
        if ($context->local) {
            $staticExpanded = true;
            $staticMsg = escapeAttribute($options['static_message'] ?? '静的 HTML 版ではサイト内検索は利用できません。');
            $inner = "<div class=\"$boxClass\">"
                . "<form class=\"mgh-search-box-form\" action=\"#\" method=\"get\" data-mgh-static-search=\"1\" data-static-message=\"$staticMsg\">"
                . "<input class=\"mgh-search-box-input\" type=\"search\" name=\"q\" value=\"\" placeholder=\"$placeholder\" maxlength=\"200\">"
                . "<button class=\"mgh-search-box-button\" type=\"submit\">$button</button>"
                . '</form></div>';
        } else {
            $searchAction = escapeAttribute($context->assetUrl('search'));
            $inner = "<div class=\"$boxClass\">"
                . "<form class=\"mgh-search-box-form\" action=\"$searchAction\" method=\"get\">"
                . "<input class=\"mgh-search-box-input\" type=\"search\" name=\"q\" value=\"\" placeholder=\"$placeholder\" maxlength=\"200\">"
                . "<button class=\"mgh-search-box-button\" type=\"submit\">$button</button>"
                . '</form></div>';
        }
        if ($mobileMode === '' && $tabletMode === '' && $visClasses === '') {
            return $inner;
        }
        $wrapClasses = ['mgh-search-wrap'];
        if ($visClasses !== '') {
            $wrapClasses[] = $visClasses;
        }
        if ($mobileMode !== '') {
            $wrapClasses[] = "mgh-search-mobile-{$mobileMode}";
        }
        if ($tabletMode !== '') {
            $wrapClasses[] = "mgh-search-tablet-{$tabletMode}";
        }
        $toggleBtn = ($mobileMode === 'toggle' || $tabletMode === 'toggle')
            ? '<button type="button" class="mgh-search-toggle-btn" data-mgh-search-toggle="1" aria-expanded="false">' . $button . '</button>'
            : '';
        return '<div class="' . escapeAttribute(implode(' ', $wrapClasses)) . '">' . $toggleBtn . $inner . '</div>';
    }, $text) ?? $text;
    if ($expanded) {
        $text = injectCoreStylesheet($text, $context->assetUrl('mghsearch.css'), '~<link\b[^>]*href\s*=\s*["\'][^"\']*search\.css(?:\?[^"\']*)?["\']~i');
    }
    if ($staticExpanded && !str_contains($text, 'data-mgh-search-script="1"')) {
        $searchJs = escapeAttribute($context->assetUrl('mghsearch.js'));
        $scriptTag = "<script src=\"$searchJs\" data-mgh-search-script=\"1\" defer></script>";
        if (preg_match('~</body\s*>~i', $text)) {
            $text = preg_replace('~</body\s*>~i', "$scriptTag\n</body>", $text, 1) ?? ($text . "\n" . $scriptTag);
        } else {
            $text .= "\n" . $scriptTag;
        }
    }
    return $text;
}

/**
 * サイト内検索結果ページの HTML を生成して返す。
 */
function renderSearchPage(MergeContext $context, string $query): string
{
    $result = searchSite($context, $query);
    $siteTitle = (string) ($context->config['defaultTitle'] ?? 'サイト内検索');
    if ($siteTitle === '') {
        $siteTitle = 'サイト内検索';
    }
    $pageTitle = $result['query'] !== ''
        ? '「' . $result['query'] . '」の検索結果 - ' . $siteTitle
        : 'サイト内検索 - ' . $siteTitle;
    $topUrl = escapeAttribute($context->contentUrl('top'));
    $escapedQuery = escapeAttribute($result['query']);

    if ($result['terms'] === []) {
        $bodyHtml = '<p class="mgh-search-msg">検索したいキーワードを入力してください（スペース区切りで複数語の AND 検索ができます）。</p>';
    } elseif ($result['total'] === 0) {
        $bodyHtml = '<p class="mgh-search-msg">「<strong>' . escapeText($result['query']) . '</strong>」に一致するページは見つかりませんでした。</p>';
    } else {
        $shown = count($result['items']);
        $summary = $result['total'] > $shown
            ? sprintf('「<strong>%s</strong>」の検索結果：%d 件（上位 %d 件を表示）', escapeText($result['query']), $result['total'], $shown)
            : sprintf('「<strong>%s</strong>」の検索結果：%d 件', escapeText($result['query']), $result['total']);
        $listHtml = '';
        foreach ($result['items'] as $item) {
            $url = escapeAttribute($item['url']);
            $titleHtml = highlightSearchTerms($item['caption'], $result['terms']);
            $groupHtml = $item['groupPath'] !== ''
                ? '<div class="mgh-search-group">' . highlightSearchTerms($item['groupPath'], $result['terms']) . '</div>'
                : '';
            $snippetHtml = $item['snippetHtml'] !== ''
                ? '<p class="mgh-search-snippet">' . $item['snippetHtml'] . '</p>'
                : '';
            $listHtml .= "<li class=\"mgh-search-item\">$groupHtml<a class=\"mgh-search-link\" href=\"$url\">$titleHtml</a>$snippetHtml</li>\n";
        }
        $bodyHtml = "<p class=\"mgh-search-summary\">$summary</p>\n<ul class=\"mgh-search-list\">\n$listHtml</ul>";
    }

    $escapedPageTitle = escapeText($pageTitle);
    $escapedSiteTitle = escapeText($siteTitle);
    return <<<HTML
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>$escapedPageTitle</title>
<style>
  body { margin: 0; padding: 20px 16px; background: #f4f7fb; color: #1e293b; font-family: "Meiryo", "Hiragino Kaku Gothic ProN", sans-serif; font-size: 14px; line-height: 1.6; }
  .mgh-search-wrap { max-width: 920px; margin: 0 auto; background: #ffffff; border: 1px solid #cbd5e1; border-radius: 6px; padding: 20px 24px; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06); }
  .mgh-search-header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; border-bottom: 2px solid #0064a8; padding-bottom: 10px; margin-bottom: 16px; }
  .mgh-search-header h1 { margin: 0; font-size: 18px; color: #0064a8; }
  .mgh-search-back { color: #0064a8; text-decoration: none; font-size: 13px; }
  .mgh-search-back:hover { text-decoration: underline; }
  .mgh-search-form { display: flex; gap: 8px; margin-bottom: 16px; background: #f4ec07; border: 1px solid #909090; padding: 6px 8px; border-radius: 4px; }
  .mgh-search-form input[type="search"] { flex: 1; min-width: 0; padding: 6px 10px; font-size: 14px; border: 1px solid #94a3b8; border-radius: 3px; background: #ffffff; }
  .mgh-search-form button { padding: 6px 16px; font-size: 14px; font-weight: bold; color: #ffffff; background: #0064a8; border: none; border-radius: 3px; cursor: pointer; }
  .mgh-search-form button:hover { background: #004e84; }
  .mgh-search-summary, .mgh-search-msg { margin: 0 0 14px; color: #334155; }
  .mgh-search-list { list-style: none; margin: 0; padding: 0; }
  .mgh-search-item { padding: 12px 0; border-top: 1px solid #e2e8f0; }
  .mgh-search-item:first-child { border-top: none; }
  .mgh-search-group { font-size: 12px; color: #64748b; margin-bottom: 2px; }
  .mgh-search-link { font-size: 16px; font-weight: bold; color: #0056b3; text-decoration: none; }
  .mgh-search-link:hover { text-decoration: underline; }
  .mgh-search-snippet { margin: 4px 0 0; font-size: 13px; color: #475569; }
  mark { background: #fef08a; color: #0f172a; padding: 0 2px; border-radius: 2px; }
</style>
</head>
<body>
<div class="mgh-search-wrap">
  <div class="mgh-search-header">
    <h1>$escapedSiteTitle - サイト内検索</h1>
    <a class="mgh-search-back" href="$topUrl">&laquo; トップページに戻る</a>
  </div>
  <form class="mgh-search-form" action="./search" method="get">
    <input type="search" name="q" value="$escapedQuery" placeholder="キーワードを入力（スペース区切りで複数語検索）" maxlength="200" autofocus>
    <button type="submit">検索</button>
  </form>
  $bodyHtml
</div>
</body>
</html>
HTML;
}
