#!/bin/sh
# Lance en local les mêmes contrôles que le workflow « Publier le site », avant tout envoi sur GitHub.
# Usage : sh outils/verifier_avant_envoi.sh   (résultat : dernière ligne « PROBLÈMES : 0 » = envoi possible)
set -e
cd "$(dirname "$0")/.."
for f in serveur/api/*.php; do php -l "$f" >/dev/null; done
python3 outils/gen_illus.py --controle
python3 outils/build.py
python3 outils/test_dist.py
