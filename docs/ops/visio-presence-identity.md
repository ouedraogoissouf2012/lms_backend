# Relier un participant Jitsi à son compte LMS : `presence_identity`

> #1925 (suite de #1917, front#897). Le réglage que l'exploitation applique sur le serveur visio pour que le LMS
> sache quel participant d'une salle correspond à quel compte, et l'ordre à respecter.
> Complète [visio-roles.md](visio-roles.md) et [VISIO_DEPLOIEMENT.md](../VISIO_DEPLOIEMENT.md).

## À quoi il sert

« Donner la parole » (front#897) vérifie et consigne côté serveur, puis doit activer le micro du **bon**
participant (`askToUnmute(participantId)`). Le front ne connaît pas encore l'identité des participants Jitsi :
`getRoomsInfo()` ne la rend que si prosody charge le module `presence_identity`, absent du gabarit docker.

Le LMS signe désormais `context.user.id` dans le jeton d'entrée (`VisioAccessTokenIssuer`). Ce claim contient
l'id du compte, en chaîne. Une fois `presence_identity` chargé, chaque présence porte cet id, et le front peut
relier un participant à un compte.

## L'ordre à respecter

1. **D'abord**, déployer le LMS qui signe le jeton **sans e-mail** (#1925).
2. **Ensuite seulement**, activer `presence_identity` sur prosody.

### Pourquoi cet ordre

`presence_identity` recopie **toutes** les clés de `context.user` dans l'élément `<identity><user>` de **chaque**
présence, et toute la salle reçoit ces présences. Source : jitsi-meet `resources/prosody-plugins/util.lib.lua`,
fonction `update_presence_identity`, lignes 501 à 511 (master `33a804489a`, lu le 24/12/2026).

Avant #1925, le jeton portait l'e-mail du compte. Activer le module avec cet ancien jeton aurait envoyé l'e-mail
de chaque apprenant à tous ses camarades et à l'enseignant. Le nouveau jeton ne porte que `name`, `id` et
`moderator`, ce qui est garanti par `tests/Unit/Services/Visio/VisioAccessTokenIssuerTest.php`
(`test_the_email_is_never_in_the_token`).

Pour vérifier qu'un jeton est sûr avant d'activer le module, décodez le segment du milieu d'un `visio_token`
rendu par `POST /api/lms/seances/{id}/join`. `context.user` ne doit contenir **aucune** clé `email`.

## Le réglage (exploitation, sur le serveur visio)

> Appliqué sur notre serveur le 25/12/2026 à 17:00Z (lms#1935). Image prosody `stable-11146-2`.

Image docker-jitsi-meet : la variable d'environnement `XMPP_MODULES` ajoute des modules au `modules_enabled` du
`VirtualHost` principal, celui où le jeton est vérifié et où `session.jitsi_meet_context_user` est posé. Source :
docker-jitsi-meet `prosody/rootfs/defaults/conf.d/jitsi-meet.cfg.lua`, lignes 194 à 196 au tag `stable-11146-2`
(le même gabarit l'ajoute au `VirtualHost` des invités, lignes 245 à 247, quand il existe ; sans jeton, le module
n'y écrit rien). Les tests de jitsi-meet chargent le module au même endroit
(`tests/prosody/docker/cfg/virtualhosts.cfg.lua`, `VirtualHost "hs256.localhost"`).

Sur notre serveur, les variables de prosody sont écrites **dans le compose Dokploy**, pas dans un `.env`. Le
conteneur régénère sa configuration à chaque démarrage, à partir de ces variables, dans
`/run/prosody/config/conf.d/jitsi-meet.cfg.lua` (script `prosody/rootfs/etc/s6-overlay/scripts/config`, ligne
59). Modifier ce fichier à la main ne servirait à rien : il est réécrit au démarrage suivant.

1. Dans Dokploy, ouvrez le compose `lms-visiobase-znf6fe`.
2. Sous le service `prosody`, rubrique `environment`, ajoutez la ligne `- XMPP_MODULES=presence_identity`. Si
   `XMPP_MODULES` existe déjà, ajoutez `presence_identity` à sa liste, séparé par une virgule, en gardant les
   modules déjà listés.
3. Enregistrez, puis cliquez sur **Deploy**. Le redéploiement coupe la visio pendant **environ une minute** :
   choisissez un moment sans séance en cours.
4. Contrôle du chargement, en lecture seule, dans le conteneur prosody (terminal du service dans Dokploy) :
   `grep -n presence_identity /run/prosody/config/conf.d/jitsi-meet.cfg.lua` doit afficher le module dans le
   `modules_enabled` du `VirtualHost` principal. Le système de fichiers du conteneur est en lecture seule et
   `/config` y est vide : c'est bien `/run/prosody/config` qu'il faut lire.
5. Contrôle de bout en bout, en lecture seule : dans une salle de test à deux comptes, `getRoomsInfo()` (IFrame
   API) rend, pour le participant **distant**, un `userContext.id` égal à l'id du compte LMS, en chaîne.
   `participants[].id` reste l'identifiant Jitsi du participant, pas celui du compte. Aucun `userContext` ne
   porte d'e-mail. Le participant local ne prouve rien : son `userContext` vient de son propre jeton, avec ou
   sans le module. Source : jitsi-meet `react/features/breakout-rooms/functions.ts` (`getRoomsInfo`) et
   `react/features/base/conference/functions.ts` (`userContext: user.getIdentity()?.user`), tag
   `stable/jitsi-meet_11146`.

Le LMS n'écrit jamais sur le serveur visio. Ce réglage appartient à l'exploitation.

## Limite acceptée

L'**id interne du compte** devient visible de tous les participants de la salle, dans leurs présences. C'est le
prix du lien entre participant et compte. Cet id est un entier, sans donnée personnelle ; aucun accès ne
s'obtient avec lui seul, puisque toute action du LMS exige le jeton de session du compte.

## Revenir en arrière

Dans le compose Dokploy `lms-visiobase-znf6fe`, retirez `presence_identity` de `XMPP_MODULES` (ou la ligne
entière s'il était seul), puis **Deploy**, avec la même coupure d'environ une minute. Le contrôle de l'étape 4
ne doit plus trouver le module. Le jeton peut garder `context.user.id` : sans le module, il ne sort pas de la
session prosody.

> Versée dans le dépôt par lms#1932 (25/12/2026) : la règle `*.md` du `.gitignore` l'avait écartée lors de #1927.
