<?php

declare(strict_types=1);

namespace MergeHtml\Core;

/**
 * 生成済みの行をメニュー用のテーブルと指定の CSS クラスで囲む。
 */
function menuTable(string $class, string $rows): string
{
    return "<DIV class=\"$class\">\n<TABLE class=\"menu\">\n$rows\n</TABLE>\n</DIV>\n";
}

/**
 * 表示名と遷移先からメニューの 1 行を作り、指定のクラスや属性を付ける。
 */
function menuCell(array $row, string $url, string $class = 'menu', string $style = '', string $id = ''): string
{
    $id = $id === '' ? '' : ' id="' . escapeAttribute($id) . '"';
    $style = $style === '' ? '' : " style=\"$style\"";
    $url = escapeAttribute(sanitizeNavigationUrl($url));
    $target = escapeAttribute($row['target'] ?? '_top');
    $caption = escapeText($row['caption'] ?? '');
    return "<TR><TD$id class=\"$class\"$style>\n<A href=\"$url\" target=\"$target\">$caption\n</TD></TR>\n";
}

/**
 * 既存の menu.js との互換性のため setMenuData の呼び出し形式を維持する。
 * 各引数を JSON で表し、表示名などに含まれる引用符や山括弧をエスケープする。
 */
function menuScript(array $values): string
{
    $args = array_map(static fn(mixed $value): string =>
    json_encode($value, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $values);
    return 'setMenuData(' . implode(',', $args) . ");\n";
}

/**
 * グループまたはコンテンツの option オブジェクトから真偽値フラグを読み取る。
 */
function optionFlag(array $row, string $key): bool
{
    return isset($row['option']) && is_array($row['option']) && ($row['option'][$key] ?? false) === true;
}

/**
 * 指定したグループ ID 配下の全子孫グループ ID を集合（連想配列）として返す。
 *
 * @return array<string, true>
 */
function descendantGroupIds(array $groups, string $baseGroupId): array
{
    $childrenByParent = [];
    foreach ($groups as $row) {
        $id = $row['groupid'] ?? '';
        $parent = $row['parent'] ?? '';
        if (!is_string($id) || $id === '' || !is_string($parent)) {
            continue;
        }
        $childrenByParent[$parent][] = $id;
    }
    $descendants = [];
    $queue = $childrenByParent[$baseGroupId] ?? [];
    while ($queue !== []) {
        $current = array_shift($queue);
        if (isset($descendants[$current])) {
            continue;
        }
        $descendants[$current] = true;
        foreach ($childrenByParent[$current] ?? [] as $child) {
            if (!isset($descendants[$child])) {
                $queue[] = $child;
            }
        }
    }
    return $descendants;
}

/**
 * 指定グループ（省略時はレベル 0）配下の直下グループを横並びにし、ドロップダウン用の JavaScript データも生成する。
 */
function menuBar(MergeContext $context, ?string $groupId = null, int &$dataOffset = 0, int $barIndex = 0): string
{
    $baseGroupId = trim((string) ($groupId ?? ''));
    $allowedIds = null;
    if ($baseGroupId === '') {
        $targetLevel = 1;
        $top = $context->route[1]['groupid'] ?? '';
    } else {
        $baseGroup = findRow($context->groups, 'groupid', $baseGroupId);
        if ($baseGroup === []) {
            return '';
        }
        $targetLevel = (int) $baseGroup['level'] + 1;
        $allowedIds = descendantGroupIds($context->groups, $baseGroupId);
        $top = '';
        foreach ($context->route as $routeIdx => $routeRow) {
            if (($routeRow['groupid'] ?? '') === $baseGroupId) {
                $top = (string) ($context->route[$routeIdx + 1]['groupid'] ?? '');
                break;
            }
        }
    }

    $idPrefix = $barIndex === 0 ? '' : "b{$barIndex}_";
    $hiddenId = $barIndex === 0 ? 'menubar_group_id' : "menubar_group_id_{$barIndex}";
    $menuBoxId = $barIndex === 0 ? 'menu_item' : "menu_item_box_{$barIndex}";
    $boxHandler = $barIndex === 0 ? 'menuBoxMouseOver()' : "menuBoxMouseOver(event, $barIndex)";

    $cells = $scripts = '';
    $index = $dataOffset;
    foreach ($context->groups as $row) {
        $id = $row['groupid'];
        if ($allowedIds !== null && !isset($allowedIds[$id])) {
            continue;
        }
        $level = (int) $row['level'];
        $menuDropdown = optionFlag($row, 'menuDropdown');
        $menuBarPages = optionFlag($row, 'menuBarPages');
        $groupMenuPages = optionFlag($row, 'groupMenuPages');
        // 既存テンプレートの menu.js インターフェースへ渡すビット値を合成する。
        $menuJsOption = ($menuDropdown ? 1 : 0) | ($menuBarPages ? 2 : 0) | ($groupMenuPages ? 4 : 0);
        $caption = escapeText($row['caption'] ?? '');
        $width = (int) ($row['width'] ?? 0);
        $class = $id === $top ? 'menu_select' : 'menu';
        $cellId = escapeAttribute($idPrefix . $id);
        $isTopButton = $baseGroupId === ''
            ? $level === 1
            : ($level === $targetLevel && ($row['parent'] ?? '') === $baseGroupId);
        if ($isTopButton) {
            $handlers = $barIndex === 0
                ? "onMouseOver=\"menuMouseOver($index)\" onMouseOut=\"menuMouseOut($index)\" onClick=\"menuClick($index)\""
                : "onMouseOver=\"menuMouseOver($index, event, $barIndex)\" onMouseOut=\"menuMouseOut($index, event, $barIndex)\" onClick=\"menuClick($index, $barIndex)\"";
            // ドロップダウンを表示するグループには、ラベルと矢印のセルを用意する。
            if ($menuDropdown) {
                $docRoot = rtrim((string) ($context->config['docRoot'] ?? ''), '/');
                $hasCustomDownImg = $docRoot !== '' && is_file($docRoot . '/template/menu/image/menu_down.png');
                $cells .= "<TD class=\"$class\" id=\"{$cellId}_1\" $handlers style=\"width:{$width}px;\">$caption</TD>\n";
                if ($hasCustomDownImg) {
                    $image = escapeAttribute($context->resourceUrl('template/menu/image/menu_down.png'));
                    $cells .= "<TD class=\"$class\" id=\"{$cellId}_2\" $handlers style=\"border-right-width:1px;width:17px;\"><IMG src=\"$image\"></TD>\n";
                } else {
                    $cells .= "<TD class=\"$class\" id=\"{$cellId}_2\" $handlers style=\"border-right-width:1px;width:17px;\"></TD>\n";
                }
            } else {
                $cells .= "<TD class=\"$class\" id=\"{$cellId}_3\" $handlers style=\"border-right-width:1px;width:{$width}px;\">$caption</TD>\n";
            }
        }
        $url = sanitizeNavigationUrl($context->expandContentUrls($row['url'] ?? ''));
        $scripts .= menuScript([$level, $row['parent'] ?? '', $id, $caption, $menuJsOption, $width, $url, $row['target'] ?? '']);
        ++$index;
        // コンテンツ表示の指定があるグループは、表示対象ページもメニューデータに追加する。
        if ($menuBarPages) {
            foreach (groupContents($context, $id, true) as $content) {
                $scripts .= menuScript([
                    $level + 1,
                    $id,
                    '',
                    ' ' . escapeText($content['caption'] ?? ''),
                    0,
                    $content['width'] ?? 200,
                    $context->pageUrl($content['pageid'], null, true),
                    '_self'
                ]);
                ++$index;
            }
        }
    }
    $dataOffset = $index;
    $menuJsUrl = escapeAttribute($context->assetUrl('mghmenu.js'));
    $scriptInclude = $barIndex === 0 ? "<SCRIPT type=\"text/javascript\" src=\"$menuJsUrl\"></SCRIPT>\n" : '';
    $barScope = $barIndex === 0 ? '' : "setMenuBar($barIndex);\n";
    return '<DIV class="menu_bar"><INPUT id="' . $hiddenId . '" type="hidden" value="' . escapeAttribute($top) . '">'
        . '<TABLE class="menu"><TR><TH class="menu"></TH>' . $cells . '<TD></TD></TR></TABLE>'
        . "<DIV onMouseOut=\"$boxHandler\" id=\"$menuBoxId\" class=\"memu_item\"></DIV></DIV>\n"
        . $scriptInclude . "<SCRIPT type=\"text/javascript\">\n{$barScope}{$scripts}</SCRIPT>\n";
}

/**
 * 所属グループでページを選び、現在の明示 contentid（存在しなければ既定）で解決した一覧を返す。
 * メニュー用の一覧では option.hideInMenu が true のページを除く。
 */
function groupContents(MergeContext $context, ?string $id, bool $visible = false): array
{
    $rows = [];
    foreach ($context->pages as $page) {
        if (!isset($page['pageid'], $page['groupid']) || $page['pageid'] === '' || $page['groupid'] !== $id) {
            continue;
        }
        $resolved = resolvePageContent($page, null, $context->explicitContentId);
        if ($resolved === []) {
            continue;
        }
        if ($visible && optionFlag($resolved, 'hideInMenu')) {
            continue;
        }
        $rows[] = $resolved;
    }
    return $rows;
}

/**
 * 同じグループの表示対象コンテンツを並べ、現在のページを強調する。
 */
function contentMenu(MergeContext $context): string
{
    $rows = '';
    foreach (groupContents($context, $context->content['groupid'] ?? null, true) as $row) {
        $class = $row['pageid'] === $context->pageId ? 'menu_select' : 'menu';
        $rows .= menuCell($row, $context->pageUrl($row['pageid'], null, true), $class);
    }
    return menuTable('ct_menu', $rows);
}

/**
 * グループの親子経路と現在のページ名をパンくずの HTML にする。
 */
function routeMenu(MergeContext $context): string
{
    $rows = '';
    foreach ($context->route as $row) {
        $caption = escapeText($row['caption'] ?? '');
        if (!empty($row['url'])) {
            $safeUrl = sanitizeNavigationUrl($context->expandContentUrls($row['url']));
            if ($safeUrl !== '') {
                $caption = '<A href="' . escapeAttribute($safeUrl) . '" target="_top">' . $caption . '</A>';
            }
        }
        $rows .= "<TD class=\"menu\">$caption</TD>\n<TH class=\"menu\">&nbsp;</TH>\n";
    }
    $caption = escapeText($context->content['caption'] ?? '');
    return menuTable('rt_menu', "<TR>$rows<TD class=\"menu\">$caption</TD><TD></TD></TR>");
}

/**
 * 現在の経路上の $level を起点に、対象グループの行を組み立てる。
 * $expand が open の場合はその枝を展開する。コンテンツを含めるかは
 * グループとコンテンツの表示フラグに従う。
 */
function groupMenu(MergeContext $context, int $level, string $expand): string
{
    if (!isset($context->route[$level])) {
        return '';
    }
    // 現在の経路上のグループと同じ親を持つグループから表示範囲を決める。
    $parent = $context->route[$level]['parent'] ?? null;
    $active = false;
    $selected = [];
    foreach ($context->groups as $row) {
        $rowLevel = (int) $row['level'];
        if ($rowLevel === $level && ($row['parent'] ?? null) === $parent) {
            $active = true;
        } elseif ($active && $rowLevel <= $level) {
            break;
        }
        if ($active) {
            $selected[] = $row;
        }
    }
    $route = array_fill_keys(array_column($context->route, 'groupid'), true);
    $rows = '';
    foreach ($selected as $index => $row) {
        $id = $row['groupid'];
        $groupMenuPages = optionFlag($row, 'groupMenuPages');
        $open = strtolower(trim($expand)) === 'open' || isset($route[$id]);
        if (!$open && (int) $row['level'] !== $level && !isset($route[$row['parent'] ?? ''])) {
            continue;
        }
        $class = $open && ($id === ($selected[$index + 1]['parent'] ?? null) || $groupMenuPages)
            ? 'menu_open' : 'menu_close';
        if ($id === ($context->content['groupid'] ?? null)) {
            $class .= '_select';
        }
        $offset = ((int) $row['level'] - $level) * 5;
        $style = sprintf('background-position:%dpx;padding-left:%dpx', $offset, $offset + 15);
        $rows .= menuCell($row, $context->expandContentUrls($row['url'] ?? ''), $class, $style);
        if ($open && $groupMenuPages) {
            $style = sprintf('background-position:%dpx;padding-left:%dpx', $offset + 5, $offset + 20);
            foreach (groupContents($context, $id, true) as $content) {
                $pageId = $content['pageid'];
                $class = $pageId === $context->pageId ? 'menu_select' : 'menu';
                $rows .= menuCell($content, $context->pageUrl($pageId, null, true), $class, $style, $pageId);
            }
        }
    }
    return $rows;
}

/**
 * 現在のグループ内の配列順を使い、前後のページへのリンクを生成する。
 */
function pageMenu(MergeContext $context): string
{
    $pages = groupContents($context, $context->group['groupid'] ?? null);
    $index = array_search($context->pageId, array_column($pages, 'pageid'), true);
    // 隣接ページのリンク、または空欄を指定の配置で 1 セルにする。
    $link = static function (?array $row, string $align) use ($context): string {
        $label = '&nbsp';
        if ($row !== null) {
            $url = escapeAttribute($context->pageUrl($row['pageid'], null, true));
            $caption = escapeText($row['caption'] ?? '');
            $label = "<A href=\"$url\" target=\"_top\">$caption</A>";
        }
        return "<TD style=\"text-align:$align;\">$label</TD>";
    };
    $previous = $index === false ? null : ($pages[$index - 1] ?? null);
    $following = $index === false ? null : ($pages[$index + 1] ?? null);
    $caption = escapeText($context->content['caption'] ?? '');
    return menuTable('pg_menu', '<TR>' . $link($previous, 'right') . '<TD class="prev">&nbsp;</TD>'
        . "<TD style=\"text-align:center;\">$caption</TD><TD class=\"next\">&nbsp;</TD>"
        . $link($following, 'left') . '</TR>');
}

/**
 * レスポンシブ用の MENU ラッパーとクラス名を構築する。
 * 属性が指定されていない場合は元の HTML をそのまま返す（完全後方互換）。
 */
function wrapMenuResponsive(MergeContext $context, string $menuType, string $html, array $options, bool &$needsMenuJs): string
{
    if ($html === '') {
        return '';
    }
    $mobileMode = strtolower(trim((string) ($options['mobile_mode'] ?? '')));
    $tabletMode = strtolower(trim((string) ($options['tablet_mode'] ?? '')));
    $visClasses = responsiveVisibilityClasses($options);

    if ($mobileMode === '' && $tabletMode === '' && $visClasses === '') {
        return $html;
    }

    $classes = ['mgh-menu-wrap', 'mgh-menu-' . $menuType];
    if ($visClasses !== '') {
        $classes[] = $visClasses;
    }
    if ($mobileMode !== '') {
        $classes[] = "mgh-menu-{$menuType}-mobile-{$mobileMode}";
    }
    if ($tabletMode !== '') {
        $classes[] = "mgh-menu-{$menuType}-tablet-{$tabletMode}";
    }

    $isExpander = ($menuType === 'group' || $menuType === 'content')
        && ($mobileMode === 'expander' || $tabletMode === 'expander');
    if ($isExpander) {
        $expDefault = strtolower(trim((string) ($options['expander_default'] ?? 'closed')));
        $expOpen = ($expDefault === 'open');
        $expLabel = trim((string) ($options['expander_label'] ?? 'Menu'));
        if ($expLabel === '') {
            $expLabel = 'Menu';
        }
        $toggleGroups = (string) ($options['toggle_groups'] ?? '1') !== '0';
        if ($expOpen) {
            $classes[] = 'mgh-is-open';
        }
        $needsMenuJs = true;
        $ariaExpanded = $expOpen ? 'true' : 'false';
        $dataToggleGroups = $toggleGroups ? '1' : '0';
        $btn = '<button type="button" class="mgh-expander-btn" data-mgh-expander-toggle="1" aria-expanded="' . $ariaExpanded . '">'
            . '<span class="mgh-expander-label">' . escapeText($expLabel) . '</span>'
            . '<span class="mgh-expander-icon" aria-hidden="true"></span>'
            . '</button>';
        return '<div class="' . escapeAttribute(implode(' ', $classes)) . '" data-mgh-toggle-groups="' . $dataToggleGroups . '">'
            . $btn
            . '<div class="mgh-expander-body">' . $html . '</div>'
            . '</div>' . "\n";
    }

    return '<div class="' . escapeAttribute(implode(' ', $classes)) . '">' . $html . '</div>' . "\n";
}

/**
 * メニューバーのハンバーガーモード用：バー左側に残す先頭グループ（トップ）リンクを構築する。
 */
function buildHamburgerTopLink(MergeContext $context, ?string $groupId = null): string
{
    $baseGroupId = trim((string) ($groupId ?? ''));
    if ($baseGroupId === '') {
        $targetLevel = 1;
        $allowedIds = null;
    } else {
        $baseGroup = findRow($context->groups, 'groupid', $baseGroupId);
        if ($baseGroup === []) {
            return '';
        }
        $targetLevel = (int) $baseGroup['level'] + 1;
        $allowedIds = descendantGroupIds($context->groups, $baseGroupId);
    }

    foreach ($context->groups as $row) {
        $id = (string) ($row['groupid'] ?? '');
        if ($id === '' || ($allowedIds !== null && !isset($allowedIds[$id]))) {
            continue;
        }
        if ((int) ($row['level'] ?? 0) !== $targetLevel) {
            continue;
        }
        $caption = escapeText($row['caption'] ?? '');
        $url = sanitizeNavigationUrl($context->expandContentUrls($row['url'] ?? ''));
        $target = escapeAttribute($row['target'] ?? '_top');
        $isSelected = (($context->route[$targetLevel]['groupid'] ?? '') === $id);
        $linkClass = $isSelected ? 'mgh-hb-top-link mgh-hb-top-select' : 'mgh-hb-top-link';
        if ($url !== '') {
            return '<a class="' . $linkClass . '" href="' . escapeAttribute($url) . '" target="' . $target . '">' . $caption . '</a>';
        }
        return '<span class="' . $linkClass . '">' . $caption . '</span>';
    }
    return '';
}

/**
 * メニューバーのハンバーガーモード用モバイル/タブレット縦並びメニューを構築する。
 */
function buildHamburgerMenuList(MergeContext $context, ?string $groupId = null): string
{
    $baseGroupId = trim((string) ($groupId ?? ''));
    if ($baseGroupId === '') {
        $targetLevel = 1;
        $allowedIds = null;
    } else {
        $baseGroup = findRow($context->groups, 'groupid', $baseGroupId);
        if ($baseGroup === []) {
            return '';
        }
        $targetLevel = (int) $baseGroup['level'] + 1;
        $allowedIds = descendantGroupIds($context->groups, $baseGroupId);
    }

    $items = '';
    foreach ($context->groups as $row) {
        $id = (string) ($row['groupid'] ?? '');
        if ($id === '' || ($allowedIds !== null && !isset($allowedIds[$id]))) {
            continue;
        }
        $level = (int) ($row['level'] ?? 0);
        if ($level < $targetLevel) {
            continue;
        }
        $indent = max(0, ($level - $targetLevel) * 14);
        $caption = escapeText($row['caption'] ?? '');
        $url = sanitizeNavigationUrl($context->expandContentUrls($row['url'] ?? ''));
        $target = escapeAttribute($row['target'] ?? '_top');
        $link = $url !== ''
            ? '<a href="' . escapeAttribute($url) . '" target="' . $target . '">' . $caption . '</a>'
            : '<span>' . $caption . '</span>';
        $items .= '<li class="mgh-hb-group" style="padding-left:' . $indent . 'px">' . $link . '</li>' . "\n";
        if (optionFlag($row, 'menuBarPages')) {
            foreach (groupContents($context, $id, true) as $content) {
                $pUrl = escapeAttribute($context->pageUrl($content['pageid'], null, true));
                $pCap = escapeText($content['caption'] ?? '');
                $pIndent = $indent + 14;
                $items .= '<li class="mgh-hb-page" style="padding-left:' . $pIndent . 'px"><a href="' . $pUrl . '" target="_self">' . $pCap . '</a></li>' . "\n";
            }
        }
    }
    return $items === '' ? '' : '<ul class="mgh-hamburger-list">' . "\n" . $items . '</ul>';
}

/**
 * HTML 内の <!-- mgh:MENU type="bar|content|route|group|page" ... --> タグを対応するナビゲーションの HTML に置き換える。
 */
function renderMenus(MergeContext $context, string $text): string
{
    if (!preg_match('~<!--\s*mgh:MENU\b~i', $text)) {
        return $text;
    }
    $cache = [];
    $barCount = 0;
    $barDataOffset = 0;
    $expanded = false;
    $needsMenuJs = false;
    $text = preg_replace_callback('~<!--\s*mgh:MENU\b(.*?)-->~i', static function (array $match) use ($context, &$cache, &$barCount, &$barDataOffset, &$expanded, &$needsMenuJs): string {
        $options = tagOptions($match[1]);
        $type = strtolower(trim((string) ($options['type'] ?? '')));
        $result = match ($type) {
            'bar' => (static function () use ($context, $options, &$barCount, &$barDataOffset, &$needsMenuJs): string {
                $groupId = isset($options['groupid']) ? (string) $options['groupid'] : null;
                $html = menuBar($context, $groupId, $barDataOffset, $barCount);
                if ($html === '') {
                    return '';
                }
                ++$barCount;
                $mobileMode = strtolower(trim((string) ($options['mobile_mode'] ?? '')));
                $tabletMode = strtolower(trim((string) ($options['tablet_mode'] ?? '')));
                $visClasses = responsiveVisibilityClasses($options);
                if ($mobileMode === '' && $tabletMode === '' && $visClasses === '') {
                    return $html;
                }
                $classes = ['mgh-menu-wrap', 'mgh-menu-bar'];
                if ($visClasses !== '') {
                    $classes[] = $visClasses;
                }
                if ($mobileMode !== '') {
                    $classes[] = "mgh-menu-bar-mobile-{$mobileMode}";
                }
                if ($tabletMode !== '') {
                    $classes[] = "mgh-menu-bar-tablet-{$tabletMode}";
                }
                if ($mobileMode === 'hamburger' || $tabletMode === 'hamburger') {
                    $hbLabel = trim((string) ($options['hamburger_label'] ?? 'Menu'));
                    if ($hbLabel === '') {
                        $hbLabel = 'Menu';
                    }
                    $hbPos = strtolower(trim((string) ($options['hamburger_pos'] ?? 'right'))) === 'left' ? 'left' : 'right';
                    $hbOpen = strtolower(trim((string) ($options['hamburger_open'] ?? 'closed'))) === 'open';
                    $classes[] = 'mgh-hb-pos-' . $hbPos;
                    if ($hbOpen) {
                        $classes[] = 'mgh-is-open';
                    }
                    $needsMenuJs = true;
                    $ariaExp = $hbOpen ? 'true' : 'false';
                    $hbTopLink = buildHamburgerTopLink($context, $groupId);
                    $hbTitle = trim((string) ($options['hamburger_title'] ?? ''));
                    $hbTitleHtml = $hbTitle !== ''
                        ? '<span class="mgh-hb-bar-title">' . escapeText($hbTitle) . '</span>'
                        : '';
                    $hbBtn = '<button type="button" class="mgh-hamburger-btn" data-mgh-hamburger-toggle="1" aria-expanded="' . $ariaExp . '" aria-label="' . escapeAttribute($hbLabel) . '">'
                        . '<span class="mgh-hamburger-icon" aria-hidden="true"><span></span><span></span><span></span></span>'
                        . '</button>';
                    $hbBar = '<div class="mgh-hamburger-bar">' . $hbTopLink . $hbTitleHtml . $hbBtn . '</div>';
                    $hbList = buildHamburgerMenuList($context, $groupId);
                    $hbPanel = '<div class="mgh-hamburger-panel" role="dialog" aria-modal="true" aria-label="' . escapeAttribute($hbLabel) . '">'
                        . '<div class="mgh-hamburger-backdrop" data-mgh-hamburger-close="1"></div>'
                        . '<div class="mgh-hamburger-dialog">'
                        . '<div class="mgh-hamburger-dialog-header">'
                        . '<span class="mgh-hamburger-dialog-title">' . escapeText($hbLabel) . '</span>'
                        . '<button type="button" class="mgh-hamburger-close" data-mgh-hamburger-close="1" aria-label="Close">&times;</button>'
                        . '</div>'
                        . '<div class="mgh-hamburger-dialog-body">' . $hbList . '</div>'
                        . '</div>'
                        . '</div>';
                    return '<div class="' . escapeAttribute(implode(' ', $classes)) . '">'
                        . $hbBar
                        . '<div class="mgh-menu-bar-body">' . $html . $hbPanel . '</div>'
                        . '</div>' . "\n";
                }
                return '<div class="' . escapeAttribute(implode(' ', $classes)) . '">' . $html . '</div>' . "\n";
            })(),
            'content' => wrapMenuResponsive($context, 'content', $cache['content'] ??= contentMenu($context), $options, $needsMenuJs),
            'route' => wrapMenuResponsive($context, 'route', $cache['route'] ??= routeMenu($context), $options, $needsMenuJs),
            'page' => wrapMenuResponsive($context, 'page', $cache['page'] ??= pageMenu($context), $options, $needsMenuJs),
            'group' => wrapMenuResponsive($context, 'group', menuTable('gr_menu', groupMenu($context, max(1, (int) ($options['level'] ?? 1)), (string) ($options['expand'] ?? ''))), $options, $needsMenuJs),
            default => null,
        };
        if ($result === null) {
            return $match[0];
        }
        $expanded = true;
        return $result;
    }, $text) ?? $text;
    if ($expanded) {
        $text = injectCoreStylesheet($text, $context->assetUrl('mghmenu.css'), '~<link\b[^>]*href\s*=\s*["\'][^"\']*menu\.css(?:\?[^"\']*)?["\']~i');
        if ($needsMenuJs && !str_contains($text, 'mghmenu.js')) {
            $jsTag = '<script type="text/javascript" src="' . escapeAttribute($context->assetUrl('mghmenu.js')) . '" defer></script>';
            if (preg_match('~</body>~i', $text)) {
                $text = preg_replace('~</body>~i', "  $jsTag\n</body>", $text, 1) ?? $text;
            } else {
                $text .= "\n" . $jsTag;
            }
        }
    }
    return $text;
}
