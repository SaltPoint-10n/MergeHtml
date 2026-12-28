<?php

declare(strict_types=1);

namespace MergeHtml\Core;

/**
 * HTML 内の <!-- mgh:SELECTOR ... --> タグをドロップダウンまたはボタン群へ展開する。
 *
 * 属性:
 * - selectkey: "pageid" | "contentid"（必須）
 * - selectkeys: "key1:名称1,key2:名称2,..."（必須）
 * - type: "dropdown"（既定） | "button"
 * - class: 任意の追加 CSS クラス
 */
function renderSelectorTags(MergeContext $context, string $text): string
{
    if (!preg_match('~<!--\s*mgh:SELECTOR\b~i', $text)) {
        return $text;
    }

    $expanded = false;
    $hasDropdown = false;

    $text = preg_replace_callback('~<!--\s*mgh:SELECTOR\b(.*?)-->~i', static function (array $match) use ($context, &$expanded, &$hasDropdown): string {
        $options = tagOptions($match[1]);
        $selectKey = strtolower(trim((string) ($options['selectkey'] ?? '')));
        if ($selectKey !== 'pageid' && $selectKey !== 'contentid') {
            return $match[0];
        }

        $items = parseFormSelectOptions((string) ($options['selectkeys'] ?? ''));
        if ($items === []) {
            return $match[0];
        }

        $type = strtolower(trim((string) ($options['type'] ?? 'dropdown')));
        if ($type !== 'button' && $type !== 'dropdown') {
            $type = 'dropdown';
        }

        $extraClass = trim((string) ($options['class'] ?? ''));
        $currentValue = $selectKey === 'pageid' ? $context->pageId : $context->contentId;

        $resolvedItems = [];
        $hasMatch = false;
        foreach ($items as $item) {
            $key = $item['value'];
            $label = $item['label'];
            $isActive = ($currentValue !== '' && $key === $currentValue);
            if ($isActive) {
                $hasMatch = true;
            }
            if ($selectKey === 'contentid') {
                $targetUrl = $context->pageId !== ''
                    ? $context->pageUrl($context->pageId, $key, false)
                    : '#';
            } else {
                $targetUrl = $context->pageUrl($key, null, true);
            }
            $resolvedItems[] = [
                'key' => $key,
                'label' => $label,
                'url' => $targetUrl,
                'active' => $isActive,
            ];
        }

        $expanded = true;

        $renderVariant = static function (string $variantType) use ($selectKey, $extraClass, $resolvedItems, $hasMatch, &$hasDropdown): string {
            if ($variantType === 'hidden') {
                return '';
            }
            if ($variantType === 'button') {
                $wrapperClass = escapeAttribute(trim("mgh-selector mgh-selector-buttons $extraClass"));
                $buttons = '';
                foreach ($resolvedItems as $item) {
                    $btnClass = $item['active'] ? 'mgh-selector-btn mgh-selector-active' : 'mgh-selector-btn';
                    $aria = $item['active'] ? ' aria-current="page"' : '';
                    $href = escapeAttribute($item['url']);
                    $label = escapeText($item['label']);
                    $buttons .= "<a class=\"$btnClass\" href=\"$href\"$aria>$label</a>";
                }
                return "<div class=\"$wrapperClass\" role=\"group\" data-mgh-selectkey=\"$selectKey\">$buttons</div>";
            }
            $hasDropdown = true;
            $wrapperClass = escapeAttribute(trim("mgh-selector mgh-selector-dropdown $extraClass"));
            $optionsHtml = '';
            if (!$hasMatch) {
                $optionsHtml .= '<option value="" selected></option>';
            }
            foreach ($resolvedItems as $item) {
                $val = escapeAttribute($item['url']);
                $label = escapeText($item['label']);
                $sel = $item['active'] ? ' selected' : '';
                $optionsHtml .= "<option value=\"$val\"$sel>$label</option>";
            }
            return "<div class=\"$wrapperClass\" data-mgh-selectkey=\"$selectKey\">"
                . "<select class=\"mgh-selector-select\" data-mgh-selector=\"1\">$optionsHtml</select>"
                . '</div>';
        };

        $tabletType = strtolower(trim((string) ($options['tablet_type'] ?? '')));
        $mobileType = strtolower(trim((string) ($options['mobile_type'] ?? '')));
        $pcHtml = $renderVariant($type);

        if ($tabletType === '' && $mobileType === '') {
            return wrapWithDeviceVisibility($pcHtml, $options, 'div');
        }

        $wrapClasses = ['mgh-selector-wrap'];
        $vis = responsiveVisibilityClasses($options);
        if ($vis !== '') {
            $wrapClasses[] = $vis;
        }
        $html = '<div class="mgh-selector-pc">' . $pcHtml . '</div>';
        if ($tabletType !== '' && in_array($tabletType, ['dropdown', 'button', 'hidden'], true)) {
            $wrapClasses[] = 'mgh-selector-has-tablet';
            $html .= '<div class="mgh-selector-tablet">' . $renderVariant($tabletType) . '</div>';
        }
        if ($mobileType !== '' && in_array($mobileType, ['dropdown', 'button', 'hidden'], true)) {
            $wrapClasses[] = 'mgh-selector-has-mobile';
            $html .= '<div class="mgh-selector-mobile">' . $renderVariant($mobileType) . '</div>';
        }
        return '<div class="' . escapeAttribute(implode(' ', $wrapClasses)) . '">' . $html . '</div>';
    }, $text) ?? $text;

    if ($expanded) {
        $text = injectCoreStylesheet(
            $text,
            $context->assetUrl('mghselector.css'),
            '~<link\b[^>]*href\s*=\s*["\'][^"\']*selector\.css(?:\?[^"\']*)?["\']~i'
        );
    }
    if ($hasDropdown && !str_contains($text, 'data-mgh-selector-script="1"')) {
        $scriptUrl = escapeAttribute($context->assetUrl('mghselector.js'));
        $scriptTag = "<script src=\"$scriptUrl\" data-mgh-selector-script=\"1\" defer></script>";
        if (preg_match('~</body\s*>~i', $text)) {
            $text = preg_replace('~</body\s*>~i', "$scriptTag\n</body>", $text, 1) ?? ($text . "\n" . $scriptTag);
        } else {
            $text .= "\n" . $scriptTag;
        }
    }

    return $text;
}
