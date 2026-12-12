# Actualités programmées

`programmees.json` : actualités **déjà vérifiées** par la grande recherche du dimanche (tâche Claude hebdomadaire), en attente de leur heure de publication.

- Chaque entrée = une actualité au format du site (`d, dl, sc, th, tag, (urg), t, s, x, tip, src`) + `prevu` (« AAAA-MM-JJTHH:MM », heure de Paris = date de publication) + `ajoute_le` + `verif`.
- Le workflow GitHub « Publier les actualités programmées » (`.github/workflows/publier-actualites.yml`, **sans Claude, gratuit**) tourne chaque jour vers 8h et 16h (Paris) : il insère dans `source/gouyerian-tech.html` les entrées dont `prevu` est passé (script `outils/publier_programmees.py`), les retire du fichier, puis relance « Publier le site ».
- `x` (« actualité complète ») : analyse originale en HTML (`<h2>`, `<p>`, `<ul>`), au moins 300 mots, qui explique ce que l'actualité change pour les clients. Seules les actualités avec un `x` d'au moins 300 mots sont indexées par Google et portent des annonces AdSense ; les autres restent visibles mais en « noindex ».
- Objectif : 1 publication par jour (au plus 2), ≈ 7 à 10 par semaine, toutes « complètes ». Limite du site : 50 actualités.
- Publier à la main : onglet Actions → « Publier les actualités programmées » → Run workflow.
- Ce dossier n'est pas publié sur le site.
