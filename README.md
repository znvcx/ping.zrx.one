# ping.zrx.one

Compte les instances et les installations des logiciels libres de zrx.one, avec l'accord de la personne qui les a installés. La page publique montre les totaux.

- Applications web : GameFinder, GiftFinder, ICOD, Learn2Drive, MovieFinder, Solocial. Elles donnent leur nombre de comptes, sauf ICOD.
- Logiciels PC : Auto-Improve Master, Hodag, HWCTRL, RelicBox. Une installation compte pour une.

Pour en ajouter, complète `APPS` en haut de `www/index.php`, et `PC` ou `NO_ACCOUNTS` si besoin. Mets ce fichier en ligne avant de publier l'application : le service refuse un nom qu'il ne connaît pas.

## Mettre en ligne

Il faut PHP 8.1 ou plus, sans base de données ni extension particulière.

1. Copie `www/index.php` à la racine du site `ping.zrx.one`. Sur YunoHost, l'application « My Webapp » avec PHP activé suffit : le fichier va dans son dossier `www/`.
2. Laisse le site accessible aux visiteurs, sans passer par le portail : les instances n'ont pas de compte.
3. PHP doit pouvoir écrire dans ce dossier : il y crée `data/`. Ne supprime pas `data/` lors d'une mise à jour, c'est là que sont les chiffres.
4. Vérifie en ouvrant https://ping.zrx.one/ : la page dit « Aucune instance ne s'est encore déclarée ».

Essai complet depuis un terminal, puis retrait :

    curl https://ping.zrx.one/ -d '{"instance":"00000000-0000-4000-8000-000000000000","app":"moviefinder","version":"0.0.1","comptes":1,"actifs_30j":1}'
    curl https://ping.zrx.one/ -d '{"instance":"00000000-0000-4000-8000-000000000000","retirer":true}'

Chaque commande répond `{"ok":true}`.

## Vie privée

Le service n'écrit aucune adresse IP, et ne garde que l'empreinte du numéro de chaque instance. Le journal d'accès du serveur web, lui, note les adresses IP par défaut. Pour l'éviter, ajoute `access_log off;` à la configuration nginx de ce domaine.

## Limites

Les chiffres sont déclaratifs : quelqu'un peut en envoyer de faux. Un plafond global freine les envois en masse, sans les empêcher.

## Tester

    node --test

## Licence

[MIT](LICENSE)
