<?php

declare(strict_types=1);

namespace MergeHtml\Tool;

use function MergeHtml\Core\absolutePath;

/**
 * グループの必須項目、親の参照、ID の重複を調べて標準出力に報告する。
 * root グループは 1 件だけ定義でき、階層は 0 でなければならない。
 */
function checkGroups(Console $console, array $config, array $tables): void
{
    $groups = $tables['groups'];
    $counts = array_count_values(array_column($groups, 'groupid'));
    $errors = 0;
    $hasRoot = false;
    $console->write(t('check.groupStart') . "\n");
    foreach ($groups as $row) {
        $id = $row['groupid'] ?? '';
        $parent = $row['parent'] ?? '';
        $console->write(t('check.checkingGroup', ['id' => $id]) . "\n");
        $messages = [];
        foreach (['level' => 'E001', 'parent' => 'E002', 'groupid' => 'E003'] as $key => $code) {
            if (($row[$key] ?? '') === '' && !($key === 'parent' && $id === 'root')) {
                $messages[] = t('check.eKeyMissing', ['code' => $code, 'key' => $key]);
            }
        }
        if ($id === 'root') {
            if ($hasRoot) {
                $messages[] = t('check.e004');
            } else {
                $hasRoot = true;
                if ((string) ($row['level'] ?? '') !== '0') {
                    $messages[] = t('check.e005');
                }
            }
        } else {
            if ($id === $parent) {
                $console->write(t('check.e006') . "\n");
            }
            if (!isset($counts[$parent])) {
                $messages[] = t('check.e007', ['parent' => $parent]);
            }
        }
        if (($counts[$id] ?? 0) > 1) {
            $messages[] = t('check.e008');
        }
        if (!$hasRoot) {
            $messages[] = t('check.e009');
        }
        if (array_key_exists('contents', $row) && $row['contents'] !== null) {
            $gContents = $row['contents'];
            if (!is_array($gContents) || $gContents === [] || array_is_list($gContents)) {
                $messages[] = t('check.e010Object');
            } else {
                foreach ($gContents as $cid => $entry) {
                    if (!is_string($cid) || trim($cid) === '' || !is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                        $messages[] = t('check.e010Entry');
                        break;
                    }
                }
            }
        }
        $errors += writeMessages($console, $messages);
    }
    $console->write("\n" . t('check.groupComplete', ['count' => count($groups), 'errors' => $errors]) . "\n");
}

/**
 * 所属先、ID、テンプレートと参照ファイルを検査して標準出力に報告する。
 * コンテンツ ID のない行は E102 として報告する。生成対象から外れる行もテーブル検査の対象とする。
 * HTML 部品のファイルが見つからない場合は W107 を表示し、集計に含める。
 */
function checkContents(Console $console, array $config, array $tables): void
{
    $pages = $tables['pages'] ?? [];
    $counts = array_count_values(array_column($pages, 'pageid'));
    $groups = array_fill_keys(array_column($tables['groups'], 'groupid'), true);
    $errors = 0;
    $console->write(t('check.contentsStart') . "\n");
    foreach ($pages as $row) {
        $id = $row['pageid'] ?? '';
        $group = $row['groupid'] ?? '';
        $template = $row['template'] ?? '';
        $console->write(t('check.checkingContent', ['id' => $id]) . "\n");
        $messages = [];
        $contentsMap = $row['contents'] ?? null;
        $hasValidContents = is_array($contentsMap) && $contentsMap !== [] && !array_is_list($contentsMap);
        $allContentsHaveTemplate = $hasValidContents;
        if ($hasValidContents) {
            foreach ($contentsMap as $entry) {
                if (!is_array($entry) || trim((string) ($entry['template'] ?? '')) === '') {
                    $allContentsHaveTemplate = false;
                    break;
                }
            }
        }
        foreach (['groupid' => 'E101', 'pageid' => 'E102'] as $key => $code) {
            if (($row[$key] ?? '') === '') {
                $messages[] = t('check.eKeyMissing', ['code' => $code, 'key' => $key]);
            }
        }
        if ($template === '' && !$allContentsHaveTemplate) {
            $messages[] = t('check.eKeyMissing', ['code' => 'E103', 'key' => 'template']);
        }
        if (!isset($groups[$group])) {
            $messages[] = t('check.e104', ['group' => $group]);
        }
        if ($template !== '' && !is_file(absolutePath($config['docRoot'], $template))) {
            $messages[] = t('check.e105', ['template' => $template]);
        }
        if (($counts[$id] ?? 0) > 1) {
            $messages[] = t('check.e106');
        }
        if (!$hasValidContents) {
            $messages[] = t('check.eKeyMissing', ['code' => 'E108', 'key' => 'contents']);
        } else {
            $defaultCount = 0;
            foreach ($contentsMap as $cid => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (($entry['default'] ?? false) === true) {
                    ++$defaultCount;
                }
                foreach ($entry as $key => $value) {
                    if ($key === 'template') {
                        if (is_string($value) && trim($value) !== '' && !is_file(absolutePath($config['docRoot'], $value))) {
                            $messages[] = t('check.e105', ['template' => $value]);
                        }
                        continue;
                    }
                    if (is_string($value) && str_contains($value, '.htm') && !is_file(absolutePath($config['docRoot'], $value))) {
                        $messages[] = t('check.w107', ['key' => "$cid.$key", 'value' => $value]);
                    }
                }
            }
            if ($defaultCount > 1) {
                $messages[] = t('check.e109');
            }
        }
        $errors += writeMessages($console, $messages);
    }
    $console->write("\n" . t('check.contentsComplete', ['count' => count($pages), 'errors' => $errors]) . "\n");
}

/**
 * 並び順に沿って親子関係と階層を確認し、経路と検査結果を表示する。
 * 最初に見つかった親グループの不一致や階層の飛びで検査を終了する。
 */
function checkRoute(Console $console, array $config, array $tables): void
{
    $console->write(t('check.routeStart') . "\n");
    $groups = $tables['groups'];
    if (($groups[0]['level'] ?? null) !== 0) {
        $console->write(t('check.e201') . "\n");
        return;
    }
    if (($groups[0]['groupid'] ?? '') !== 'root') {
        $console->write(t('check.e202') . "\n");
        return;
    }
    $route = [0 => 'root'];
    $previous = 1;
    $errors = false;
    $console->write("+ root\n");
    foreach (array_slice($groups, 1) as $row) {
        $level = (int) ($row['level'] ?? 0);
        $id = $row['groupid'] ?? '';
        $parent = $row['parent'] ?? '';
        $console->write(str_repeat(' ', max(0, $level)) . "+ $level:$id [$parent]\n");
        if (($route[$level - 1] ?? null) !== $parent) {
            $console->write(t('check.e203') . "\n");
            $errors = true;
            break;
        }
        if ($level > $previous + 1) {
            $console->write(t('check.e204') . "\n");
            $errors = true;
            break;
        }
        $route[$level] = $id;
        $previous = $level;
    }
    $console->write("\n" . t($errors ? 'check.routeWrong' : 'check.routeOk') . "\n");
}

function writeMessages(Console $console, array $messages): int
{
    foreach ($messages as $message) {
        $console->write($message . "\n");
    }
    return count($messages);
}
