<?php

use App\Http\Controllers\API\ActivationController;
use App\Http\Controllers\API\AdminController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\ConfigurationController;
use App\Http\Controllers\API\InscriptionParCodeController;
use App\Http\Controllers\API\InstitutionDirectoryController;
use App\Http\Controllers\API\IntegrationController;
use App\Http\Controllers\API\LienDActivationController;
use App\Http\Controllers\API\LMS\LMSDocumentsController;
use App\Http\Controllers\API\MonCompteController;
use App\Http\Controllers\API\MotDePasseDuCompteController;
use App\Http\Controllers\API\PasswordResetController;
use App\Http\Controllers\API\Proxy\ProxyAcademicController;
use App\Http\Controllers\API\Proxy\ProxyDashboardController;
use App\Http\Controllers\API\Proxy\ProxyOrganisationController;
use App\Http\Controllers\API\RejoindreParCodeController;
use App\Http\Controllers\API\SchoolRegistrationRequestController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Route de test (publique)
Route::get('/ping', function () {
    return response()->json([
        'success' => true,
        'message' => 'LMS KLASSCI Backend API is running!',
        'timestamp' => now()->toIso8601String(),
        'version' => '1.0.0',
    ]);
});

// Liste des institutions actives (public, pour sélecteur sur page login)
Route::get('/institutions/active', [InstitutionDirectoryController::class, 'active'])->middleware('plateforme');

// ============================================
// INSTITUTION - Informations sur l'institution courante
// ============================================
Route::get('/institution/current', [InstitutionDirectoryController::class, 'current'])->middleware('plateforme');

// ============================================
// OUVERTURE D'ECOLE - Demande publique (#803, ADR-803-01)
// ============================================
// SEULE ecriture non authentifiee du systeme. Elle n'ecrit qu'une ligne inerte
// hors multi-tenant : ni compte, ni tenant, ni slug reserve. Pas d'en-tete
// `institution.header` — il n'y a pas encore d'etablissement a resoudre, et
// l'exiger rendrait la route inatteignable pour celui a qui elle est destinee.
//
// 5 requetes/minute/IP, aligne sur /forgot-password : un formulaire rempli a la
// main n'en demande pas davantage, et le verrou humain (validation par le
// supradmin) reste le filtre principal faute de canal de courriel pour
// verifier une adresse.
Route::post('/school-requests', [SchoolRegistrationRequestController::class, 'store'])
    ->middleware('throttle:school-requests');

// ============================================
// ACTIVATION DE COMPTE - anonyme par nature (#803, ADR-803-02)
// ============================================
// Celui qui active n'a precisement pas encore de quoi s'authentifier : le jeton
// EST l'autorisation. Il est a usage unique et expirant, et le produit n'ayant
// aucun canal de courriel, il circule hors bande.
//
// 5/min/IP : le jeton fait 64 caracteres aleatoires, le forcer n'a aucun sens,
// mais un endpoint anonyme sans borne reste une porte ouverte.
// ============================================
// INSCRIPTION PAR CODE - anonyme par nature (#846, ADR-803-03)
// ============================================
// La troisieme porte : l apprenant s inscrit lui-meme. L import suppose que
// l ecole detienne deja la liste ; c est faux d un formateur qui diffuse son
// code par WhatsApp, le cas d usage central du monde autonome.
//
// `institution.header` : le code n est unique QUE par etablissement, donc une
// requete qui ne porterait que le code serait ambigue entre deux ecoles — et
// inscrirait au mauvais endroit. `ResolveInstitution` pose le tenant depuis
// l en-tete en priorite 2.
//
// Seau NOMME et non un throttle anonyme (N,M) : le seau par defaut est `domaine|ip` sans
// chemin, donc partage avec /auth/login. Deux bornes, dont une JOURNALIERE
// globale : la borne par IP seule ne freine pas une enumeration repartie, et un
// code fait six caracteres. L ADR qualifie nommement cet endpoint
// d endpoint d enumeration.
Route::post('/inscriptions', [InscriptionParCodeController::class, 'store'])
    ->middleware(['institution.header', 'throttle:inscriptions']);

// La MEME porte, authentifiee (#885). La precedente refuse tout compte existant
// — une adresse n y prouve rien — et renvoie l apprenant ici : « Connectez-vous
// pour rejoindre cette classe ». Meme code, meme resolution, meme service.
//
// Pas d `institution.header` : l etablissement vient du COMPTE. Un en-tete
// laisserait rejoindre une classe d une ecole qui ne connait pas l apprenant.
//
// Seau compte PAR APPRENANT : le jour de la rentree, une classe entiere rejoint
// depuis le wifi de l ecole, derriere une seule IP.
Route::post('/me/inscriptions', [RejoindreParCodeController::class, 'store'])
    ->middleware(['auth:sanctum', 'klassci.sync', 'permission:inscription.rejoindre', 'throttle:rejoindre-classe']);

