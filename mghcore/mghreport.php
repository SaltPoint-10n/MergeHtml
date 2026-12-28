<?php

declare(strict_types=1);

namespace MergeHtml\Core;

use DateTimeImmutable;
use RuntimeException;

/**
 * 設定で有効になっている日別ログへ、コンテンツのアクセスを追記する。
 *
 * 1 行あたり ";# YYYY/MM/DD HH:MM:SS,IP,経路,pageid,contentid,ページ名" の 6 列で記録する。
 * 日付ファイルが未作成なら、古いログを整理して集計を作る。
 * 静的生成は localhost として記録し、空のページ ID は追記対象外とする。
 */
function writeAccessLog(MergeContext $context): void
{
    $config = $context->config;
    $pattern = $config['accessLogFile'] ?? '';
    if ($pattern === '') {
        return;
    }
    withLock($config, 'accesslog', static function () use ($context, $config, $pattern): void {
        $now = new DateTimeImmutable();
        $file = sprintf($pattern, $now->format('Ymd'));
        clearstatcache(true, $file);
        if (!is_file($file)) {
            $files = glob(sprintf($pattern, '*'), GLOB_NOESCAPE) ?: [];
            $count = max(0, count($files) - (int) $config['accessLogCount'] + 1);
            foreach (array_slice($files, 0, $count) as $old) {
                if (is_file($old) && !@unlink($old)) {
                    throw new RuntimeException("Could not remove old access log: $old");
                }
            }
            createAccessReport($context);
        }
        $pageId = $context->pageId;
        if ($pageId !== '') {
            // 日別ログの肥大化によるディスク枯渇を防ぐため、設定上限を超えた場合は追記を打ち切る。
            $maxBytes = (int) ($config['logFileMaxSize'] ?? 0);
            if ($maxBytes > 0 && is_file($file) && (filesize($file) ?: 0) >= $maxBytes) {
                return;
            }
            $contentId = $context->contentId;
            $caption = trim((string) preg_replace('~[\r\n]+~', ' ', (string) ($context->content['caption'] ?? '')));
            $route = implode('>', array_column($context->route, 'groupid'));
            $rawAddress = $context->local ? 'localhost' : ($context->address ?: 'unknown');
            $address = preg_replace('~[\r\n,]+~', '', $rawAddress) ?? 'unknown';
            appendText($file, ';# ' . $now->format('Y/m/d H:i:s') . ",$address,$route,$pageId,$contentId,$caption\n");
        }
    });
}

/**
 * レポート CSV 内のフィールドにカンマが含まれて列ズレしないよう HTML 実体参照へ置換する。
 */
function escapeReportCsv(string $html): string
{
    return str_replace(',', '&#44;', $html);
}

/**
 * 除外設定（pageid 単体、または pageid/contentid 形式）に該当するか判定する。
 *
 * @param array<string, bool> $excluded
 */
function isExcludedFromReport(array $excluded, string $pageId, string $contentId): bool
{
    return isset($excluded[$pageId]) || ($contentId !== '' && isset($excluded["$pageId/$contentId"]));
}

/**
 * 表示名をエスケープし、遷移先のあるグループはリンクにして返す。
 */
function reportGroupLink(array $row): string
{
    $caption = escapeText($row['caption'] ?? '');
    if (empty($row['url'])) {
        return $caption;
    }
    // CONTENT type="url" タグは保存形式に残し、Web と CLI の各モードでリンクを展開する。
    $rawUrl = sanitizeNavigationUrl((string) $row['url']);
    if ($rawUrl === '') {
        return $caption;
    }
    if (preg_match('~^<!--\s*mgh:CONTENT\b[^<>]*-->$~i', trim($rawUrl))) {
        $url = str_replace('"', "'", trim($rawUrl));
    } else {
        $url = escapeAttribute($rawUrl);
    }
    $target = escapeAttribute($row['target'] ?? '');
    return "<A href=\"$url\" target=\"$target\">$caption</A>";
}

/**
 * 昨日から設定日数分のログを (経路, pageid, contentid) 単位で累積集計し、レポートファイルを更新する。
 * ログとレポートのパス設定があり、集計用ロックを取得した場合に書き込む。
 */
