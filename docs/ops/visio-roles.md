# Les rôles dans une salle visio : qui est modérateur

> #1884. Ce qui décide du rôle d'un participant dans une salle Jitsi, pourquoi tout le monde y
> était modérateur, et la configuration qui corrige.
> Complète [VISIO_DEPLOIEMENT.md](../VISIO_DEPLOIEMENT.md).

## Ce qui doit tenir

Seuls l'enseignant propriétaire de la séance et la gestion de l'école (coordinateur, admin) **qui a
accordé sa Captation** sont modérateurs (#1926). Un élève est simple participant : il ne peut ni
expulser, ni couper un micro, ni lancer ou arrêter un enregistrement. La gestion sans Captation est
traitée comme un apprenant : simple participant, coupée par la modération des micros pendant
l'enregistrement.

## Qui décide, et dans quel ordre

1. **Le LMS** signe le jeton d'entrée (`VisioAccessTokenIssuer`). Le claim
   `context.user.moderator` vaut `"true"` seulement si `StatutDeModerateur::modere` le dit,
   c'est-à-dire pour l'enseignant propriétaire, ou pour la gestion de l'école qui a accordé sa
   Captation (#1926). Sinon il vaut `"false"`. Pourquoi par le jeton : un modérateur se rallume
   toujours (jicofo `stable/jitsi-meet_11146`, `JitsiMeetConferenceImpl.java:1647-1652`), et l'API
   IFrame ne retire jamais le rôle. La Captation est lue à l'entrée : un changement en cours de
   séance prend effet à l'entrée suivante (limite déclarée). La gestion avec Captation présente
   pendant un enregistrement en est consignée intervenante (`GestionIntervenante`, règles de #1922).
   Donner la parole (`POST …/recording/intervenants`) suit le même statut : la gestion sans Captation
   est refusée (403, `moderateur_sans_captation`). Le droit d'enregistrer rendu à l'interface (`can_manage_recording`) est une autre question
   (#1918) : il suit `recording/start` (`SeanceRecordingAccessService::canControl`), donc l'enseignant
   propriétaire seul. La gestion de l'école modère la salle sans lancer l'enregistrement.
   La réponse de `/join` rend aussi le statut de modérateur à part, `is_moderator` (front#903) : même
   source que le claim, rendu même sans jeton. Le front le lit pour la modération en salle.
   Garde : `tests/Feature/LMS/Visio/RoleDansLaSalleEcoleAutonomeTest.php`,
   `JoinVisioAccessTokenTest.php`, `LeStatutDeModerateurEstExpliciteTest.php` et
   `LaGestionAvecCaptationEstIntervenanteTest.php`.
2. **Prosody** vérifie le jeton (`token_verification`). Le module `token_affiliation` pose
   l'affiliation avant l'entrée (`muc-occupant-pre-join`) : `owner` si `moderator` vaut
   `"true"`, sinon `member`.
3. **Jicofo** peut ensuite PROMOUVOIR des participants. C'est là qu'était le défaut.

## Le défaut constaté (test de bout en bout du 12/12/2026)

La vignette d'un élève portait l'insigne [M], comme celle de l'enseignant. Son jeton disait
pourtant `"false"`.

Cause, lue dans jicofo `stable/jitsi-meet_11146` (images `stable-11146-2`) :

- `JitsiMeetConferenceImpl.java:616-628` : si l'authentification de jicofo est active, la salle
  est gérée par `AuthenticationRoleManager`. Sinon, et si `enable-auto-owner` est vrai, par
  `AutoOwnerRoleManager`.
- `ChatRoomRoleManager.kt:116` : `AuthenticationRoleManager` « grants ownership to all
  authenticated users ». Il le fait à l'entrée de chaque membre qui a une session
  d'authentification (`memberJoined`, :158-163).
- En mode JWT, jicofo ouvre une session pour tout JID du domaine `login-url`
  (`XMPPDomainAuthAuthority.verifyJid`). Le gabarit docker écrit `login-url = "meet.jitsi"`,
  c'est-à-dire le domaine de TOUT porteur de jeton. Chaque participant devient donc owner.
- Mesure en production : « Authenticated jid: <élève>@meet.jitsi » à 17:53:48.677, 0,4 s avant
  son entrée. L'octroi lui-même n'est journalisé qu'en DEBUG (`ChatRoomImpl.kt:458`), d'où
  l'absence de toute ligne « grant ».

### Conséquence sur l'enregistrement

`BaseJibri.kt:148-153` et `:183-191` : avec `enable-moderator-checks` (vrai par défaut), jicofo
n'accepte un démarrage ou un arrêt d'enregistrement que d'un participant qui a les droits de
modérateur. Tant que tout le monde est owner, **un élève peut lancer ou arrêter
l'enregistrement** depuis l'interface Jitsi.

## Le correctif : deux variables du service jicofo (`visio-base`, Dokploy)

| Variable | Valeur | Effet |
|---|---|---|
| `JICOFO_ENABLE_AUTH` | `0` | le gabarit n'écrit plus le bloc `authentication` : plus d'`AuthenticationRoleManager` |
| `ENABLE_AUTO_OWNER` | `0` | `enable-auto-owner = false` : plus d'`AutoOwnerRoleManager` |

Les deux sont nécessaires, à poser ensemble. Avec `JICOFO_ENABLE_AUTH=0` seule, la branche
`else if` reprend l'auto-owner. Celui-ci est vrai par défaut (`reference.conf:21`) et
élirait l'élève s'il entre avant l'enseignant.

Sources dans le gabarit docker `stable-11146-2` :
- `jicofo/rootfs/defaults/jicofo.conf` lignes 3, 49 et 166 ;
- le `docker-compose.yml` OFFICIEL les relaie au conteneur (`:377` et `:395`). Celui de
  `visio-base` ne le fait pas : voir « Déployer ».

Ce qui ne change pas :
- prosody garde `ENABLE_AUTH=1`, `AUTH_TYPE=jwt` et `ENABLE_GUESTS=0`. Sans jeton valide,
  personne n'entre, et le claim `room` borne chaque jeton à sa séance ;
- qui peut ouvrir la conférence. Aujourd'hui déjà, tout porteur de jeton est « authentifié »
  pour jicofo, donc un élève pouvait déjà l'ouvrir (`ConferenceIqHandler.kt:212-219`) ;
- l'enregistrement par le LMS. Le client de l'enseignant le démarre (modérateur par son jeton),
  et `ops/visio/finalize-recording.sh` ne parle qu'au webhook du LMS.

Après le correctif, le rôle ne vient plus que du jeton signé par le LMS.

## Déployer

1. Dokploy → `visio-base` → **le fichier compose** : ajouter les deux lignes au bloc
   `environment:` du service **jicofo** :

   ```yaml
         - JICOFO_ENABLE_AUTH=0
         - ENABLE_AUTO_OWNER=0
   ```

   ⚠️ **L'onglet Environment ne suffit pas.** Le compose de `visio-base` écrit l'environnement
   de jicofo EN DUR (lignes 134-142 le 12/12/2026) et ne relaie pas ces deux variables. Posées
   seulement dans le `.env`, elles n'atteignent pas le conteneur. Constaté le 12/12 : un premier
   Deploy avec les variables dans l'onglet Environment n'a rien changé.
2. **Deploy**. ⚠️ Le Deploy recrée les conteneurs et **coupe les réunions en cours** : le faire
   hors des heures de cours. Un simple *Save* ne change rien.
3. Vérifier la configuration effective (lecture seule) :

   ```bash
   J=$(docker ps --format '{{.Names}}' | grep -i jicofo | head -1)
   docker exec "$J" sh -c 'grep -n -E "authentication|enable-auto-owner" /run/jicofo/config/jicofo.conf'
   # attendu : aucun bloc authentication ; enable-auto-owner = false
   ```

## La preuve en salle (comptes de test, observation seule)

| Scénario | Avant | Après |
|---|---|---|
| L'enseignant entre, puis l'élève | l'élève porte [M] | l'élève sans [M], l'enseignant avec [M] |
| L'élève entre AVANT l'enseignant | l'élève porte [M] | l'élève sans [M] |
| Journal jicofo à l'entrée de l'élève | « Authenticated jid: …@meet.jitsi » | aucune ligne « Authenticated jid » |
| L'élève cherche « Démarrer l'enregistrement » | proposé, et accepté | absent du menu ; une demande forcée est refusée (`not_allowed`) |

## Retour arrière

Retirer les deux lignes du bloc `environment:` de jicofo dans le compose de `visio-base`, puis
**Deploy**. Le Deploy coupe là aussi les
réunions en cours. Le retour rétablit le défaut : tout porteur de jeton redevient modérateur.