// #1662 : verifier un document de scolarite par son code. PUBLIQUE : elle ne rend que ce qui est imprime
// sur le document ; un code inconnu et un code mal forme recoivent la meme reponse. Seau NOMME.
Route::get('/documents/verification/{code}', [LMSDocumentsController::class, 'verifier'])
    ->middleware('throttle:verification-documents');

Route::post('/activation', [ActivationController::class, 'store'])
    ->middleware('throttle:activation');
// #1883 : l'aperçu de la page d'activation (école et rôle), jeton dans le CORPS : une URL finit dans les journaux
// d'accès. Ne consomme pas le jeton. Seau NOMMÉ, distinct de celui de l'activation : lire l'aperçu ne coûte pas un essai.
Route::post('/activation/apercu', [ActivationController::class, 'apercu'])
    ->middleware('throttle:activation-apercu');

// ============================================
// AUTHENTIFICATION - Routes publiques
// ============================================
Route::prefix('auth')->group(function () {
    // Login: 10 attempts/minute/IP — aligned with Auth0 / Cloudflare defaults
    // for login endpoints (cf. OWASP Authentication Cheat Sheet: 3-10 attempts
    // before lockout). Reduces brute-force throughput by 83% vs. previous 60/min
    // while still tolerating legitimate retries (humans rarely need more than
    // 5-6 attempts to type their password correctly).
    //
    // Future hardening (post-CI security pipeline): switch to a named
    // RateLimiter::for('login') with composite key (IP + username) + exponential
    // backoff to defeat credential stuffing distributed across IPs.
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:connexion');
    Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])
        ->middleware(['institution.header', 'throttle:mot-de-passe']);
    // #1306 : plus de `/reset-password`. Le lien de réinitialisation est le jeton
    // d'activation (#808), consommé par `POST /activation`.
});

// ============================================
// AUTHENTIFICATION - Routes protégées
// ============================================
Route::prefix('auth')->middleware(['auth:sanctum', 'plateforme'])->group(function () {
    // Ouvertes à tout compte authentifié, même sans établissement (#972) : lire
    // son compte, révoquer son propre jeton.
    Route::get('/me', [AuthController::class, 'me'])->middleware('tout.compte');
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('tout.compte');
    // #1667 : le compte connecté change SON mot de passe et SON profil (nom, téléphone). Ouvertes à tout compte,
    // même sans établissement (le supradmin de plateforme a un compte local) ; la source du compte décide.
    Route::put('/me/password', [MonCompteController::class, 'changerMotDePasse'])
        ->middleware(['tout.compte', 'throttle:mot-de-passe-change']);
    Route::patch('/me', [MonCompteController::class, 'modifierProfil'])
        ->middleware(['tout.compte', 'throttle:profil-modifie']);
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::get('/check', [AuthController::class, 'check']);
});

// ============================================
// PROXY KLASSCI - Test de connexion (SÉCURISÉ)
// ============================================
Route::prefix('proxy')
    ->middleware(['auth:sanctum', 'klassci.sync', 'permission:klassci.tester_connexion', 'throttle:proxy'])
    ->group(function () {
        // Test de connexion KLASSCI — réservé aux admins
        Route::get('/test-connection', [ProxyOrganisationController::class, 'testConnection'])->middleware('plateforme');
    });

// ============================================
// PROXY KLASSCI - Données organisationnelles (SÉCURISÉ)
// Routes authentifiées pour tous les rôles
// ============================================
Route::prefix('proxy')
    ->middleware(['auth:sanctum', 'klassci.sync', 'throttle:proxy'])
    ->group(function () {
        // Structure organisationnelle
        Route::get('/structure', [ProxyOrganisationController::class, 'structure']);
        Route::get('/filieres', [ProxyOrganisationController::class, 'filieres']);
        Route::get('/niveaux-etudes', [ProxyOrganisationController::class, 'niveauxEtudes']);

        // Classes et étudiants
        Route::get('/classes', [ProxyOrganisationController::class, 'classes']);
        // Réservé au personnel (GHSA-gg7j) : le LMS ne délègue plus à KLASSCI le
        // soin de refuser un élève — c'est le point 4 de #617, resté ouvert.
        Route::get('/classes/{id}/etudiants', [ProxyOrganisationController::class, 'etudiants'])
            ->middleware('permission:referentiel.consulter');

        // Matières et enseignants
        Route::get('/matieres', [ProxyOrganisationController::class, 'matieres']);
        Route::get('/matieres/{id}', [ProxyOrganisationController::class, 'matiereDetails']);
        Route::get('/enseignants', [ProxyOrganisationController::class, 'enseignants']);

        // Emploi du temps
        Route::get('/emploi-temps', [ProxyAcademicController::class, 'emploiTemps']);

        // Évaluations - Lecture
        Route::get('/evaluations', [ProxyAcademicController::class, 'evaluations']);
    });