function createAccessReport(MergeContext $context): void
{
    $config = $context->config;
    if (empty($config['accessReportFile']) || empty($config['accessLogFile'])) {
        return;
    }
    withLock($config, 'accessreport', static function () use ($context, $config): void {
        $excludeItems = array_filter(
            array_map('trim', explode(',', (string) ($config['accessReportNotSumContent'] ?? ''))),
            static fn(string $v): bool => $v !== ''
        );
        $excluded = array_fill_keys($excludeItems, true);

        // 経路・pageid・contentid をキーにし、集計対象ページの件数を 0 で初期化する。
        $counts = [];
        $captions = [];
        foreach ($context->groups as $group) {
            $route = implode('>', array_column(groupRoute($context->groups, $group['groupid']), 'groupid'));
            foreach ($context->pages as $page) {
                if (($page['groupid'] ?? null) !== $group['groupid']) {
                    continue;
                }
                $pid = (string) ($page['pageid'] ?? '');
                if ($pid === '') {
                    continue;
                }
                $contentsMap = isset($page['contents']) && is_array($page['contents']) ? $page['contents'] : [];
                foreach (array_keys($contentsMap) as $cid) {
                    $cidStr = (string) $cid;
                    if (!isExcludedFromReport($excluded, $pid, $cidStr)) {
                        $counts[$route][$pid][$cidStr] = 0;
                    }
                }
            }
        }

        $day = new DateTimeImmutable();
        $output = '';
        for ($days = 1; $days <= (int) $config['accessReportSumDays']; ++$days) {
            $day = $day->modify('-1 day');
            $file = sprintf($config['accessLogFile'], $day->format('Ymd'));
            // 集計対象外の ID を除いて日別ログを加算する。
            // 日別ファイルがない日は、それまでの集計を引き継ぐ。
            foreach (readLines($file) as $line) {
                $fields = explode(',', rtrim($line, "\r\n"), 6);
                if (count($fields) < 5) {
                    continue;
                }
                $route = $fields[2];
                $pid = $fields[3];
                $cid = $fields[4];
                $caption = $fields[5] ?? '';
                if ($pid === '' || isExcludedFromReport($excluded, $pid, $cid)) {
                    continue;
                }
                $counts[$route][$pid][$cid] = ($counts[$route][$pid][$cid] ?? 0) + 1;
                if ($caption !== '') {
                    $captions[$route][$pid][$cid] = $caption;
                }
            }
            $rows = accessReportRows($context, $counts, $captions);
            foreach ($rows as $row) {
                $output .= ';# ' . $day->format('Y/m/d') . ",$row\n";
            }
        }
        writeText($config['accessReportFile'], $output);
    });
}

/**
 * 経路・pageid・contentid ごとの累計を、保存形式の行にして返す。
 * 先頭にゼロ埋めした件数を置き、その文字列表現を降順に並べる。
 *
 * @param array<string, array<string, array<string, int>>> $counts
 * @param array<string, array<string, array<string, string>>> $captions
 * @return list<string>
 */
function accessReportRows(MergeContext $context, array $counts, array $captions = []): array
{
    $rows = [];
    $groupsCache = [];
    foreach ($counts as $route => $pages) {
        foreach ($pages as $pid => $contents) {
            $page = findRow($context->pages, 'pageid', (string) $pid);
            foreach ($contents as $cid => $count) {
                $cidStr = (string) $cid;
                $content = $page !== [] ? resolvePageContent($page, $cidStr !== '' ? $cidStr : null) : [];
                $groupId = $content['groupid'] ?? null;

                if (!isset($groupsCache[$cidStr])) {
                    $groupsCache[$cidStr] = array_map(
                        static fn(array $g): array => resolveGroupContent($g, $cidStr !== '' ? $cidStr : null),
                        $context->rawGroups
                    );
                }
                $resolvedGroups = $groupsCache[$cidStr];

                $group = reportGroupLink(findRow($resolvedGroups, 'groupid', $groupId !== '' ? $groupId : null));
                $captionText = $captions[$route][$pid][$cidStr] ?? (string) ($content['caption'] ?? '');
                $caption = escapeText($captionText);
                $target = $cidStr !== '' ? "$pid/$cidStr" : (string) $pid;
                $link = "<A href=\"<!-- mgh:CONTENT type='url' target='$target' -->\" target=\"_top\">$caption</A>";

                $parents = [];
                foreach (groupRoute($resolvedGroups, $groupId !== '' ? $groupId : null) as $parent) {
                    if ((int) $parent['level'] > 0) {
                        $parents[] = reportGroupLink($parent);
                    }
                }
                $rows[] = sprintf(
                    '%09d,%s,%s,%s,%s,%s,%s',
                    $count,
                    $route,
                    $pid,
                    $cidStr,
                    escapeReportCsv($group),
                    escapeReportCsv($link),
                    escapeReportCsv(implode('>', $parents))
                );
            }
        }
    }
    rsort($rows, SORT_STRING);
    return $rows;
}

