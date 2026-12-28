<?php

declare(strict_types=1);

namespace MergeHtml\Core;

/**
 * バナー範囲のマーカーと <BR> の区切りから、表示用 HTML のリストを取得する。
 * 一覧の終了マーカーで読み取りを打ち切る。空の項目は除き、項目内のコメントと改行を取り除く。
 *
 * @return list<string>
 */
function readBanners(string $filename): array
{
    $banners = [];
    $banner = '';
    foreach (readLines($filename) as $line) {
        if (preg_match('~<!--\s*mgh-st:BANNER\s*-->~i', $line)) {
            $banners = [];
            $banner = '';
        } elseif (preg_match('~<!--\s*mgh-ed:BANNER\s*-->~i', $line)) {
            if ($banner !== '') {
                $banners[] = $banner;
            }
            break;
        } elseif (stripos($line, '<BR>') !== false) {
            if ($banner !== '') {
                $banners[] = $banner;
            }
            $banner = '';
        } else {
            $part = trim(preg_replace('~<!--.*?-->~', '', $line) ?? '');
            if ($part !== '') {
                $banner = $banner === '' ? $part : $banner . ' ' . $part;
            }
        }
    }
    return $banners;
}

/**
 * 状態ファイルから、バナー一覧のパスと次回インデックスの連想配列を読み込む。
 * 最後のカンマを区切りに使うため、バナー一覧のパスに含まれるカンマは保持する。
 *
 * @return array<string, int>
 */
function loadBannerPositions(string $filename): array
{
    $positions = [];
    foreach (readLines($filename) as $line) {
        $line = preg_replace('~^#~', '', trim($line));
        $separator = strrpos($line, ',');
        if ($separator !== false) {
            $positions[substr($line, 0, $separator)] = (int) substr($line, $separator + 1);
        }
    }
    return $positions;
}

/**
 * タグのファイル指定と count・type に従い、バナーを HTML に置き換える。
 * 一覧の末尾から先頭に戻って繰り返し、一覧ごとに次回の表示位置を保持する。
 *
 * @param array<string, int> $positions 一覧のパスに対応する次のインデックス。
 */
