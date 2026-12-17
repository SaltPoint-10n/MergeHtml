<?php

declare(strict_types=1);

return [
    'usage' => <<<'TEXT'
<<<<< Merge HTML CLI Usage >>>>>
php mghtool/index.php [command] [option] [param]
Common options:
  --site=<dir>         Specify target site directory (defaults to configured site).
  --output=<dir>, -o   Specify static HTML output directory (default: ./html).
  --encode=<charset>, -e Specify CLI output charset (default: UTF-8).
  --lang=<code>, -l    Specify CLI display language: en, ja, zh-CN, es, fr, de, pt (default: en).
version : Display version information.
merge [option] [contentid/groupid] : Merge HTML and output static files.
  -a Output all pages.
  -c Clear the output directory before merging.
  -g [groupid] Output pages belonging to the specified group ID.
  -p Collect referenced assets for standalone deployment.
  -f Execute without confirmation prompts.
check [option] : Validate site configuration and table integrity.
  -g Check the group table.
  -c Check the contents table.
  -r Check group hierarchy routes.
release [option] : Build a self-contained 1-folder production package from a release config set.
  -f Overwrite an existing output directory without confirmation.
  --config=<path>, -c Path to the release config set JSON (required).
  --output=<dir>, -o Output directory (defaults to release.outputDir in config).
serve [option] : Start local mghserver and list site URLs.
  --site=<dir> Single site or parent directory of multiple sites to serve.
  --host=<host> Bind host (defaults to server.origin in mghserver.json).
  --port=<port> Bind port (defaults to server.origin in mghserver.json).
  --dry-run Print site URLs and exit without starting the server.
Examples:
  php mghtool/index.php merge top --site=./sites/reference
  php mghtool/index.php merge -ac --site=./sites/reference --output=./dist/html --encode=cp932
  php mghtool/index.php merge -g group1
  php mghtool/index.php check -gc --site=./sites/reference --lang=ja
  php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json
  php mghtool/index.php serve --site=./sites

TEXT,
    'console.unsupportedEncode' => 'Unsupported cmdToolEncode: {encoding}',
    'cli.optRequiresDir' => '{opt} requires a directory path',
    'cli.optRequiresCharset' => '{opt} requires a charset name',
    'cli.optRequiresLang' => '{opt} requires a language code (en, ja, zh-CN, es, fr, de, pt)',
    'cli.unknownCommand' => "Command not found: '{command}'",
    'cli.outputDedicatedDir' => 'htmlOutputDir must be a dedicated output directory',
    'cli.invalidContentId' => 'Invalid contentid filename: {id}',
    'cli.imageDirInsideOutput' => 'image must be a directory inside htmlOutputDir',
    'cli.processCanceled' => 'process canceled...',
    'cli.confirmCreateOutput' => 'Create the output directory?',
    'cli.confirmCreateImageDir' => 'Create the image directory?',
    'cli.confirmClearOutput' => 'Clear the output directory?',
    'cli.contentNotFound' => "Content not found: '{id}'",
    'cli.mergeStart' => '***** merge start *****',
    'cli.makingHtml' => "making html... '{filename}'",
    'cli.processComplete' => 'process complete!',
    'cli.deleteOutputFailed' => 'Could not delete output file: {path}',

    'check.groupStart' => '***** group check start *****',
    'check.checkingGroup' => 'checking a group... "{id}"',
    'check.eKeyMissing' => "=> {code}: '{key}' is not set.",
    'check.e004' => '=> E004: Only one root group can be defined.',
    'check.e005' => '=> E005: The root group level must be 0.',
    'check.e006' => '=> E006: groupid and parent cannot be the same.',
    'check.e007' => '=> E007: Non-existent group is set as parent: "{parent}"',
    'check.e008' => '=> E008: groupid is not unique.',
    'check.e009' => '=> E009: A root group must be defined.',
    'check.e010Object' => "=> E010: 'contents' in group must be a non-empty object.",
    'check.e010Entry' => '=> E010: Invalid content pattern entry in group.contents.',
    'check.groupComplete' => 'check complete! group:{count} error:{errors}',
    'check.contentsStart' => '***** contents check start *****',
    'check.checkingContent' => 'checking content... "{id}"',
    'check.e104' => "=> E104: Non-existent group is set as groupid: '{group}'",
    'check.e105' => "=> E105: Non-existent file is set as template: '{template}'",
    'check.e106' => '=> E106: pageid is not unique.',
    'check.w107' => "=> W107: Non-existent file is set for {key}: '{value}'",
    'check.e109' => "=> E109: 'default: true' is specified multiple times in contents.",
    'check.contentsComplete' => 'check complete! contents:{count} error:{errors}',
    'check.routeStart' => '***** route check start *****',
    'check.e201' => '=> E201: The first group must have level 0.',
    'check.e202' => '=> E202: The first group must be root.',
    'check.e203' => '=> E203: Parent group does not match.',
    'check.e204' => '=> E204: Group level must increase by at most 1.',
    'check.routeOk' => 'check complete! route is right.',
    'check.routeWrong' => 'check complete! root is wrong.',

    'pack.fileNotFound' => "=>file is not found. '{source}'",
    'pack.copy' => "=>packfile copy '{source}' -> '{target}'",

    'release.unknownOption' => 'Unknown option for release: {arg}',
    'release.unexpectedArg' => 'Unexpected argument for release: {arg}',
    'release.configRequired' => 'Specify a release config set with --config=<path>.',
    'release.configNotFound' => 'Release config set not found: {path}',
    'release.sitesRequired' => 'Specify at least one site in sites of the release config set.',
    'release.siteDirRequired' => 'sites[{idx}].siteDir is required.',
    'release.siteConfigNotFound' => 'Site config file not found: {path}',
    'release.duplicateSiteId' => 'Duplicate target site ID: {id}',
    'release.duplicateDefaultSite' => 'Multiple default sites (default: true) specified for the same host: {host}',
    'release.originRequired' => 'Specify origin for sites[{idx}] (or server.origin).',
    'release.vendorMissing' => 'vendor/autoload.php not found. Run "composer install --no-dev --optimize-autoloader" first.',
    'release.outputDedicated' => 'Specify a dedicated output directory outside the source root.',
    'release.outputConflictSite' => 'Output directory conflicts with a site directory: {path}',
    'release.outputNotReleaseDir' => 'Refusing to clear non-empty directory that is not an existing Merge HTML release package: {path}',
    'release.confirmClear' => "Clear and recreate the existing output directory? '{path}'",
    'release.start' => '***** release start ({name}) *****',
    'release.serverFileMissing' => 'Required server file not found: {path}',
    'release.copyFailed' => 'Failed to copy file: {path}',
    'release.invalidIdentifier' => 'Invalid {label} identifier: {value}',
    'release.invalidOriginUrl' => 'Invalid {label} URL (http/https with host required): {origin}',
    'release.removeDirFailed' => 'Failed to remove directory: {path}',
    'release.removeFileFailed' => 'Failed to remove file: {path}',

    'serve.siteOnlyOnce' => '--site can only be specified once. Specify a parent directory to serve multiple sites.',
    'serve.siteRequiresDir' => '--site requires a directory path.',
    'serve.hostRequired' => '--host requires a hostname.',
    'serve.portRange' => '--port requires a port number between 1 and 65535.',
    'serve.unknownOption' => 'Unknown option for serve: {arg}',
    'serve.noSitesFound' => 'No target sites (conf/mghsite.json) found: {hint}',
    'serve.invalidPort' => 'Invalid port number: {value}',
    'serve.portOutOfRange' => 'Port number must be between 1 and 65535: {value}',
    'serve.start' => '***** mghserver start *****',
    'serve.listening' => 'Listening on {url}',
    'serve.sitesHeader' => 'Sites:',
    'serve.disabled' => '(disabled)',
    'serve.routerMissing' => 'mghserver entry file not found: {path}',
    'serve.stopHint' => 'Press Ctrl+C to stop.',
    'serve.startFailed' => 'Failed to start mghserver.',
];