/**
 * pageids / contentids 属性を解析し、区別モードと許可 ID リストを返す。
 *
 * - "" : 条件・区別から除外（合算）
 * - "*" : すべての ID を区別
 * - カンマ区切り ID : 指定 ID のみ抽出して区別（${pageid} / ${contentid} を現在値へ展開）
 *
 * @return array{mode: 'all'|'exclude'|'list', ids: list<string>}
 */
function parseReportFilter(string $raw, string $currentValue, string $placeholder): array
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return ['mode' => 'exclude', 'ids' => []];
    }
    if ($trimmed === '*') {
        return ['mode' => 'all', 'ids' => []];
    }
    $ids = [];
    foreach (explode(',', $trimmed) as $token) {
        $item = trim($token);
        if ($item === '') {
            continue;
        }
        if ($item === '*') {
            return ['mode' => 'all', 'ids' => []];
        }
        if (strcasecmp($item, $placeholder) === 0) {
            if ($currentValue !== '') {
                $ids[] = $currentValue;
            }
            continue;
        }
        $ids[] = $item;
    }
    if ($ids === []) {
        return ['mode' => 'exclude', 'ids' => []];
    }
    return ['mode' => 'list', 'ids' => array_values(array_unique($ids))];
}

/**
 * アクセスレポートのタグを展開し、その位置に順位表を挿入した HTML を返す。
 *
 * 日数、件数、表示形式、列見出し、および pageids（既定 "*"）/ contentids（既定 ""）の
 * フィルタ・合算指定に従う。
 * Web 表示では保存済みの集計を参照する。表示時の初回集計は状態更新が有効な場合に行う。
 */
