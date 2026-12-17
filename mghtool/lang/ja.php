<?php

declare(strict_types=1);

return [
    'usage' => <<<'TEXT'
<<<<< Merge HTML コマンドツールの使い方 >>>>>
php mghtool/index.php [command] [option] [param]
共通オプション:
  --site=<dir>         対象サイトディレクトリを指定します（未指定時は既定サイトを使用）。
  --output=<dir>, -o   静的 HTML の出力先ディレクトリを指定します（未指定時は ./html）。
  --encode=<charset>, -e CLI 出力の文字コードを指定します（未指定時は UTF-8）。
  --lang=<code>, -l    表示言語を指定します: en, ja, zh-CN, es, fr, de, pt（未指定時は en）。
version : バージョン情報を表示します。
merge [option] [contentid/groupid] : HTML をマージしてファイルで出力します。
  -a 全ページを出力します。
  -c 出力先フォルダをクリアします。
  -g [groupid] 指定されたグループＩＤページを出力します。
  -p 配置用に関連ファイルを収集します。
  -f 確認なしで処理を実行します。
check [option] : 設定情報のチェックを行います。
  -g グループテーブルをチェックします。
  -c コンテンツテーブルをチェックします。
  -r ルートをチェックします。
release [option] : リリースコンフィグセットから 1 フォルダ完結の公開パッケージを生成します。
  -f 確認なしで既存出力先を上書きします。
  --config=<path>, -c リリースコンフィグセット JSON のパスを指定します（必須）。
  --output=<dir>, -o 出力先フォルダを指定します（省略時はコンフィグセットの release.outputDir）。
serve [option] : ローカル確認用に mghserver を起動し、サイトの URL 一覧を表示します。
  --site=<dir> 配信する単一サイトまたは複数サイト格納フォルダを指定します。
  --host=<host> 待受ホストを指定します（省略時は mghserver.json の server.origin から取得）。
  --port=<port> 待受ポートを指定します（省略時は mghserver.json の server.origin から取得）。
  --dry-run URL 一覧の表示のみ行い、サーバーを起動せず終了します。
使用例
  php mghtool/index.php merge top --site=./sites/reference
  php mghtool/index.php merge -ac --site=./sites/reference --output=./dist/html --encode=cp932
  php mghtool/index.php merge -g group1
  php mghtool/index.php check -gc --site=./sites/reference --lang=ja
  php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json
  php mghtool/index.php serve --site=./sites

TEXT,
    'console.unsupportedEncode' => 'サポートされていない文字コードです: {encoding}',
    'cli.optRequiresDir' => '{opt} にはディレクトリパスを指定してください。',
    'cli.optRequiresCharset' => '{opt} には文字コード名を指定してください。',
    'cli.optRequiresLang' => '{opt} には言語コード（en, ja, zh-CN, es, fr, de, pt）を指定してください。',
    'cli.unknownCommand' => '{command} コマンドが存在しません',
    'cli.outputDedicatedDir' => 'htmlOutputDir には専用の出力先ディレクトリを指定してください。',
    'cli.invalidContentId' => 'ファイル名として使用できない contentid です: {id}',
    'cli.imageDirInsideOutput' => 'image は htmlOutputDir 内のディレクトリである必要があります。',
    'cli.processCanceled' => '処理をキャンセルしました...',
    'cli.confirmCreateOutput' => '出力先のディレクトリを作成してもよろしいですか？',
    'cli.confirmCreateImageDir' => 'イメージディレクトリを作成してもよろしいですか？',
    'cli.confirmClearOutput' => '出力先ディレクトリをクリアしてもよろしいですか？',
    'cli.contentNotFound' => "コンテンツが存在しません。'{id}'",
    'cli.mergeStart' => '***** マージ処理を開始します *****',
    'cli.makingHtml' => "HTML を生成中... '{filename}'",
    'cli.processComplete' => '処理が完了しました！',
    'cli.deleteOutputFailed' => '出力ファイルを削除できません: {path}',

    'check.groupStart' => '***** グループチェック開始 *****',
    'check.checkingGroup' => 'グループを確認中... "{id}"',
    'check.eKeyMissing' => "=> {code}: '{key}' が設定されていません。",
    'check.e004' => '=> E004: root グループは１つしか設定できません。',
    'check.e005' => '=> E005: root グループの level は必ず 0 にして下さい。',
    'check.e006' => '=> E006: groupid と parent は同じにはできません。',
    'check.e007' => '=> E007: 存在しないグループが parent に設定されています。 "{parent}"',
    'check.e008' => '=> E008: groupid が一意ではありません。',
    'check.e009' => '=> E009: root グループを必ず定義して下さい。',
    'check.e010Object' => "=> E010: グループの 'contents' は 1 件以上のエントリを持つオブジェクトである必要があります。",
    'check.e010Entry' => '=> E010: group.contents 内に不正なコンテンツパターンが含まれています。',
    'check.groupComplete' => 'チェック完了! グループ:{count} エラー:{errors}',
    'check.contentsStart' => '***** コンテンツチェック開始 *****',
    'check.checkingContent' => 'コンテンツを確認中... "{id}"',
    'check.e104' => "=> E104: 存在しないグループが groupid に設定されています。 '{group}'",
    'check.e105' => "=> E105: 存在しないファイルが template に設定されています。 '{template}'",
    'check.e106' => '=> E106: pageid が一意ではありません。',
    'check.w107' => "=> W107: 存在しないファイルが {key} に設定されています。 '{value}'",
    'check.e109' => "=> E109: contents 内で 'default: true' が複数指定されています。",
    'check.contentsComplete' => 'チェック完了! コンテンツ:{count} エラー:{errors}',
    'check.routeStart' => '***** ルートチェック開始 *****',
    'check.e201' => '=> E201: 先頭に必ず level 0 を定義してください。',
    'check.e202' => '=> E202: 先頭に必ず root グループを定義してください。',
    'check.e203' => '=> E203: 親グループが一致しません。',
    'check.e204' => '=> E204: レベルは必ず１ずつ移動してください。',
    'check.routeOk' => 'チェック完了! ルート構造は正常です。',
    'check.routeWrong' => 'チェック完了! ルート構造に不整合があります。',

    'pack.fileNotFound' => "=>ファイルが見つかりません。'{source}'",
    'pack.copy' => "=>素材コピー '{source}' -> '{target}'",

    'release.unknownOption' => 'release の不明なオプションです: {arg}',
    'release.unexpectedArg' => 'release の不正な引数です: {arg}',
    'release.configRequired' => 'リリースコンフィグセットを --config=<path> で指定してください。',
    'release.configNotFound' => 'リリースコンフィグセットが見つかりません: {path}',
    'release.sitesRequired' => 'リリースコンフィグセットの sites に 1 つ以上のサイトを指定してください。',
    'release.siteDirRequired' => 'sites[{idx}].siteDir は必須です。',
    'release.siteConfigNotFound' => 'サイト設定ファイルが見つかりません: {path}',
    'release.duplicateSiteId' => '公開対象サイト ID が重複しています: {id}',
    'release.duplicateDefaultSite' => '同一ホストに対して既定サイト（default: true）が複数指定されています: {host}',
    'release.originRequired' => 'sites[{idx}] の origin（または server.origin）を指定してください。',
    'release.vendorMissing' => 'vendor/autoload.php が見つかりません。先に "composer install --no-dev --optimize-autoloader" を実行してください。',
    'release.outputDedicated' => '出力先ディレクトリはソースルート外の専用ディレクトリを指定してください。',
    'release.outputConflictSite' => '出力先ディレクトリがサイトディレクトリと競合しています: {path}',
    'release.outputNotReleaseDir' => '出力先ディレクトリが空ではなく既存の Merge HTML リリースパッケージでもないため削除できません: {path}',
    'release.confirmClear' => "既存の出力先をクリアして再作成してもよろしいですか？ '{path}'",
    'release.start' => '***** リリース処理開始 ({name}) *****',
    'release.serverFileMissing' => '必須サーバーファイルが見つかりません: {path}',
    'release.copyFailed' => 'ファイルをコピーできません: {path}',
    'release.invalidIdentifier' => '{label} の識別子が不正です: {value}',
    'release.invalidOriginUrl' => '{label} の URL が不正です（ホスト名を含む http/https が必要）: {origin}',
    'release.removeDirFailed' => 'ディレクトリを削除できません: {path}',
    'release.removeFileFailed' => 'ファイルを削除できません: {path}',

    'serve.siteOnlyOnce' => '--site は 1 つだけ指定できます。複数サイトを配信する場合は親フォルダを指定してください。',
    'serve.siteRequiresDir' => '--site にはディレクトリパスを指定してください。',
    'serve.hostRequired' => '--host にはホスト名を指定してください。',
    'serve.portRange' => '--port には 1〜65535 のポート番号を指定してください。',
    'serve.unknownOption' => 'serve の不明なオプションです: {arg}',
    'serve.noSitesFound' => '配信対象のサイト（conf/mghsite.json）が見つかりません: {hint}',
    'serve.invalidPort' => 'ポート番号が不正です: {value}',
    'serve.portOutOfRange' => 'ポート番号は 1〜65535 の範囲で指定してください: {value}',
    'serve.start' => '***** mghserver 起動 *****',
    'serve.listening' => '待受 URL: {url}',
    'serve.sitesHeader' => '公開サイト一覧:',
    'serve.disabled' => '(無効)',
    'serve.routerMissing' => 'mghserver の入口ファイルが見つかりません: {path}',
    'serve.stopHint' => 'Ctrl+C で停止します。',
    'serve.startFailed' => 'mghserver の起動に失敗しました。',
];
