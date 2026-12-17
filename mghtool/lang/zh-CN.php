<?php

declare(strict_types=1);

return [
    'usage' => <<<'TEXT'
<<<<< Merge HTML 命令行工具用法 >>>>>
php mghtool/index.php [command] [option] [param]
通用选项:
  --site=<dir>         指定目标站点目录（默认使用配置站点）。
  --output=<dir>, -o   指定静态 HTML 输出目录（默认: ./html）。
  --encode=<charset>, -e 指定 CLI 输出字符集（默认: UTF-8）。
  --lang=<code>, -l    指定显示语言: en, ja, zh-CN, es, fr, de, pt（默认: en）。
version : 显示版本信息。
merge [option] [contentid/groupid] : 合并 HTML 并输出静态文件。
  -a 输出所有页面。
  -c 合并前清空输出目录。
  -g [groupid] 输出指定分组 ID 的页面。
  -p 收集引用资源以便独立部署。
  -f 跳过确认直接执行。
check [option] : 检查站点配置与表完整性。
  -g 检查分组表。
  -c 检查内容表。
  -r 检查分组层级路径。
release [option] : 根据发布配置集生成单文件夹独立发布包。
  -f 跳过确认覆盖已有输出目录。
  --config=<path>, -c 发布配置集 JSON 路径（必需）。
  --output=<dir>, -o 输出目录（默认使用配置中的 release.outputDir）。
serve [option] : 启动本地 mghserver 并显示站点 URL 列表。
  --site=<dir> 指定单个站点或包含多个站点的父目录。
  --host=<host> 指定监听主机（默认来自 mghserver.json 的 server.origin）。
  --port=<port> 指定监听端口（默认来自 mghserver.json 的 server.origin）。
  --dry-run 仅显示 URL 列表而不启动服务器。
示例:
  php mghtool/index.php merge top --site=./sites/reference
  php mghtool/index.php merge -ac --site=./sites/reference --output=./dist/html --encode=cp932
  php mghtool/index.php merge -g group1
  php mghtool/index.php check -gc --site=./sites/reference --lang=zh-CN
  php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json
  php mghtool/index.php serve --site=./sites

TEXT,
    'console.unsupportedEncode' => '不支持的字符集: {encoding}',
    'cli.optRequiresDir' => '{opt} 需要指定目录路径。',
    'cli.optRequiresCharset' => '{opt} 需要指定字符集名称。',
    'cli.optRequiresLang' => '{opt} 需要指定语言代码（en, ja, zh-CN, es, fr, de, pt）。',
    'cli.unknownCommand' => "未找到命令: '{command}'",
    'cli.outputDedicatedDir' => 'htmlOutputDir 必须指定专用的输出目录。',
    'cli.invalidContentId' => '无效的 contentid 文件名: {id}',
    'cli.imageDirInsideOutput' => 'image 必须是 htmlOutputDir 内的目录。',
    'cli.processCanceled' => '已取消处理...',
    'cli.confirmCreateOutput' => '是否创建输出目录？',
    'cli.confirmCreateImageDir' => '是否创建图像目录？',
    'cli.confirmClearOutput' => '是否清空输出目录？',
    'cli.contentNotFound' => "未找到内容: '{id}'",
    'cli.mergeStart' => '***** 开始合并 *****',
    'cli.makingHtml' => "正在生成 HTML... '{filename}'",
    'cli.processComplete' => '处理完成！',
    'cli.deleteOutputFailed' => '无法删除输出文件: {path}',

    'check.groupStart' => '***** 开始检查分组 *****',
    'check.checkingGroup' => '正在检查分组... "{id}"',
    'check.eKeyMissing' => "=> {code}: 未设置 '{key}'。",
    'check.e004' => '=> E004: 只能定义一个 root 分组。',
    'check.e005' => '=> E005: root 分组的 level 必须为 0。',
    'check.e006' => '=> E006: groupid 与 parent 不能相同。',
    'check.e007' => '=> E007: parent 设置了不存在的分组: "{parent}"',
    'check.e008' => '=> E008: groupid 不唯一。',
    'check.e009' => '=> E009: 必须定义 root 分组。',
    'check.e010Object' => "=> E010: 分组中的 'contents' 必须为非空对象。",
    'check.e010Entry' => '=> E010: group.contents 中包含无效的内容模式条目。',
    'check.groupComplete' => '检查完成! 分组:{count} 错误:{errors}',
    'check.contentsStart' => '***** 开始检查内容 *****',
    'check.checkingContent' => '正在检查内容... "{id}"',
    'check.e104' => "=> E104: groupid 设置了不存在的分组: '{group}'",
    'check.e105' => "=> E105: template 设置了不存在的文件: '{template}'",
    'check.e106' => '=> E106: pageid 不唯一。',
    'check.w107' => "=> W107: {key} 设置了不存在的文件: '{value}'",
    'check.e109' => "=> E109: contents 中多次指定了 'default: true'。",
    'check.contentsComplete' => '检查完成! 内容:{count} 错误:{errors}',
    'check.routeStart' => '***** 开始检查路径 *****',
    'check.e201' => '=> E201: 第一个分组的 level 必须为 0。',
    'check.e202' => '=> E202: 第一个分组必须为 root。',
    'check.e203' => '=> E203: 父分组不匹配。',
    'check.e204' => '=> E204: 分组层级每次最多递增 1。',
    'check.routeOk' => '检查完成! 路径结构正常。',
    'check.routeWrong' => '检查完成! 路径结构存在异常。',

    'pack.fileNotFound' => "=>未找到文件。'{source}'",
    'pack.copy' => "=>复制素材 '{source}' -> '{target}'",

    'release.unknownOption' => 'release 的未知选项: {arg}',
    'release.unexpectedArg' => 'release 的无效参数: {arg}',
    'release.configRequired' => '请使用 --config=<path> 指定发布配置集。',
    'release.configNotFound' => '未找到发布配置集: {path}',
    'release.sitesRequired' => '请在发布配置集的 sites 中至少指定一个站点。',
    'release.siteDirRequired' => 'sites[{idx}].siteDir 为必填项。',
    'release.siteConfigNotFound' => '未找到站点配置文件: {path}',
    'release.duplicateSiteId' => '发布目标站点 ID 重复: {id}',
    'release.duplicateDefaultSite' => '同一主机指定了多个默认站点（default: true）: {host}',
    'release.originRequired' => '请为 sites[{idx}] 指定 origin（或 server.origin）。',
    'release.vendorMissing' => '未找到 vendor/autoload.php。请先运行 "composer install --no-dev --optimize-autoloader"。',
    'release.outputDedicated' => '请指定位于源码根目录之外的专用输出目录。',
    'release.outputConflictSite' => '输出目录与站点目录冲突: {path}',
    'release.outputNotReleaseDir' => '拒绝清空非空且非现有 Merge HTML 发布包的目录: {path}',
    'release.confirmClear' => "是否清空并重新创建已有输出目录？ '{path}'",
    'release.start' => '***** 开始构建发布包 ({name}) *****',
    'release.serverFileMissing' => '缺少必需的服务器文件: {path}',
    'release.copyFailed' => '无法复制文件: {path}',
    'release.invalidIdentifier' => '{label} 标识符无效: {value}',
    'release.invalidOriginUrl' => '{label} URL 无效（需要包含主机名的 http/https）: {origin}',
    'release.removeDirFailed' => '无法删除目录: {path}',
    'release.removeFileFailed' => '无法删除文件: {path}',

    'serve.siteOnlyOnce' => '--site 只能指定一次。要托管多个站点，请指定父目录。',
    'serve.siteRequiresDir' => '--site 需要指定目录路径。',
    'serve.hostRequired' => '--host 需要指定主机名。',
    'serve.portRange' => '--port 需要指定 1 到 65535 之间的端口号。',
    'serve.unknownOption' => 'serve 的未知选项: {arg}',
    'serve.noSitesFound' => '未找到可托管的站点（conf/mghsite.json）: {hint}',
    'serve.invalidPort' => '无效的端口号: {value}',
    'serve.portOutOfRange' => '端口号必须在 1 到 65535 之间: {value}',
    'serve.start' => '***** 启动 mghserver *****',
    'serve.listening' => '监听地址: {url}',
    'serve.sitesHeader' => '站点列表:',
    'serve.disabled' => '(已禁用)',
    'serve.routerMissing' => '未找到 mghserver 入口文件: {path}',
    'serve.stopHint' => '按 Ctrl+C 停止。',
    'serve.startFailed' => '启动 mghserver 失败。',
];