// ============================================
// PROXY KLASSCI - Routes ENSEIGNANTS uniquement
// ============================================
Route::prefix('proxy')
    ->middleware(['auth:sanctum', 'klassci.sync', 'permission:notes.saisir', 'throttle:proxy-write'])
    ->group(function () {

        // Sauvegarder les notes (Enseignants/Coordinateurs uniquement)
        Route::post('/evaluations/{id}/notes', [ProxyAcademicController::class, 'saveNotes']);

        // Sauvegarder les présences (Enseignants/Coordinateurs uniquement)
        Route::post('/cours/{id}/presences', [ProxyAcademicController::class, 'savePresences']);

        // Mettre à jour statut cours (Enseignants/Coordinateurs uniquement)
        Route::put('/cours/{id}/statut', [ProxyAcademicController::class, 'updateCoursStatut']);
    });

// ============================================
// ADMIN - Gestion des utilisateurs et configuration
// ============================================
Route::middleware(['auth:sanctum', 'klassci.sync', 'permission:comptes.gerer'])->group(function () {
    Route::post('users', [AdminController::class, 'createUser']);
    Route::put('users/{user}', [AdminController::class, 'updateUser']);
    Route::delete('users/{user}', [AdminController::class, 'deleteUser']);
    // #1275 : l'admin et le superAdmin seuls (le coordinateur, qui gère les comptes, est
    // refusé : définir un mot de passe, c'est pouvoir se connecter à la place du compte).
    Route::put('users/{user}/password', [MotDePasseDuCompteController::class, 'definir'])
        ->middleware(['permission:comptes.mot_de_passe', 'throttle:mot-de-passe-defini']);
    // #1883 : renvoyer le lien d'activation d'un compte en attente (l'ancien lien cesse de valoir).
    Route::post('users/{user}/activation-link', [LienDActivationController::class, 'renvoyer'])
        ->middleware('throttle:lien-activation-renvoye');
});

// ============================================
// CONFIGURATION - Gestion de la configuration système
// ============================================
Route::middleware(['auth:sanctum', 'klassci.sync', 'permission:ecole.configuration', 'plateforme'])->group(function () {
    Route::get('configuration', [ConfigurationController::class, 'get'])
        ->middleware('throttle:configuration-lecture');
    Route::put('configuration', [ConfigurationController::class, 'update']);
    Route::delete('configuration', [ConfigurationController::class, 'delete']);
});

// ============================================
// INTEGRATIONS - Services tiers
// ============================================
Route::middleware(['auth:sanctum', 'klassci.sync', 'permission:ecole.integrations', 'plateforme'])->prefix('integrations')->group(function () {
    Route::post('connect', [IntegrationController::class, 'connect']);
    Route::post('authorize', [IntegrationController::class, 'authorize']);
    Route::post('test', [IntegrationController::class, 'testConnection']);
    Route::post('disconnect', [IntegrationController::class, 'disconnect']);
});

// ============================================
// PROXY KLASSCI - Routes utilisateur (authentifié via Sanctum)
// Ces routes récupèrent le token KLASSCI depuis la base de données
// ============================================
Route::prefix('proxy')
    ->middleware(['auth:sanctum', 'klassci.sync'])
    ->group(function () {
        // Dashboard étudiant (récupère le token KLASSCI de l'utilisateur)
        Route::get('/me/dashboard', [ProxyDashboardController::class, 'studentDashboard']);

        // Dashboard enseignant (réservé aux enseignants/coordinateurs)
        Route::get('/me/teacher-dashboard', [ProxyDashboardController::class, 'teacherDashboard'])
            ->middleware('permission:enseignement.consulter');
    });

// ============================================
// ROUTE USER PROFILE (Protégée)
// ============================================
Route::middleware(['auth:sanctum', 'plateforme'])->get('/user', function (Request $request) {
    return response()->json([
        'success' => true,
        'data' => $request->user(),
    ]);
});
