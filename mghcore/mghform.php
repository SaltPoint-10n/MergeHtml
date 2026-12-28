<?php

declare(strict_types=1);

namespace MergeHtml\Core;

function normalizeFormFieldName(string $name): string
{
    $name = trim($name);
    if (str_ends_with($name, '[]')) {
        $name = substr($name, 0, -2);
    }
    return $name;
}

/**
 * options 属性（"val1:Label 1,val2:Label 2" または JSON）を [value => label] リストへ解析する。
 *
 * @return list<array{value: string, label: string}>
 */
function parseFormSelectOptions(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }
    if (str_starts_with($raw, '[') || str_starts_with($raw, '{')) {
        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $out = [];
                if (array_is_list($decoded)) {
                    foreach ($decoded as $item) {
                        if (is_array($item) && isset($item['value'])) {
                            $out[] = ['value' => (string) $item['value'], 'label' => (string) ($item['label'] ?? $item['value'])];
                        } elseif (is_scalar($item)) {
                            $s = (string) $item;
                            $out[] = ['value' => $s, 'label' => $s];
                        }
                    }
                } else {
                    foreach ($decoded as $k => $v) {
                        $out[] = ['value' => (string) $k, 'label' => (string) $v];
                    }
                }
                return $out;
            }
        } catch (\Throwable) {
        }
    }

    $out = [];
    foreach (explode(',', $raw) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        if (str_contains($part, ':')) {
            [$v, $l] = explode(':', $part, 2);
            $out[] = ['value' => trim($v), 'label' => trim($l)];
        } else {
            $out[] = ['value' => $part, 'label' => $part];
        }
    }
    return $out;
}

/**
 * リクエストパラメータ（GET クエリ等）から指定フィールドの現在値を解決する（未指定時は null）。
 *
 * @return string|list<string>|null
 */
function resolveRequestFormValue(MergeContext $context, string $normName): string|array|null
{
    foreach ([$normName, $normName . '[]'] as $reqKey) {
        if (isset($context->requestValues[$reqKey])) {
            $vals = $context->requestValues[$reqKey];
            if (is_array($vals)) {
                if (str_ends_with($reqKey, '[]') || count($vals) > 1) {
                    return array_values(array_map('strval', $vals));
                }
                return (string) ($vals[0] ?? '');
            }
            return (string) $vals;
        }
    }

    return null;
}

/**
 * 許可された標準 HTML 属性のみを安全に文字列化する（on* イベント属性等は拒否）。
 *
 * @param array<string, string> $options
 * @param list<string> $allowed
 */
function renderSafeHtmlAttrs(array $options, array $allowed): string
{
    $boolAttrs = ['required', 'readonly', 'disabled', 'multiple', 'autofocus'];
    $parts = [];
    foreach ($allowed as $attr) {
        if (!array_key_exists($attr, $options)) {
            continue;
        }
        $val = $options[$attr];
        if (in_array($attr, $boolAttrs, true)) {
            $low = strtolower(trim($val));
            if ($low === 'true' || $low === '1' || $low === $attr) {
                $parts[] = $attr;
            }
            continue;
        }
        if ($val !== '') {
            $parts[] = $attr . '="' . escapeAttribute($val) . '"';
        }
    }
    return $parts !== [] ? ' ' . implode(' ', $parts) : '';
}

/**
 * <!-- mgh:FORM type="..." ... --> タグを展開する。
 * 状態保持・ページ間共有はクライアント側 HTML5 sessionStorage（./mghform.js）で完結する。
 */
