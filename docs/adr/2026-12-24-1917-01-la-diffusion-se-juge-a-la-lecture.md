# ADR — #1917 : la Diffusion de l'enseignant décide qui revoit un enregistrement, et se juge à la lecture

- **Date** : 2026-12-24
- **Statut** : accepté (ARRÊT 1 validé le 24/12)
- **Issue** : lms_backend#1917 (PR-1 du découpage)
- **Lié** : #716 (le consentement précède l'enregistrement), front#859 (les libellés), lms#1918 (le supradmin)

## Contexte

Le consentement visio a trois cases : Captation, Diffusion, Réutilisation. Elles sont déposées ensemble, pour le
COMPTE et non pour une séance (`VisioConsentService::record`, `seance: null`), en ajout seul (`Consent`). Seule la
Captation de l'enseignant avait un effet : `SeanceRecordingControlService::start` refuse l'enregistrement sans elle.

La Diffusion (« Autoriser la diffusion de cet enregistrement aux participants du cours ») n'était lue par aucun
code. Une vidéo devient un chapitre de la leçon de la classe (`SeanceRecordingAttachmentResolver`), et tout élève de
la classe la voyait, ainsi que l'adresse du fichier dans le statut de l'enregistrement
(`SeanceRecording::toRecordingPayload`, `url`).

Décision du user (24/12) : faire appliquer chaque case.

## Décision

1. **Le lanceur.** Le consentement qui compte est celui du compte qui a démarré l'enregistrement, désormais
   consigné : `seance_recordings.started_by_user_id`, écrit par `SeanceRecordingControlService::openRecording`. La
   migration `2026_12_24_100000` reprend les enregistrements déjà faits : l'acteur de `visio_recording_start` dans le
   journal d'audit, à défaut le responsable de la séance (`ResponsableDeSeance::idDe`).
2. **La règle, une seule** : `DiffusionDesEnregistrements`. Un chapitre qu'une ligne `seance_recordings` référence
   (le dernier enregistrement du chapitre fait foi) est diffusé quand son lanceur a accordé la Diffusion. Sinon il
   n'est visible que :
   - de la gestion de l'école (admin, coordinateur), responsable du traitement ;
   - de son lanceur.
   Le supradmin garde la vue qu'il a ailleurs : lms#1918 en décide.
3. **Partout où un élève atteint la vidéo** :
   - la lecture (`ChapterReadGate::lecture`, donc la vidéo signée, l'original, le quiz, la progression d'un
     chapitre) rend 404, comme toute ressource qu'on ne lit pas ;
   - la liste des chapitres d'une leçon ne la contient plus ;
   - l'ordre de passage la saute (`ChapterAccessGate`), sinon l'élève resterait bloqué derrière elle ;
   - la progression ne la compte plus (`LessonChapterProgressCalculator`) ;
   - le décrochage ne la compte plus (`ChapitresNonOuverts`) ;
   - le statut de l'enregistrement ne donne plus son adresse.
   Depuis la Réutilisation (point 6), la règle dépend de l'élève : l'ordre de passage, la progression et le
   décrochage la lisent pour CHAQUE élève (`masquesPour`, `masquesParCompte` pour une classe en une passe).
4. **La Diffusion se juge à la LECTURE**, à l'instant présent (`RecordingConsentGuard::grantedByAccount`). Un retrait
   masque une vidéo déjà faite, un nouvel accord la rend. Chaque visionnage est un nouvel usage de la donnée. Un
   retrait qui n'agirait que sur les enregistrements futurs laisserait « peut être retiré »
   (`docs/conformite-loi-2013-450.md` §3) sans effet sur ce qui existe. La Captation, elle, se juge au démarrage :
   un retrait ne rend pas illicite le fichier déjà fait et ne l'efface pas.
5. **Aucune Diffusion lisible = non diffusé.** Sans lanceur connu, ou sans aucun dépôt de Diffusion, la vidéo reste
   cachée aux élèves. C'est la règle du consentement (#716) : son absence vaut refus.
