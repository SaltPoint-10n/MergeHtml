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
        $banners = readBanners($path);
        if (!$banners) {
            return $view === 'list' ? '<ul></ul>' : '';
        }
        $index = max(0, $positions[$path] ?? 0);
        $output = [];
        for ($item = 0; $item < $count; ++$item) {
            if ($index >= count($banners)) {
                $index = 0;
            }
            $output[] = $context->convertSourcePaths($banners[$index++], $source);
        }
        $positions[$path] = $index;
        return match ($view) {
            'list' => '<ul><li>' . implode('<li>', $output) . '</ul>',
            'table' => implode(array_map(static fn(string $banner): string => "<TR><TD>$banner</TD></TR>\n", $output)),
            default => implode("<BR>\n", $output),
        };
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
