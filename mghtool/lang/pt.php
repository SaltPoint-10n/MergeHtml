<?php

declare(strict_types=1);

return [
    'usage' => <<<'TEXT'
<<<<< Uso da CLI do Merge HTML >>>>>
php mghtool/index.php [command] [option] [param]
Opções comuns:
  --site=<dir>         Especifica o diretório do site alvo (padrão: site configurado).
  --output=<dir>, -o   Especifica o diretório de saída HTML estático (padrão: ./html).
  --encode=<charset>, -e Especifica a codificação de saída da CLI (padrão: UTF-8).
  --lang=<code>, -l    Especifica o idioma da CLI: en, ja, zh-CN, es, fr, de, pt (padrão: en).
version : Exibe informações de versão.
merge [option] [contentid/groupid] : Mescla HTML e gera arquivos estáticos.
  -a Gera todas as páginas.
  -c Limpa o diretório de saída antes de mesclar.
  -g [groupid] Gera as páginas do ID de grupo especificado.
  -p Coleta recursos referenciados para implantação independente.
  -f Executa sem solicitar confirmação.
check [option] : Valida a configuração do site e a integridade das tabelas.
  -g Verifica a tabela de grupos.
  -c Verifica a tabela de conteúdos.
  -r Verifica as rotas de hierarquia de grupos.
release [option] : Gera um pacote de produção completo em 1 pasta a partir de um conjunto de release.
  -f Sobrescreve o diretório de saída existente sem confirmação.
  --config=<path>, -c Caminho do JSON de configuração de release (obrigatório).
  --output=<dir>, -o Diretório de saída (padrão: release.outputDir na configuração).
serve [option] : Inicia o mghserver localmente e lista as URLs dos sites.
  --site=<dir> Site único ou pasta pai com vários sites para servir.
  --host=<host> Host de escuta (padrão: server.origin em mghserver.json).
  --port=<port> Porta de escuta (padrão: server.origin em mghserver.json).
  --dry-run Exibe apenas as URLs e encerra sem iniciar o servidor.
Exemplos:
  php mghtool/index.php merge top --site=./sites/reference
  php mghtool/index.php merge -ac --site=./sites/reference --output=./dist/html --encode=cp932
  php mghtool/index.php merge -g group1
  php mghtool/index.php check -gc --site=./sites/reference --lang=pt
  php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json
  php mghtool/index.php serve --site=./sites

TEXT,
    'console.unsupportedEncode' => 'Codificação não suportada: {encoding}',
    'cli.optRequiresDir' => '{opt} requer um caminho de diretório.',
    'cli.optRequiresCharset' => '{opt} requer um nome de codificação.',
    'cli.optRequiresLang' => '{opt} requer um código de idioma (en, ja, zh-CN, es, fr, de, pt).',
    'cli.unknownCommand' => "Comando não encontrado: '{command}'",
    'cli.outputDedicatedDir' => 'htmlOutputDir deve ser um diretório de saída dedicado.',
    'cli.invalidContentId' => 'Nome de arquivo contentid inválido: {id}',
    'cli.imageDirInsideOutput' => 'image deve ser um diretório dentro de htmlOutputDir.',
    'cli.processCanceled' => 'processo cancelado...',
    'cli.confirmCreateOutput' => 'Criar o diretório de saída?',
    'cli.confirmCreateImageDir' => 'Criar o diretório de imagens?',
    'cli.confirmClearOutput' => 'Limpar o diretório de saída?',
    'cli.contentNotFound' => "Conteúdo não encontrado: '{id}'",
    'cli.mergeStart' => '***** início da mesclagem *****',
    'cli.makingHtml' => "gerando html... '{filename}'",
    'cli.processComplete' => 'processo concluído!',
    'cli.deleteOutputFailed' => 'Não foi possível excluir o arquivo de saída: {path}',

    'check.groupStart' => '***** início da verificação de grupos *****',
    'check.checkingGroup' => 'verificando grupo... "{id}"',
    'check.eKeyMissing' => "=> {code}: '{key}' não está definido.",
    'check.e004' => '=> E004: Apenas um grupo root pode ser definido.',
    'check.e005' => '=> E005: O nível do grupo root deve ser 0.',
    'check.e006' => '=> E006: groupid e parent não podem ser iguais.',
    'check.e007' => '=> E007: Grupo inexistente definido como parent: "{parent}"',
    'check.e008' => '=> E008: groupid não é único.',
    'check.e009' => '=> E009: Um grupo root deve ser definido.',
    'check.e010Object' => "=> E010: 'contents' no grupo deve ser um objeto não vazio.",
    'check.e010Entry' => '=> E010: Entrada de padrão de conteúdo inválida em group.contents.',
    'check.groupComplete' => 'verificação concluída! grupos:{count} erros:{errors}',
    'check.contentsStart' => '***** início da verificação de conteúdos *****',
    'check.checkingContent' => 'verificando conteúdo... "{id}"',
    'check.e104' => "=> E104: Grupo inexistente definido como groupid: '{group}'",
    'check.e105' => "=> E105: Arquivo inexistente definido como template: '{template}'",
    'check.e106' => '=> E106: pageid não é único.',
    'check.w107' => "=> W107: Arquivo inexistente definido para {key}: '{value}'",
    'check.e109' => "=> E109: 'default: true' foi especificado várias vezes em contents.",
    'check.contentsComplete' => 'verificação concluída! conteúdos:{count} erros:{errors}',
    'check.routeStart' => '***** início da verificação de rotas *****',
    'check.e201' => '=> E201: O primeiro grupo deve ter level 0.',
    'check.e202' => '=> E202: O primeiro grupo deve ser root.',
    'check.e203' => '=> E203: O grupo pai não corresponde.',
    'check.e204' => '=> E204: O nível do grupo deve aumentar no máximo em 1.',
    'check.routeOk' => 'verificação concluída! a rota está correta.',
    'check.routeWrong' => 'verificação concluída! a rota está incorreta.',

    'pack.fileNotFound' => "=>arquivo não encontrado. '{source}'",
    'pack.copy' => "=>cópia de recurso '{source}' -> '{target}'",

    'release.unknownOption' => 'Opção desconhecida para release: {arg}',
    'release.unexpectedArg' => 'Argumento inesperado para release: {arg}',
    'release.configRequired' => 'Especifique uma configuração de release com --config=<path>.',
    'release.configNotFound' => 'Configuração de release não encontrada: {path}',
    'release.sitesRequired' => 'Especifique pelo menos um site em sites da configuração de release.',
    'release.siteDirRequired' => 'sites[{idx}].siteDir é obrigatório.',
    'release.siteConfigNotFound' => 'Arquivo de configuração do site não encontrado: {path}',
    'release.duplicateSiteId' => 'ID de site alvo duplicado: {id}',
    'release.duplicateDefaultSite' => 'Vários sites padrão (default: true) especificados para o mesmo host: {host}',
    'release.originRequired' => 'Especifique origin para sites[{idx}] (ou server.origin).',
    'release.vendorMissing' => 'vendor/autoload.php não encontrado. Execute primeiro "composer install --no-dev --optimize-autoloader".',
    'release.outputDedicated' => 'Especifique um diretório de saída dedicado fora da raiz de origem.',
    'release.outputConflictSite' => 'O diretório de saída conflita com um diretório de site: {path}',
    'release.outputNotReleaseDir' => 'Recusando limpar um diretório não vazio que não é um pacote de lançamento existente do Merge HTML: {path}',
    'release.confirmClear' => "Limpar e recriar o diretório de saída existente? '{path}'",
    'release.start' => '***** início do release ({name}) *****',
    'release.serverFileMissing' => 'Arquivo obrigatório do servidor não encontrado: {path}',
    'release.copyFailed' => 'Falha ao copiar o arquivo: {path}',
    'release.invalidIdentifier' => 'Identificador {label} inválido: {value}',
    'release.invalidOriginUrl' => 'URL {label} inválida (http/https com host obrigatório): {origin}',
    'release.removeDirFailed' => 'Falha ao remover o diretório: {path}',
    'release.removeFileFailed' => 'Falha ao remover o arquivo: {path}',

    'serve.siteOnlyOnce' => '--site só pode ser especificado uma vez. Especifique uma pasta pai para servir vários sites.',
    'serve.siteRequiresDir' => '--site requer um caminho de diretório.',
    'serve.hostRequired' => '--host requer um nome de host.',
    'serve.portRange' => '--port requer um número de porta entre 1 e 65535.',
    'serve.unknownOption' => 'Opção desconhecida para serve: {arg}',
    'serve.noSitesFound' => 'Nenhum site alvo (conf/mghsite.json) encontrado: {hint}',
    'serve.invalidPort' => 'Número de porta inválido: {value}',
    'serve.portOutOfRange' => 'O número de porta deve estar entre 1 e 65535: {value}',
    'serve.start' => '***** mghserver iniciado *****',
    'serve.listening' => 'Escutando em {url}',
    'serve.sitesHeader' => 'Sites:',
    'serve.disabled' => '(desativado)',
    'serve.routerMissing' => 'Arquivo de entrada do mghserver não encontrado: {path}',
    'serve.stopHint' => 'Pressione Ctrl+C para parar.',
    'serve.startFailed' => 'Falha ao iniciar o mghserver.',
];