6. **La Réutilisation (PR-2, décision du user du 24/12).** Avec la Diffusion mais sans Réutilisation du lanceur,
   la vidéo n'est montrée qu'aux élèves PRÉSENTS dans la classe le jour du cours : arrivés ce jour-là ou avant. Avec
   la Réutilisation, aussi à ceux arrivés après. Mêmes points d'application, même jugement à la lecture.
   - Le **jour du cours** : `seances.date_seance`, à défaut le jour du démarrage de l'enregistrement.
   - Le **jour d'arrivée** (`ArriveeDansLaClasse`), par la porte de `CompositeEnrollmentSource` : le pivot local
     d'abord (`date_inscription`, à défaut la création de la ligne), sinon le miroir KLASSCI (`user_classes`).
   - **KLASSCI : la PREMIÈRE synchronisation** (`user_classes.created_at`), pas `synced_at`, que
     `StudentClassSynchronizer::remplacerLaClasse` réécrit à chaque connexion. Avec `synced_at`, un élève présent
     au cours paraîtrait arrivé après dès sa connexion suivante. **Limite acceptée par le user** : KLASSCI ne
     transmet pas la date d'inscription. Un élève inscrit avant le cours mais synchronisé pour la première fois
     après paraît arrivé après, et ne voit la vidéo que si la Réutilisation est accordée.
   - **Arrivée inconnue = pas présent** (règle prudente). Aucune ligne, ou aucune date sur la ligne : rien ne prouve
     la présence au cours, et la vidéo ne sort pas sans la Réutilisation du lanceur. C'est la règle du point 5
     appliquée à la présence. Les deux replis (création de la ligne, première synchronisation) sont des bornes
     hautes : une ligne n'est jamais écrite avant l'arrivée qu'elle constate. Ils ne font jamais paraître un élève
     présent plus tôt qu'il ne l'était.
7. **L'apprenant entendu (PR-3, décision du user du 24/12).** Pendant l'enregistrement, les micros des apprenants
   sont coupés d'office par le client du modérateur (modération audio de Jitsi, front). Le modérateur ne rend la
   parole qu'à un apprenant qui a accordé sa Captation ET sa Diffusion : `IntervenantsDeLEnregistrement` le vérifie
   (`POST /lms/seances/{id}/recording/intervenants`, 422 `captation_absente` ou `diffusion_absente`, 409 hors
   enregistrement, 422 `hors_de_la_visio`). Il consigne alors l'apprenant dans `seance_recording_intervenants`.
   - Le modérateur est celui du jeton de la salle (`VisioActorAuthorization::canManage` : l'enseignant de la
     séance, la gestion). Il lit la Captation et la Diffusion des apprenants connectés
     (`GET …/recording/intervenants`).
   - Les retraits d'un intervenant comptent comme ceux du lanceur (`ReglesDesEnregistrements`). Sa Diffusion
     retirée masque la vidéo au groupe. Sa Réutilisation absente ou retirée la masque aux élèves arrivés après le
     cours. La gestion et le lanceur voient toujours.
   - Le serveur ne peut pas empêcher un modérateur de rendre la parole depuis le menu natif de Jitsi sans passer
     par cette route : l'application est celle de l'écran du modérateur (front). Déclaré.
8. **La politique servie au front (PR-5).** Le statut de l'enregistrement (`GET`, `start`, `stop`) sert la
   politique de `config/visio.php` et ses consignes pour la durée de l'enregistrement (`PolitiqueDeCaptation`) :
   `couper_micros_apprenants` et `couper_cameras_apprenants` (modération Jitsi), et `enregistreur_suit_l_enseignant`
   (`setFollowMe` avec `recorderOnly`). Rien n'est en dur côté front : changer la configuration change les consignes.
   Au seul modérateur, il sert aussi `apprenants_pouvant_parler` (Captation et Diffusion des présents). Tout autre
   lecteur reçoit `null` : un apprenant ne lit pas le consentement de ses camarades.

## Conséquences et limites, déclarées

- **Un lien déjà signé reste valable jusqu'à son expiration** (4 h, `RecordingVideoService::TTL_HOURS`). La route du
  fichier n'est pas authentifiée : l'autorisation se fait à l'émission. Un retrait arrête l'émission de nouveaux
  liens, pas un lien émis juste avant.
- **Le temps passé n'est pas retiré** (`ChapterTimeRecorder::chapterIdsOf`) : c'est un fait, compté avant le retrait.
  Le pourcentage, lui, ne compte plus la vidéo.
- **Le consentement porte sur le compte** : un refus de Diffusion vaut pour tous les enregistrements de ce lanceur.
  Les libellés du front disent « de cette séance » : front#859 les reprend.
- **Entre le rattachement du chapitre et l'écriture de `chapter_id`** (`ProcessSeanceRecordingReady`, hors de la
  transaction du rattachement), le chapitre n'est pas encore un enregistrement gouverné. Si cette écriture échoue,
  il le reste. Dette tracée : rattacher et lier dans la même transaction.
- Un chapitre `jibri` sans ligne `seance_recordings` (téléversé, ou rattaché à la main) n'est pas gouverné ici.
