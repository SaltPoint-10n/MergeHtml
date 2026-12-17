<?php

declare(strict_types=1);

return [
    'usage' => <<<'TEXT'
<<<<< Utilisation de la CLI Merge HTML >>>>>
php mghtool/index.php [command] [option] [param]
Options communes :
  --site=<dir>         Spécifie le répertoire du site cible (par défaut, le site configuré).
  --output=<dir>, -o   Spécifie le répertoire de sortie HTML statique (par défaut : ./html).
  --encode=<charset>, -e Spécifie l'encodage de sortie CLI (par défaut : UTF-8).
  --lang=<code>, -l    Spécifie la langue d'affichage : en, ja, zh-CN, es, fr, de, pt (par défaut : en).
version : Affiche les informations de version.
merge [option] [contentid/groupid] : Fusionne le HTML et génère les fichiers statiques.
  -a Génère toutes les pages.
  -c Vide le répertoire de sortie avant la fusion.
  -g [groupid] Génère les pages du groupe spécifié.
  -p Collecte les ressources référencées pour un déploiement autonome.
  -f Exécute sans demande de confirmation.
check [option] : Vérifie la configuration du site et l'intégrité des tables.
  -g Vérifie la table des groupes.
  -c Vérifie la table des contenus.
  -r Vérifie la hiérarchie des routes de groupes.
release [option] : Génère un paquet de production autonome dans 1 dossier depuis un jeu de publication.
  -f Écrase un répertoire de sortie existant sans confirmation.
  --config=<path>, -c Chemin du fichier JSON de configuration de publication (obligatoire).
  --output=<dir>, -o Répertoire de sortie (par défaut : release.outputDir de la configuration).
serve [option] : Démarre mghserver localement et affiche la liste des URL des sites.
  --site=<dir> Site unique ou dossier parent contenant plusieurs sites à servir.
  --host=<host> Hôte d'écoute (par défaut : server.origin dans mghserver.json).
  --port=<port> Port d'écoute (par défaut : server.origin dans mghserver.json).
  --dry-run Affiche uniquement les URL sans démarrer le serveur.
Exemples :
  php mghtool/index.php merge top --site=./sites/reference
  php mghtool/index.php merge -ac --site=./sites/reference --output=./dist/html --encode=cp932
  php mghtool/index.php merge -g group1
  php mghtool/index.php check -gc --site=./sites/reference --lang=fr
  php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json
  php mghtool/index.php serve --site=./sites

TEXT,
    'console.unsupportedEncode' => 'Encodage non pris en charge : {encoding}',
    'cli.optRequiresDir' => '{opt} requiert un chemin de répertoire.',
    'cli.optRequiresCharset' => '{opt} requiert un nom d’encodage.',
    'cli.optRequiresLang' => '{opt} requiert un code de langue (en, ja, zh-CN, es, fr, de, pt).',
    'cli.unknownCommand' => "Commande introuvable : '{command}'",
    'cli.outputDedicatedDir' => 'htmlOutputDir doit être un répertoire de sortie dédié.',
    'cli.invalidContentId' => 'Nom de fichier contentid invalide : {id}',
    'cli.imageDirInsideOutput' => 'image doit être un répertoire à l’intérieur de htmlOutputDir.',
    'cli.processCanceled' => 'traitement annulé...',
    'cli.confirmCreateOutput' => 'Créer le répertoire de sortie ?',
    'cli.confirmCreateImageDir' => 'Créer le répertoire des images ?',
    'cli.confirmClearOutput' => 'Vider le répertoire de sortie ?',
    'cli.contentNotFound' => "Contenu introuvable : '{id}'",
    'cli.mergeStart' => '***** début de la fusion *****',
    'cli.makingHtml' => "génération html... '{filename}'",
    'cli.processComplete' => 'traitement terminé !',
    'cli.deleteOutputFailed' => 'Impossible de supprimer le fichier de sortie : {path}',

    'check.groupStart' => '***** début de vérification des groupes *****',
    'check.checkingGroup' => 'vérification du groupe... "{id}"',
    'check.eKeyMissing' => "=> {code}: '{key}' n'est pas défini.",
    'check.e004' => '=> E004: Un seul groupe root peut être défini.',
    'check.e005' => '=> E005: Le niveau du groupe root doit être 0.',
    'check.e006' => '=> E006: groupid et parent ne peuvent pas être identiques.',
    'check.e007' => '=> E007: Un groupe inexistant est défini comme parent : "{parent}"',
    'check.e008' => '=> E008: groupid n’est pas unique.',
    'check.e009' => '=> E009: Un groupe root doit être défini.',
    'check.e010Object' => "=> E010: 'contents' dans le groupe doit être un objet non vide.",
    'check.e010Entry' => '=> E010: Entrée de modèle de contenu invalide dans group.contents.',
    'check.groupComplete' => 'vérification terminée ! groupes:{count} erreurs:{errors}',
    'check.contentsStart' => '***** début de vérification des contenus *****',
    'check.checkingContent' => 'vérification du contenu... "{id}"',
    'check.e104' => "=> E104: Un groupe inexistant est défini comme groupid : '{group}'",
    'check.e105' => "=> E105: Un fichier inexistant est défini comme template : '{template}'",
    'check.e106' => '=> E106: pageid n’est pas unique.',
    'check.w107' => "=> W107: Un fichier inexistant est défini pour {key} : '{value}'",
    'check.e109' => "=> E109: 'default: true' est spécifié plusieurs fois dans contents.",
    'check.contentsComplete' => 'vérification terminée ! contenus:{count} erreurs:{errors}',
    'check.routeStart' => '***** début de vérification des routes *****',
    'check.e201' => '=> E201: Le premier groupe doit avoir le niveau 0.',
    'check.e202' => '=> E202: Le premier groupe doit être root.',
    'check.e203' => '=> E203: Le groupe parent ne correspond pas.',
    'check.e204' => '=> E204: Le niveau de groupe ne peut augmenter que de 1 à la fois.',
    'check.routeOk' => 'vérification terminée ! la route est valide.',
    'check.routeWrong' => 'vérification terminée ! la route est invalide.',

    'pack.fileNotFound' => "=>fichier introuvable. '{source}'",
    'pack.copy' => "=>copie de ressource '{source}' -> '{target}'",

    'release.unknownOption' => 'Option inconnue pour release : {arg}',
    'release.unexpectedArg' => 'Argument inattendu pour release : {arg}',
    'release.configRequired' => 'Spécifiez une configuration de publication avec --config=<path>.',
    'release.configNotFound' => 'Configuration de publication introuvable : {path}',
    'release.sitesRequired' => 'Spécifiez au moins un site dans sites de la configuration de publication.',
    'release.siteDirRequired' => 'sites[{idx}].siteDir est obligatoire.',
    'release.siteConfigNotFound' => 'Fichier de configuration du site introuvable : {path}',
    'release.duplicateSiteId' => 'ID de site cible en double : {id}',
    'release.duplicateDefaultSite' => 'Plusieurs sites par défaut (default: true) sont spécifiés pour le même hôte : {host}',
    'release.originRequired' => 'Spécifiez origin pour sites[{idx}] (ou server.origin).',
    'release.vendorMissing' => 'vendor/autoload.php introuvable. Exécutez d’abord "composer install --no-dev --optimize-autoloader".',
    'release.outputDedicated' => 'Spécifiez un répertoire de sortie dédié en dehors de la racine source.',
    'release.outputConflictSite' => 'Le répertoire de sortie entre en conflit avec un répertoire de site : {path}',
    'release.outputNotReleaseDir' => 'Refus de vider un répertoire non vide qui n\'est pas un paquet de publication Merge HTML existant : {path}',
    'release.confirmClear' => "Vider et recréer le répertoire de sortie existant ? '{path}'",
    'release.start' => '***** début de publication ({name}) *****',
    'release.serverFileMissing' => 'Fichier serveur requis introuvable : {path}',
    'release.copyFailed' => 'Impossible de copier le fichier : {path}',
    'release.invalidIdentifier' => 'Identifiant {label} invalide : {value}',
    'release.invalidOriginUrl' => 'URL {label} invalide (http/https avec hôte requis) : {origin}',
    'release.removeDirFailed' => 'Impossible de supprimer le répertoire : {path}',
    'release.removeFileFailed' => 'Impossible de supprimer le fichier : {path}',

    'serve.siteOnlyOnce' => '--site ne peut être spécifié qu’une seule fois. Spécifiez un dossier parent pour plusieurs sites.',
    'serve.siteRequiresDir' => '--site requiert un chemin de répertoire.',
    'serve.hostRequired' => '--host requiert un nom d’hôte.',
    'serve.portRange' => '--port requiert un numéro de port entre 1 et 65535.',
    'serve.unknownOption' => 'Option inconnue pour serve : {arg}',
    'serve.noSitesFound' => 'Aucun site cible (conf/mghsite.json) trouvé : {hint}',
    'serve.invalidPort' => 'Numéro de port invalide : {value}',
    'serve.portOutOfRange' => 'Le numéro de port doit être compris entre 1 et 65535 : {value}',
    'serve.start' => '***** démarrage de mghserver *****',
    'serve.listening' => 'Écoute sur {url}',
    'serve.sitesHeader' => 'Sites :',
    'serve.disabled' => '(désactivé)',
    'serve.routerMissing' => 'Fichier d’entrée mghserver introuvable : {path}',
    'serve.stopHint' => 'Appuyez sur Ctrl+C pour arrêter.',
    'serve.startFailed' => 'Échec du démarrage de mghserver.',
];