function renderFormTags(MergeContext $context, string $text): string
{
    $pattern = '~<!--\s*mgh:FORM\b(.*?)-->~i';
    if (!preg_match($pattern, $text)) {
        return $text;
    }

    $pageId = $context->pageId;
    $defaultStateId = 'page:' . ($pageId !== '' ? $pageId : 'default');
    $hasFormElements = false;

    $expanded = preg_replace_callback($pattern, static function (array $match) use ($context, $defaultStateId, &$hasFormElements): string {
        $options = tagOptions($match[1]);
        $rawName = trim((string) ($options['name'] ?? ''));
        if ($rawName === '') {
            return $match[0];
        }
        $normName = normalizeFormFieldName($rawName);
        if ($normName === '') {
            return $match[0];
        }

        // state / key 属性で別画面間共有 ID を指定（未指定時はページ固有）
        $stateId = trim((string) ($options['state'] ?? ($options['key'] ?? '')));
        if ($stateId === '') {
            $stateId = $defaultStateId;
        }

        $stored = resolveRequestFormValue($context, $normName);
        $inType = strtolower(trim((string) ($options['type'] ?? 'text')));
        $mobileFull = in_array(strtolower(trim((string) ($options['mobile_fullwidth'] ?? ''))), ['true', '1', 'yes'], true);
        if ($mobileFull) {
            $options['class'] = trim(($options['class'] ?? '') . ' mgh-mobile-fullwidth');
        }
        if ($context->device === 'mobile') {
            if (isset($options['mobile_size']) && $options['mobile_size'] !== '') {
                $options['size'] = $options['mobile_size'];
            }
            if (isset($options['mobile_rows']) && $options['mobile_rows'] !== '') {
                $options['rows'] = $options['mobile_rows'];
            }
            if (isset($options['mobile_cols']) && $options['mobile_cols'] !== '') {
                $options['cols'] = $options['mobile_cols'];
            }
        }
        $htmlIdAttr = isset($options['html_id']) && $options['html_id'] !== ''
            ? ' id="' . escapeAttribute($options['html_id']) . '"'
            : (isset($options['id']) && $options['id'] !== '' ? ' id="' . escapeAttribute($options['id']) . '"' : '');

        // 1. サニタイズ済みリテラル埋め込み (type="value")
        if ($inType === 'value') {
            $hasFormElements = true;
            $sep = (string) ($options['separator'] ?? ', ');
            $default = (string) ($options['default'] ?? ($options['value'] ?? ''));
            $multiline = in_array(strtolower(trim((string) ($options['multiline'] ?? ''))), ['true', '1', 'yes'], true);
            $initial = $default;
            if ($stored !== null) {
                if (is_array($stored)) {
                    $joined = implode($sep, $stored);
                    $initial = $joined !== '' ? $joined : $default;
                } else {
                    $initial = $stored !== '' ? $stored : $default;
                }
            }
            $extra = renderSafeHtmlAttrs($options, ['class']);
            $styleAttr = $multiline ? ' style="white-space: pre-wrap;"' : '';
            return '<span data-mgh-value="1"'
                . ' data-mgh-state="' . escapeAttribute($stateId) . '"'
                . ' data-mgh-name="' . escapeAttribute($normName) . '"'
                . ' data-mgh-separator="' . escapeAttribute($sep) . '"'
                . ' data-mgh-default="' . escapeAttribute($default) . '"'
                . $htmlIdAttr . $extra . $styleAttr . '>'
                . escapeText($initial) . '</span>';
        }

        $tag = match ($inType) {
            'checkbox' => 'CHECKBOX',
            'radio' => 'RADIO',
            'select' => 'SELECT',
            'list' => 'LIST',
            'textarea' => 'TEXTAREA',
            default => 'INPUT',
        };

        $hasFormElements = true;
        $stateAttr = ' data-mgh-state="' . escapeAttribute($stateId) . '"';

        if ($tag === 'INPUT') {
            $allowedTypes = ['text', 'number', 'email', 'url', 'tel', 'date', 'time', 'month', 'week', 'datetime-local', 'color', 'range', 'search', 'hidden', 'password'];
            $type = strtolower(trim((string) ($options['type'] ?? 'text')));
            if (!in_array($type, $allowedTypes, true)) {
                $type = 'text';
            }
            $val = ($type !== 'password' && $stored !== null)
                ? (is_array($stored) ? (string) ($stored[0] ?? '') : $stored)
                : (string) ($options['value'] ?? '');
            $extra = renderSafeHtmlAttrs($options, ['class', 'placeholder', 'maxlength', 'minlength', 'min', 'max', 'step', 'size', 'pattern', 'autocomplete', 'required', 'readonly', 'disabled']);
            return wrapWithDeviceVisibility('<input type="' . escapeAttribute($type) . '" name="' . escapeAttribute($rawName) . '" value="' . escapeAttribute($val) . '"' . $htmlIdAttr . $stateAttr . ' data-mgh-kind="input"' . $extra . '>', $options, 'span');
        }

        if ($tag === 'CHECKBOX') {
            $cbVal = (string) ($options['value'] ?? '1');
            $defaultChecked = in_array(strtolower(trim((string) ($options['checked'] ?? ''))), ['true', '1', 'checked'], true);
            $isChecked = $stored === null
                ? $defaultChecked
                : (is_array($stored) ? in_array($cbVal, $stored, true) : ($stored !== '' && $stored === $cbVal));
            $extra = renderSafeHtmlAttrs($options, ['class', 'required', 'disabled']);
            $input = '<input type="checkbox" name="' . escapeAttribute($rawName) . '" value="' . escapeAttribute($cbVal) . '"'
                . ($isChecked ? ' checked' : '') . $htmlIdAttr . $stateAttr . ' data-mgh-kind="checkbox"' . $extra . '>';
            $label = (string) ($options['label'] ?? '');
            return $label !== '' ? '<label class="mgh-checkbox-label">' . $input . ' ' . escapeText($label) . '</label>' : $input;
        }

        if ($tag === 'RADIO') {
            $rVal = (string) ($options['value'] ?? '');
            $defaultChecked = in_array(strtolower(trim((string) ($options['checked'] ?? ''))), ['true', '1', 'checked'], true);
            $isChecked = $stored === null
                ? $defaultChecked
                : (is_array($stored) ? in_array($rVal, $stored, true) : ($stored === $rVal));
            $extra = renderSafeHtmlAttrs($options, ['class', 'required', 'disabled']);
            $input = '<input type="radio" name="' . escapeAttribute($rawName) . '" value="' . escapeAttribute($rVal) . '"'
                . ($isChecked ? ' checked' : '') . $htmlIdAttr . $stateAttr . ' data-mgh-kind="radio"' . $extra . '>';
            $label = (string) ($options['label'] ?? '');
            return $label !== '' ? '<label class="mgh-radio-label">' . $input . ' ' . escapeText($label) . '</label>' : $input;
        }

        if ($tag === 'SELECT' || $tag === 'LIST') {
            $isList = $tag === 'LIST';
            $isMultiple = $isList || in_array(strtolower(trim((string) ($options['multiple'] ?? ''))), ['true', '1', 'multiple'], true);
            $selectName = ($isMultiple && !str_ends_with($rawName, '[]')) ? ($rawName . '[]') : $rawName;
            $items = parseFormSelectOptions((string) ($options['options'] ?? ''));

            $selectedVals = [];
            if ($stored !== null) {
                $selectedVals = is_array($stored) ? $stored : [$stored];
            } elseif (isset($options['value']) && $options['value'] !== '') {
                $selectedVals = $isMultiple
                    ? array_map('trim', explode(',', (string) $options['value']))
                    : [(string) $options['value']];
            }

            if ($isList && !isset($options['size'])) {
                $options['size'] = '4';
            }
            $extra = renderSafeHtmlAttrs($options, ['class', 'size', 'required', 'disabled']);
            $optHtml = '';
            foreach ($items as $item) {
                $sel = in_array($item['value'], $selectedVals, true) ? ' selected' : '';
                $optHtml .= '<option value="' . escapeAttribute($item['value']) . '"' . $sel . '>' . escapeText($item['label']) . '</option>';
            }
            return '<select name="' . escapeAttribute($selectName) . '"' . ($isMultiple ? ' multiple' : '')
                . $htmlIdAttr . $stateAttr . ' data-mgh-kind="' . ($isList ? 'list' : 'select') . '"' . $extra . '>'
                . $optHtml . '</select>';
        }

        if ($tag === 'TEXTAREA') {
            $val = $stored !== null
                ? (is_array($stored) ? implode("\n", $stored) : $stored)
                : (string) ($options['value'] ?? '');
            $extra = renderSafeHtmlAttrs($options, ['class', 'rows', 'cols', 'placeholder', 'maxlength', 'required', 'readonly', 'disabled']);
            return wrapWithDeviceVisibility('<textarea name="' . escapeAttribute($rawName) . '"' . $htmlIdAttr . $stateAttr . ' data-mgh-kind="textarea"' . $extra . '>'
                . escapeText($val) . '</textarea>', $options, 'span');
        }

        return $match[0];
    }, $text) ?? $text;

    if ($hasFormElements) {
        $expanded = injectFormSubmitScript($expanded, $context->assetUrl('mghform.js'));
    }
    return $expanded;
}

/**
 * sessionStorage によるフォーム状態保存・復元・type="value" 更新を行う外部 JS 参照を埋め込む。
 */
function injectFormSubmitScript(string $html, string $scriptUrl = './mghform.js'): string
{
    if (str_contains($html, 'data-mgh-form-script="1"')) {
        return $html;
    }
    $escapedUrl = escapeAttribute($scriptUrl);
    $script = "<script src=\"$escapedUrl\" data-mgh-form-script=\"1\" defer></script>";

    if (preg_match('~</body>~i', $html)) {
        return preg_replace('~</body>~i', $script . "\n</body>", $html, 1) ?? ($html . "\n" . $script);
    }
    return $html . "\n" . $script;
}
