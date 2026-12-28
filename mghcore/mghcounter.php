<?php

declare(strict_types=1);

namespace MergeHtml\Core;

use DateTimeImmutable;

const COUNTER_COOKIE = 'mgh_counter_key';

/**
 * 保存済みの訪問日、件数、IP 履歴を読み込む。
 * 旧版の # 付きの行形式で、訪問日、累計、昨日、今日、IP 履歴の順に保存されている。
 *
 * @return array{string, int, int, int, list<string>}
 */
function loadCounter(string $filename): array
{
    $lines = array_map(static fn(string $line): string => preg_replace('~^#~', '', trim($line)), readLines($filename));
    if (count($lines) < 5) {
        return ['', 0, 0, 0, []];
    }
    [$day, $total, $yesterday, $today, $addresses] = $lines;
    return [$day, (int) $total, (int) $yesterday, (int) $today, $addresses === '' ? [] : explode(',', $addresses)];
}

/**
 * 保存済みの件数を、ファイルを更新せず現在の日付に合わせて表示する。
 * 保存日が昨日なら保存された当日分を昨日分にし、それより古ければ累計だけを引き継ぐ。
 *
 * @return array{int, int, int} 累計、昨日分、当日分。
 */
function counterSnapshot(array $config): array
{
    [$day, $total, $yesterday, $today] = loadCounter($config['accessCounter']);
    $now = new DateTimeImmutable();
    if ($day === $now->format('Y/m/d')) {
        return [$total, $yesterday, $today];
    }
    return [$total, $day === $now->modify('-1 day')->format('Y/m/d') ? $today : 0, 0];
}

/**
 * 当日の訪問情報を更新し、累計、昨日分、当日分を返す。
 *
 * 日替わりを処理し、受信 Cookie または IP 履歴で再加算を判定する。
 * 状態ファイルを書き換え、設定に応じて応答用 Cookie を追加する。
 * 呼び出し元がカウンタの排他ロックを取得したうえで実行する。
 *
 * @return array{int, int, int}
 */
function updateCounter(MergeContext $context): array
{
    $config = $context->config;
    $date = date('Y/m/d');
    $cookie = $config['useCookieCounter'] ? rawurldecode($context->cookies[COUNTER_COOKIE] ?? '') : '';
    [$day, $total, $yesterday, $today, $addresses] = loadCounter($config['accessCounter']);
    if ($day !== $date) {
        $yesterday = $today;
        $today = 0;
        $addresses = [];
        $cookie = '';
    }
    $address = preg_replace('~[\r\n,]+~', '', $context->address) ?? '';
    $visited = $cookie !== ''
        ? $cookie === $date
        : $config['ipRestriction'] && $address !== '' && in_array($address, $addresses, true);
    // 未訪問なら加算し、直近の IP アドレスを最大 50 件保持する。
    if (!$visited) {
        $addresses = [$address, ...array_slice($addresses, 0, 49)];
        ++$total;
        ++$today;
    }
    writeText($config['accessCounter'], "#$date\n#$total\n#$yesterday\n#$today\n#" . implode(',', $addresses) . "\n");
    if ($config['useCookieCounter'] && $cookie !== $date) {
        $context->responseCookies[] = [COUNTER_COOKIE, rawurlencode($date), 86400];
    }
    return [$total, $yesterday, $today];
}

/**
 * アクセスカウンタの状態を処理し、表示タグを件数に置き換える。
 *
 * 読み取り専用の Web モードでは保存済みの件数を表示する。静的生成時や
 * ロックを取れなかった場合は、ゼロを設定された書式で表示する。
 */
function renderCounter(MergeContext $context, string $text): string
{
    $config = $context->config;
    $counts = [0, 0, 0];
    $counterFile = (string) ($config['accessCounter'] ?? '');
    if (!$context->local && $counterFile !== '') {
        if (!$context->writeState) {
            $counts = counterSnapshot($config);
        } else {
            $counts = withLock($config, 'accesscounter', static fn(): array => updateCounter($context)) ?? $counts;
        }
    }
    $values = array_combine(['total', 'yesterday', 'today'], $counts);
    return preg_replace_callback('~<!--\s*mgh:ACCESS\b(.*?)-->~i', static function (array $match) use ($config, $values): string {
        $options = tagOptions($match[1]);
        if (strtolower(trim((string) ($options['type'] ?? ''))) !== 'count') {
            return $match[0];
        }
        $range = strtolower(trim((string) ($options['range'] ?? 'total')));
        if (!array_key_exists($range, $values)) {
            return $match[0];
        }
        $count = $values[$range];
        // アクセス数を所定の桁数にゼロ埋めし、設定に従ってカンマを入れる。
        $sign = $count < 0 ? '-' : '';
        $value = $sign . str_pad(ltrim((string) $count, '-'), (int) $config['fixedNumber'] - strlen($sign), '0', STR_PAD_LEFT);
        $formatted = $config['commaSeparate'] ? (preg_replace('~(?<=\d)(?=(?:\d{3})+$)~', ',', $value) ?? $value) : $value;
        return wrapWithDeviceVisibility($formatted, $options, 'span');
    }, $text) ?? $text;
}
