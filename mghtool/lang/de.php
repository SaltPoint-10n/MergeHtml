<?php

declare(strict_types=1);

return [
    'usage' => <<<'TEXT'
<<<<< Merge HTML CLI-Verwendung >>>>>
php mghtool/index.php [command] [option] [param]
Allgemeine Optionen:
  --site=<dir>         Ziel-Site-Verzeichnis angeben (Standard: konfigurierte Site).
  --output=<dir>, -o   Ausgabeverzeichnis für statisches HTML angeben (Standard: ./html).
  --encode=<charset>, -e Zeichensatz der CLI-Ausgabe angeben (Standard: UTF-8).
  --lang=<code>, -l    CLI-Sprache angeben: en, ja, zh-CN, es, fr, de, pt (Standard: en).
version : Versionsinformationen anzeigen.
merge [option] [contentid/groupid] : HTML zusammenführen und statische Dateien ausgeben.
  -a Alle Seiten ausgeben.
  -c Ausgabeverzeichnis vor dem Zusammenführen leeren.
  -g [groupid] Seiten der angegebenen Gruppen-ID ausgeben.
  -p Referenzierte Ressourcen für eigenständiges Deployment sammeln.
  -f Ohne Rückfrage ausführen.
check [option] : Site-Konfiguration und Tabellenintegrität prüfen.
  -g Gruppentabelle prüfen.
  -c Inhaltstabelle prüfen.
  -r Gruppenhierarchie-Routen prüfen.
release [option] : Eigenständiges 1-Ordner-Produktionspaket aus einer Release-Konfiguration erstellen.
  -f Vorhandenes Ausgabeverzeichnis ohne Rückfrage überschreiben.
  --config=<path>, -c Pfad zur Release-Konfigurations-JSON (erforderlich).
  --output=<dir>, -o Ausgabeverzeichnis (Standard: release.outputDir aus der Konfiguration).
serve [option] : Lokalen mghserver starten und Site-URLs auflisten.
  --site=<dir> Einzelne Site oder übergeordnetes Verzeichnis mehrerer Sites.
  --host=<host> Hostadresse (Standard: server.origin in mghserver.json).
  --port=<port> Portnummer (Standard: server.origin in mghserver.json).
  --dry-run Nur Site-URLs anzeigen und beenden, ohne den Server zu starten.
Beispiele:
  php mghtool/index.php merge top --site=./sites/reference
  php mghtool/index.php merge -ac --site=./sites/reference --output=./dist/html --encode=cp932
  php mghtool/index.php merge -g group1
  php mghtool/index.php check -gc --site=./sites/reference --lang=de
  php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json
  php mghtool/index.php serve --site=./sites

TEXT,
    'console.unsupportedEncode' => 'Nicht unterstützter Zeichensatz: {encoding}',
    'cli.optRequiresDir' => '{opt} erfordert einen Verzeichnispfad.',
    'cli.optRequiresCharset' => '{opt} erfordert einen Zeichensatznamen.',
    'cli.optRequiresLang' => '{opt} erfordert einen Sprachcode (en, ja, zh-CN, es, fr, de, pt).',
    'cli.unknownCommand' => "Befehl nicht gefunden: '{command}'",
    'cli.outputDedicatedDir' => 'htmlOutputDir muss ein dediziertes Ausgabeverzeichnis sein.',
    'cli.invalidContentId' => 'Ungültiger contentid-Dateiname: {id}',
    'cli.imageDirInsideOutput' => 'image muss ein Verzeichnis innerhalb von htmlOutputDir sein.',
    'cli.processCanceled' => 'Vorgang abgebrochen...',
    'cli.confirmCreateOutput' => 'Ausgabeverzeichnis erstellen?',
    'cli.confirmCreateImageDir' => 'Bildverzeichnis erstellen?',
    'cli.confirmClearOutput' => 'Ausgabeverzeichnis leeren?',
    'cli.contentNotFound' => "Inhalt nicht gefunden: '{id}'",
    'cli.mergeStart' => '***** Zusammenführung gestartet *****',
    'cli.makingHtml' => "HTML wird erzeugt... '{filename}'",
    'cli.processComplete' => 'Vorgang abgeschlossen!',
    'cli.deleteOutputFailed' => 'Ausgabedatei konnte nicht gelöscht werden: {path}',

    'check.groupStart' => '***** Gruppenprüfung gestartet *****',
    'check.checkingGroup' => 'Gruppe wird geprüft... "{id}"',
    'check.eKeyMissing' => "=> {code}: '{key}' ist nicht gesetzt.",
    'check.e004' => '=> E004: Es darf nur eine root-Gruppe definiert werden.',
    'check.e005' => '=> E005: Das Level der root-Gruppe muss 0 sein.',
    'check.e006' => '=> E006: groupid und parent dürfen nicht identisch sein.',
    'check.e007' => '=> E007: Nicht existierende Gruppe als parent gesetzt: "{parent}"',
    'check.e008' => '=> E008: groupid ist nicht eindeutig.',
    'check.e009' => '=> E009: Eine root-Gruppe muss definiert sein.',
    'check.e010Object' => "=> E010: 'contents' in der Gruppe muss ein nicht-leeres Objekt sein.",
    'check.e010Entry' => '=> E010: Ungültiger Inhaltsmuster-Eintrag in group.contents.',
    'check.groupComplete' => 'Prüfung abgeschlossen! Gruppen:{count} Fehler:{errors}',
    'check.contentsStart' => '***** Inhaltsprüfung gestartet *****',
    'check.checkingContent' => 'Inhalt wird geprüft... "{id}"',
    'check.e104' => "=> E104: Nicht existierende Gruppe als groupid gesetzt: '{group}'",
    'check.e105' => "=> E105: Nicht existierende Datei als template gesetzt: '{template}'",
    'check.e106' => '=> E106: pageid ist nicht eindeutig.',
    'check.w107' => "=> W107: Nicht existierende Datei für {key} gesetzt: '{value}'",
    'check.e109' => "=> E109: 'default: true' ist in contents mehrfach angegeben.",
    'check.contentsComplete' => 'Prüfung abgeschlossen! Inhalte:{count} Fehler:{errors}',
    'check.routeStart' => '***** Routenprüfung gestartet *****',
    'check.e201' => '=> E201: Die erste Gruppe muss Level 0 haben.',
    'check.e202' => '=> E202: Die erste Gruppe muss root sein.',
    'check.e203' => '=> E203: Übergeordnete Gruppe stimmt nicht überein.',
    'check.e204' => '=> E204: Das Gruppenlevel darf höchstens um 1 steigen.',
    'check.routeOk' => 'Prüfung abgeschlossen! Route ist korrekt.',
    'check.routeWrong' => 'Prüfung abgeschlossen! Route ist fehlerhaft.',

    'pack.fileNotFound' => "=>Datei nicht gefunden. '{source}'",
    'pack.copy' => "=>Ressource kopiert '{source}' -> '{target}'",

    'release.unknownOption' => 'Unbekannte Option für release: {arg}',
    'release.unexpectedArg' => 'Unerwartetes Argument für release: {arg}',
    'release.configRequired' => 'Geben Sie eine Release-Konfiguration mit --config=<path> an.',
    'release.configNotFound' => 'Release-Konfiguration nicht gefunden: {path}',
    'release.sitesRequired' => 'Geben Sie mindestens eine Site in sites der Release-Konfiguration an.',
    'release.siteDirRequired' => 'sites[{idx}].siteDir ist erforderlich.',
    'release.siteConfigNotFound' => 'Site-Konfigurationsdatei nicht gefunden: {path}',
    'release.duplicateSiteId' => 'Doppelte Ziel-Site-ID: {id}',
    'release.duplicateDefaultSite' => 'Mehrere Standard-Sites (default: true) für denselben Host angegeben: {host}',
    'release.originRequired' => 'Geben Sie origin für sites[{idx}] (oder server.origin) an.',
    'release.vendorMissing' => 'vendor/autoload.php nicht gefunden. Führen Sie zuerst "composer install --no-dev --optimize-autoloader" aus.',
    'release.outputDedicated' => 'Geben Sie ein dediziertes Ausgabeverzeichnis außerhalb des Quellverzeichnisses an.',
    'release.outputConflictSite' => 'Ausgabeverzeichnis steht im Konflikt mit einem Site-Verzeichnis: {path}',
    'release.outputNotReleaseDir' => 'Nicht-leeres Verzeichnis, das kein bestehendes Merge-HTML-Release-Paket ist, wird nicht gelöscht: {path}',
    'release.confirmClear' => "Vorhandenes Ausgabeverzeichnis leeren und neu erstellen? '{path}'",
    'release.start' => '***** Release gestartet ({name}) *****',
    'release.serverFileMissing' => 'Erforderliche Serverdatei nicht gefunden: {path}',
    'release.copyFailed' => 'Datei konnte nicht kopiert werden: {path}',
    'release.invalidIdentifier' => 'Ungültiger {label}-Bezeichner: {value}',
    'release.invalidOriginUrl' => 'Ungültige {label}-URL (http/https mit Host erforderlich): {origin}',
    'release.removeDirFailed' => 'Verzeichnis konnte nicht gelöscht werden: {path}',
    'release.removeFileFailed' => 'Datei konnte nicht gelöscht werden: {path}',

    'serve.siteOnlyOnce' => '--site darf nur einmal angegeben werden. Geben Sie für mehrere Sites das übergeordnete Verzeichnis an.',
    'serve.siteRequiresDir' => '--site erfordert einen Verzeichnispfad.',
    'serve.hostRequired' => '--host erfordert einen Hostnamen.',
    'serve.portRange' => '--port erfordert eine Portnummer zwischen 1 und 65535.',
    'serve.unknownOption' => 'Unbekannte Option für serve: {arg}',
    'serve.noSitesFound' => 'Keine Ziel-Sites (conf/mghsite.json) gefunden: {hint}',
    'serve.invalidPort' => 'Ungültige Portnummer: {value}',
    'serve.portOutOfRange' => 'Portnummer muss zwischen 1 und 65535 liegen: {value}',
    'serve.start' => '***** mghserver gestartet *****',
    'serve.listening' => 'Lauscht auf {url}',
    'serve.sitesHeader' => 'Sites:',
    'serve.disabled' => '(deaktiviert)',
    'serve.routerMissing' => 'mghserver-Einstiegsdatei nicht gefunden: {path}',
    'serve.stopHint' => 'Drücken Sie Strg+C zum Beenden.',
    'serve.startFailed' => 'mghserver konnte nicht gestartet werden.',
];
