#!/bin/sh
# Lance en local les mêmes contrôles que le workflow « Publier le site », avant tout envoi sur GitHub.
# Usage : sh outils/verifier_avant_envoi.sh   (résultat : dernière ligne « PROBLÈMES : 0 » = envoi possible)
set -e
cd "$(dirname "$0")/.."
for f in serveur/api/*.php; do php -l "$f" >/dev/null; done
# Base IONOS : une nouvelle colonne ou table n'est créée que si SCHEMA_VERSION augmente (sinon erreur 500 en ligne)
git fetch -q origin main 2>/dev/null || true
if git cat-file -e origin/main:serveur/api/_lib.php 2>/dev/null; then
  avant=$(git show origin/main:serveur/api/_lib.php | grep -cE "ajouter_colonne\(|CREATE TABLE")
  apres=$(grep -cE "ajouter_colonne\(|CREATE TABLE" serveur/api/_lib.php)
  va=$(git show origin/main:serveur/api/_lib.php | sed -n 's/^const SCHEMA_VERSION = \([0-9]*\).*/\1/p')
  vb=$(sed -n 's/^const SCHEMA_VERSION = \([0-9]*\).*/\1/p' serveur/api/_lib.php)
  if [ "$apres" -gt "$avant" ] && [ "$vb" -le "$va" ]; then echo "ERREUR : nouvelle colonne/table sans hausse de SCHEMA_VERSION ($va) dans _lib.php"; exit 1; fi
fi
python3 outils/gen_illus.py --controle
python3 outils/build.py
python3 outils/test_dist.py
