<?php

declare(strict_types=1);

return [
    'usage' => <<<'TEXT'
<<<<< Uso de la CLI de Merge HTML >>>>>
php mghtool/index.php [command] [option] [param]
Opciones comunes:
  --site=<dir>         Especifica el directorio del sitio objetivo (por defecto, el sitio configurado).
  --output=<dir>, -o   Especifica el directorio de salida HTML estático (por defecto: ./html).
  --encode=<charset>, -e Especifica la codificación de salida de la CLI (por defecto: UTF-8).
  --lang=<code>, -l    Especifica el idioma de la CLI: en, ja, zh-CN, es, fr, de, pt (por defecto: en).
version : Muestra información de la versión.
merge [option] [contentid/groupid] : Combina HTML y genera archivos estáticos.
  -a Genera todas las páginas.
  -c Limpia el directorio de salida antes de combinar.
  -g [groupid] Genera las páginas del ID de grupo especificado.
  -p Recopila recursos referenciados para despliegue independiente.
  -f Ejecuta sin pedir confirmación.
check [option] : Valida la configuración del sitio y la integridad de las tablas.
  -g Comprueba la tabla de grupos.
  -c Comprueba la tabla de contenidos.
  -r Comprueba las rutas de jerarquía de grupos.
release [option] : Genera un paquete de producción en 1 carpeta desde un conjunto de lanzamiento.
  -f Sobrescribe un directorio de salida existente sin confirmación.
  --config=<path>, -c Ruta al JSON de configuración de lanzamiento (obligatorio).
  --output=<dir>, -o Directorio de salida (por defecto: release.outputDir de la configuración).
serve [option] : Inicia mghserver localmente y muestra las URL de los sitios.
  --site=<dir> Sitio único o carpeta padre con múltiples sitios a servir.
  --host=<host> Host de escucha (por defecto: server.origin en mghserver.json).
  --port=<port> Puerto de escucha (por defecto: server.origin en mghserver.json).
  --dry-run Muestra solo la lista de URL y finaliza sin iniciar el servidor.
Ejemplos:
  php mghtool/index.php merge top --site=./sites/reference
  php mghtool/index.php merge -ac --site=./sites/reference --output=./dist/html --encode=cp932
  php mghtool/index.php merge -g group1
  php mghtool/index.php check -gc --site=./sites/reference --lang=es
  php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json
  php mghtool/index.php serve --site=./sites

TEXT,
    'console.unsupportedEncode' => 'Codificación no compatible: {encoding}',
    'cli.optRequiresDir' => '{opt} requiere una ruta de directorio.',
    'cli.optRequiresCharset' => '{opt} requiere un nombre de codificación.',
    'cli.optRequiresLang' => '{opt} requiere un código de idioma (en, ja, zh-CN, es, fr, de, pt).',
    'cli.unknownCommand' => "Comando no encontrado: '{command}'",
    'cli.outputDedicatedDir' => 'htmlOutputDir debe ser un directorio de salida dedicado.',
    'cli.invalidContentId' => 'Nombre de archivo contentid no válido: {id}',
    'cli.imageDirInsideOutput' => 'image debe ser un directorio dentro de htmlOutputDir.',
    'cli.processCanceled' => 'proceso cancelado...',
    'cli.confirmCreateOutput' => '¿Crear el directorio de salida?',
    'cli.confirmCreateImageDir' => '¿Crear el directorio de imágenes?',
    'cli.confirmClearOutput' => '¿Limpiar el directorio de salida?',
    'cli.contentNotFound' => "Contenido no encontrado: '{id}'",
    'cli.mergeStart' => '***** inicio de combinación *****',
    'cli.makingHtml' => "generando html... '{filename}'",
    'cli.processComplete' => '¡proceso completado!',
    'cli.deleteOutputFailed' => 'No se pudo eliminar el archivo de salida: {path}',

    'check.groupStart' => '***** inicio de verificación de grupos *****',
    'check.checkingGroup' => 'verificando grupo... "{id}"',
    'check.eKeyMissing' => "=> {code}: '{key}' no está definido.",
    'check.e004' => '=> E004: Solo se puede definir un grupo root.',
    'check.e005' => '=> E005: El nivel del grupo root debe ser 0.',
    'check.e006' => '=> E006: groupid y parent no pueden ser iguales.',
    'check.e007' => '=> E007: Se configuró un grupo inexistente como parent: "{parent}"',
    'check.e008' => '=> E008: groupid no es único.',
    'check.e009' => '=> E009: Debe definirse un grupo root.',
    'check.e010Object' => "=> E010: 'contents' en el grupo debe ser un objeto no vacío.",
    'check.e010Entry' => '=> E010: Entrada de patrón de contenido no válida en group.contents.',
    'check.groupComplete' => '¡verificación completada! grupos:{count} errores:{errors}',
    'check.contentsStart' => '***** inicio de verificación de contenidos *****',
    'check.checkingContent' => 'verificando contenido... "{id}"',
    'check.e104' => "=> E104: Se configuró un grupo inexistente como groupid: '{group}'",
    'check.e105' => "=> E105: Se configuró un archivo inexistente como template: '{template}'",
    'check.e106' => '=> E106: pageid no es único.',
    'check.w107' => "=> W107: Se configuró un archivo inexistente para {key}: '{value}'",
    'check.e109' => "=> E109: 'default: true' se especificó varias veces en contents.",
    'check.contentsComplete' => '¡verificación completada! contenidos:{count} errores:{errors}',
    'check.routeStart' => '***** inicio de verificación de rutas *****',
    'check.e201' => '=> E201: El primer grupo debe tener level 0.',
    'check.e202' => '=> E202: El primer grupo debe ser root.',
    'check.e203' => '=> E203: El grupo padre no coincide.',
    'check.e204' => '=> E204: El nivel del grupo debe aumentar como máximo en 1.',
    'check.routeOk' => '¡verificación completada! la ruta es correcta.',
    'check.routeWrong' => '¡verificación completada! la ruta es incorrecta.',

    'pack.fileNotFound' => "=>archivo no encontrado. '{source}'",
    'pack.copy' => "=>copia de recurso '{source}' -> '{target}'",

    'release.unknownOption' => 'Opción desconocida para release: {arg}',
    'release.unexpectedArg' => 'Argumento inesperado para release: {arg}',
    'release.configRequired' => 'Especifique una configuración de lanzamiento con --config=<path>.',
    'release.configNotFound' => 'Configuración de lanzamiento no encontrada: {path}',
    'release.sitesRequired' => 'Especifique al menos un sitio en sites de la configuración de lanzamiento.',
    'release.siteDirRequired' => 'sites[{idx}].siteDir es obligatorio.',
    'release.siteConfigNotFound' => 'Archivo de configuración del sitio no encontrado: {path}',
    'release.duplicateSiteId' => 'ID de sitio objetivo duplicado: {id}',
    'release.duplicateDefaultSite' => 'Se especificaron varios sitios predeterminados (default: true) para el mismo host: {host}',
    'release.originRequired' => 'Especifique origin para sites[{idx}] (o server.origin).',
    'release.vendorMissing' => 'No se encontró vendor/autoload.php. Ejecute primero "composer install --no-dev --optimize-autoloader".',
    'release.outputDedicated' => 'Especifique un directorio de salida dedicado fuera de la raíz fuente.',
    'release.outputConflictSite' => 'El directorio de salida entra en conflicto con un directorio de sitio: {path}',
    'release.outputNotReleaseDir' => 'Se rechaza vaciar un directorio no vacío que no es un paquete de lanzamiento existente de Merge HTML: {path}',
    'release.confirmClear' => "¿Limpiar y recrear el directorio de salida existente? '{path}'",
    'release.start' => '***** inicio de lanzamiento ({name}) *****',
    'release.serverFileMissing' => 'Falta un archivo obligatorio del servidor: {path}',
    'release.copyFailed' => 'No se pudo copiar el archivo: {path}',
    'release.invalidIdentifier' => 'Identificador {label} no válido: {value}',
    'release.invalidOriginUrl' => 'URL {label} no válida (se requiere http/https con host): {origin}',
    'release.removeDirFailed' => 'No se pudo eliminar el directorio: {path}',
    'release.removeFileFailed' => 'No se pudo eliminar el archivo: {path}',

    'serve.siteOnlyOnce' => '--site solo puede especificarse una vez. Especifique una carpeta padre para múltiples sitios.',
    'serve.siteRequiresDir' => '--site requiere una ruta de directorio.',
    'serve.hostRequired' => '--host requiere un nombre de host.',
    'serve.portRange' => '--port requiere un número de puerto entre 1 y 65535.',
    'serve.unknownOption' => 'Opción desconocida para serve: {arg}',
    'serve.noSitesFound' => 'No se encontraron sitios objetivo (conf/mghsite.json): {hint}',
    'serve.invalidPort' => 'Número de puerto no válido: {value}',
    'serve.portOutOfRange' => 'El número de puerto debe estar entre 1 y 65535: {value}',
    'serve.start' => '***** inicio de mghserver *****',
    'serve.listening' => 'Escuchando en {url}',
    'serve.sitesHeader' => 'Sitios:',
    'serve.disabled' => '(deshabilitado)',
    'serve.routerMissing' => 'Archivo de entrada de mghserver no encontrado: {path}',
    'serve.stopHint' => 'Pulse Ctrl+C para detener.',
    'serve.startFailed' => 'No se pudo iniciar mghserver.',
];