function replaceBanners(MergeContext $context, string $text, array &$positions): string
{
    return preg_replace_callback('~<!--\s*mgh:BANNER\b(.*?)-->~i', static function (array $match) use ($context, &$positions): string {
        $options = tagOptions($match[1]);
        if (isset($options['pageid']) && $options['pageid'] !== $context->pageId) {
            return '';
        }
        if (isset($options['contentid']) && $options['contentid'] !== $context->contentId) {
            return '';
        }
        $bannerType = strtolower(trim((string) ($options['type'] ?? 'rotation')));
        if ($bannerType !== '' && $bannerType !== 'rotation') {
            return $match[0];
        }
        $source = $options['src'] ?? ($options['file'] ?? '');
        if ($source === '') {
            return $match[0];
        }
        $path = $context->contentPath($source);
        if ($path === null || !is_file($path)) {
            return CONTENT_NOT_FOUND;
        }
        $count = max(1, (int) ($options['count'] ?? 1));
        $view = strtolower(trim((string) ($options['view'] ?? '')));
        $tabletCountRaw = $options['tablet_count'] ?? null;
        $mobileCountRaw = $options['mobile_count'] ?? null;
        $tabletView = strtolower(trim((string) ($options['tablet_view'] ?? '')));
        $mobileView = strtolower(trim((string) ($options['mobile_view'] ?? '')));
        $hasResponsive = ($tabletCountRaw !== null || $mobileCountRaw !== null || $tabletView !== '' || $mobileView !== '');

        $banners = readBanners($path);
        if (!$banners) {
            return wrapWithDeviceVisibility($view === 'list' ? '<ul></ul>' : '', $options, 'div');
        }
        $formatBanners = static function (array $items, string $v): string {
            return match ($v) {
                'hidden' => '',
                'stack' => '<div class="mgh-banner-stack">' . implode('', array_map(static fn(string $b): string => "<div class=\"mgh-banner-item\">$b</div>", $items)) . '</div>',
                'list' => '<ul><li>' . implode('<li>', $items) . '</ul>',
                'table' => implode(array_map(static fn(string $b): string => "<TR><TD>$b</TD></TR>\n", $items)),
                default => implode("<BR>\n", $items),
            };
        };

        $startIdx = max(0, $positions[$path] ?? 0);
        $pickItems = static function (int $n) use ($banners, $startIdx, $context, $source, &$positions, $path): array {
            $idx = $startIdx;
            $out = [];
            for ($item = 0; $item < $n; ++$item) {
                if ($idx >= count($banners)) {
                    $idx = 0;
                }
                $out[] = $context->convertSourcePaths($banners[$idx++], $source);
            }
            $positions[$path] = $idx;
            return $out;
        };

        $pcItems = $pickItems($count);
        $pcHtml = $formatBanners($pcItems, $view);

        if (!$hasResponsive) {
            return wrapWithDeviceVisibility($pcHtml, $options, 'div');
        }

        $classes = ['mgh-banner-wrap'];
        $vis = responsiveVisibilityClasses($options);
        if ($vis !== '') {
            $classes[] = $vis;
        }
        $html = '<div class="mgh-banner-pc">' . $pcHtml . '</div>';
        if ($tabletCountRaw !== null || $tabletView !== '') {
            $classes[] = 'mgh-banner-has-tablet';
            $tc = $tabletCountRaw !== null ? max(1, (int) $tabletCountRaw) : $count;
            $tv = $tabletView !== '' ? $tabletView : $view;
            $tItems = $tc === $count ? $pcItems : array_slice($pickItems(max($tc, $count)), 0, $tc);
            $html .= '<div class="mgh-banner-tablet">' . $formatBanners($tItems, $tv) . '</div>';
        }
        if ($mobileCountRaw !== null || $mobileView !== '') {
            $classes[] = 'mgh-banner-has-mobile';
            $mc = $mobileCountRaw !== null ? max(1, (int) $mobileCountRaw) : $count;
            $mv = $mobileView !== '' ? $mobileView : $view;
            $mItems = $mc === $count ? $pcItems : array_slice($pickItems(max($mc, $count)), 0, $mc);
            $html .= '<div class="mgh-banner-mobile">' . $formatBanners($mItems, $mv) . '</div>';
        }
        return '<div class="' . escapeAttribute(implode(' ', $classes)) . '">' . $html . '</div>';
    }, $text) ?? $text;
}

/**
 * バナータグを表示用 HTML に置き換え、状態更新時は一覧ごとの次回位置を保存する。
 * 位置の読み込み、選択、書き戻しを同じロック内で行い、他の処理による更新の取りこぼしを防ぐ。
 *
 * 読み取り専用の場合やロックが取得できない場合は、その呼び出しでは
 * 初期位置から表示し、位置の保存を見送る。
 */
function renderBanners(MergeContext $context, string $text): string
{
    if (!preg_match('~<!--\s*mgh:BANNER\b~i', $text)) {
        return $text;
    }
    if ($context->writeState) {
        $file = (string) ($context->config['bannerCounterFile'] ?? '');
        if ($file !== '') {
            $updated = withLock($context->config, 'bannercounter', static function () use ($context, $text, $file): string {
                $positions = loadBannerPositions($file);
                $text = replaceBanners($context, $text, $positions);
                // 一覧ごとのパスと次回インデックスを 1 件 1 行の形式で保存する。
                $output = '';
                foreach ($positions as $path => $index) {
                    $output .= "#$path,$index\n";
                }
                writeText($file, $output);
                return $text;
            });
            if ($updated !== null) {
                return $updated;
            }
        }
    }
    return replaceBanners($context, $text, $context->bannerPositions);
}