function renderAccessReport(MergeContext $context, string $text): string
{
    return preg_replace_callback('~<!--\s*mgh:ACCESS\b(.*?)-->~i', static function (array $match) use ($context): string {
        $options = tagOptions($match[1]);
        if (strtolower(trim((string) ($options['type'] ?? ''))) !== 'report') {
            return $match[0];
        }
        $top = max(1, (int) ($options['top'] ?? 1));
        $days = max(1, (int) ($options['days'] ?? 1));
        $view = strtolower(trim((string) ($options['view'] ?? 'content_only')));
        $pageFilter = parseReportFilter(
            array_key_exists('pageids', $options) ? (string) $options['pageids'] : '*',
            $context->pageId,
            '${pageid}'
        );
        $contentFilter = parseReportFilter(
            array_key_exists('contentids', $options) ? (string) $options['contentids'] : '',
            $context->contentId,
            '${contentid}'
        );

        $rows = '';
        if ((int) ($options['title'] ?? 0) === 1) {
            $labels = match ($view) {
                'content_only' => ['コンテンツ'],
                'simple' => ['グループ', 'コンテンツ'],
                'simple2' => ['グループ/コンテンツ'],
                'detail' => ['ｱｸｾｽ', 'グループ', 'コンテンツ'],
                default => [],
            };
            $rows = '<TR><TH class="header" style="text-align:center;width:40px;">順位</TH>';
            foreach ($labels as $label) {
                $rows .= "<TH class=\"header\">$label</TH>";
            }
            $rows .= "</TR>\n";
        }
        $file = $context->config['accessReportFile'] ?? '';
        if ($file === '') {
            return '<DIV class="access_report"><TABLE>' . $rows . '</TABLE></DIV>';
        }
        if ($context->writeState && !is_file($file)) {
            createAccessReport($context);
        }

        $date = (new DateTimeImmutable())->modify("-$days days")->format(';# Y/m/d');
        $distinguishPage = $pageFilter['mode'] !== 'exclude';
        $distinguishContent = $contentFilter['mode'] !== 'exclude';

        // 該当日の 8 列レコードを読み込み、pageids / contentids の条件でフィルタリング・集約する。
        $aggregated = [];
        $order = 0;
        foreach (readLines($file) as $line) {
            $fields = explode(',', rtrim($line, "\r\n"));
            if (count($fields) < 8 || $fields[0] !== $date || $fields[5] === '') {
                continue;
            }
            $count = (int) $fields[1];
            $route = $fields[2];
            $pid = $fields[3];
            $cid = $fields[4];
            $groupHtml = $fields[5];
            $linkHtml = $fields[6];
            $parentsHtml = $fields[7];

            if ($pageFilter['mode'] === 'list' && !in_array($pid, $pageFilter['ids'], true)) {
                continue;
            }
            if ($contentFilter['mode'] === 'list' && !in_array($cid, $contentFilter['ids'], true)) {
                continue;
            }

            if ($distinguishPage && $distinguishContent) {
                $key = "$route\0$pid\0$cid";
                $aggregated[$key] = [
                    'count' => $count,
                    'order' => $order++,
                    'group' => $groupHtml,
                    'link' => $linkHtml,
                    'parents' => $parentsHtml,
                    'priority' => 0,
                ];
            } elseif ($distinguishPage) {
                // contentids="" : 同一 pageid 内の全 contentid を合算する。
                $key = "$route\0$pid";
                $page = findRow($context->pages, 'pageid', $pid);
                $defaultCid = $page !== [] ? (defaultContentId($page) ?? '') : '';
                $priority = 1;
                if ($context->contentId !== '' && $cid === $context->contentId) {
                    $priority = 3;
                } elseif ($defaultCid !== '' && $cid === $defaultCid) {
                    $priority = 2;
                }
                // 合算行のリンクは contentid 省略（現在ページの contentid 引き継ぎ）にする。
                $mergedLink = preg_replace(
                    "~target='[^']*'~",
                    "target='$pid'",
                    $linkHtml,
                    1
                ) ?? $linkHtml;
                if (!isset($aggregated[$key])) {
                    $aggregated[$key] = [
                        'count' => $count,
                        'order' => $order++,
                        'group' => $groupHtml,
                        'link' => $mergedLink,
                        'parents' => $parentsHtml,
                        'priority' => $priority,
                    ];
                } else {
                    $aggregated[$key]['count'] += $count;
                    if ($priority > $aggregated[$key]['priority']) {
                        $aggregated[$key]['group'] = $groupHtml;
                        $aggregated[$key]['link'] = $mergedLink;
                        $aggregated[$key]['parents'] = $parentsHtml;
                        $aggregated[$key]['priority'] = $priority;
                    }
                }
            } elseif ($distinguishContent) {
                // pageids="" : 全 pageid を合算し、contentid 単位で集計する。
                $key = $cid;
                $label = escapeText($cid !== '' ? $cid : '-');
                if (!isset($aggregated[$key])) {
                    $aggregated[$key] = [
                        'count' => $count,
                        'order' => $order++,
                        'group' => $label,
                        'link' => $label,
                        'parents' => $label,
                        'priority' => 0,
                    ];
                } else {
                    $aggregated[$key]['count'] += $count;
                }
            } else {
                // pageids="" かつ contentids="" : 全体合算。
                $key = 'all';
                if (!isset($aggregated[$key])) {
                    $aggregated[$key] = [
                        'count' => $count,
                        'order' => $order++,
                        'group' => '-',
                        'link' => 'ALL',
                        'parents' => '-',
                        'priority' => 0,
                    ];
                } else {
                    $aggregated[$key]['count'] += $count;
                }
            }
        }

        $items = array_values($aggregated);
        usort($items, static function (array $a, array $b): int {
            if ($b['count'] !== $a['count']) {
                return $b['count'] <=> $a['count'];
            }
            return $a['order'] <=> $b['order'];
        });

        $buildReportTable = static function (int $limit, string $mode) use ($items, $options): string {
            if ($mode === 'hidden') {
                return '';
            }
            $r = '';
            if ((int) ($options['title'] ?? 0) === 1) {
                $labels = match ($mode) {
                    'content_only' => ['コンテンツ'],
                    'simple' => ['グループ', 'コンテンツ'],
                    'simple2' => ['グループ/コンテンツ'],
                    'detail' => ['ｱｸｾｽ', 'グループ', 'コンテンツ'],
                    default => [],
                };
                $r = '<TR><TH class="header" style="text-align:center;width:40px;">順位</TH>';
                foreach ($labels as $label) {
                    $r .= "<TH class=\"header\">$label</TH>";
                }
                $r .= "</TR>\n";
            }
            $idx = 0;
            foreach (array_slice($items, 0, $limit) as $item) {
                $background = 'background-color:' . ($idx % 2 === 0 ? '#FFFFFF' : '#EAEFFF');
                $rank = sprintf('<TH style="text-align:center;%s">%d.</TH>', $background, ++$idx);
                if ($mode === 'simple2') {
                    $r .= "<TR>$rank<TD style=\"$background\">{$item['group']}</TD></TR>\n"
                        . "<TR><TH style=\"$background\"></TH><TD style=\"$background\">{$item['link']}</TD></TR>\n";
                    continue;
                }
                $cells = match ($mode) {
                    'content_only' => [$item['link']],
                    'simple' => [$item['group'], $item['link']],
                    'detail' => [(string) $item['count'], $item['parents'], $item['link']],
                    default => [],
                };
                if ($cells) {
                    $r .= "<TR>$rank";
                    foreach ($cells as $value) {
                        $r .= "<TD style=\"$background\">$value</TD>";
                    }
                    $r .= "</TR>\n";
                }
            }
            return "<DIV class=\"access_report\">\n<TABLE>\n$r</TABLE>\n</DIV>\n";
        };

        $tabletTopRaw = $options['tablet_top'] ?? null;
        $mobileTopRaw = $options['mobile_top'] ?? null;
        $tabletView = strtolower(trim((string) ($options['tablet_view'] ?? '')));
        $mobileView = strtolower(trim((string) ($options['mobile_view'] ?? '')));
        $hasResponsive = ($tabletTopRaw !== null || $mobileTopRaw !== null || $tabletView !== '' || $mobileView !== '');
        $pcHtml = $buildReportTable($top, $view);

        if (!$hasResponsive) {
            return wrapWithDeviceVisibility($pcHtml, $options, 'div');
        }
        $wrapClasses = ['mgh-report-wrap'];
        $vis = responsiveVisibilityClasses($options);
        if ($vis !== '') {
            $wrapClasses[] = $vis;
        }
        $html = '<div class="mgh-report-pc">' . $pcHtml . '</div>';
        if ($tabletTopRaw !== null || $tabletView !== '') {
            $wrapClasses[] = 'mgh-report-has-tablet';
            $tt = $tabletTopRaw !== null ? max(1, (int) $tabletTopRaw) : $top;
            $tv = $tabletView !== '' ? $tabletView : $view;
            $html .= '<div class="mgh-report-tablet">' . $buildReportTable($tt, $tv) . '</div>';
        }
        if ($mobileTopRaw !== null || $mobileView !== '') {
            $wrapClasses[] = 'mgh-report-has-mobile';
            $mt = $mobileTopRaw !== null ? max(1, (int) $mobileTopRaw) : $top;
            $mv = $mobileView !== '' ? $mobileView : $view;
            $html .= '<div class="mgh-report-mobile">' . $buildReportTable($mt, $mv) . '</div>';
        }
        return '<div class="' . escapeAttribute(implode(' ', $wrapClasses)) . '">' . $html . '</div>';
    }, $text);
}
