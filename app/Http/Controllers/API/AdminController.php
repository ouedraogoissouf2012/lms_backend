<?php

namespace App\Http\Controllers\API;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSchoolMemberOrPlatformRoute;
use App\Http\Presenters\LienRemisEnVue;
use App\Http\Presenters\UserListPresenter;
use App\Http\Requests\CreateUserRequest;
use App\Http\Requests\DeleteUserRequest;
use App\Http\Requests\ListUsersRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Models\User;
use App\Services\User\CreationDeCompte;
use App\Services\User\UserDeletionService;
use App\Services\User\UserListService;
use Illuminate\Http\JsonResponse;

/**
 * AdminController — User management and administration
 *
 * Purpose: Handle admin operations (user CRUD, settings, roles)
 * Authorization Model: coordinateur (create/read/update) + superAdmin (create/read/update/delete)
 * Consideration: All operations are multi-tenant via BelongsToInstitution
 */
class AdminController extends Controller
{
    /**
     * POST /api/users
     * Créer un compte dans l'école de l'acteur (#1625), sans mot de passe (#1883).
     *
     * Le compte naît en attente et reçoit son lien d'activation ({@see CreationDeCompte}). La réponse dit à qui il part
     * et où en est l'envoi ; le lien de secours n'en sort qu'à la règle de {@see LienRemisEnVue}.
     */
    public function createUser(CreateUserRequest $request, CreationDeCompte $creation, LienRemisEnVue $vue): JsonResponse
    {
        // #1181 : le compte naît dans l'établissement de l'ACTEUR, écrit ici et non
        // laissé au tenant. Un acteur sans établissement reçoit un refus propre,
        // jamais l'exception de la règle du modèle.
        $acteur = $request->user();
        if (! $acteur instanceof User || ! is_int($acteur->institution_id)) {
            return $this->errorResponse(EnsureSchoolMemberOrPlatformRoute::MESSAGE, 403, reason: EnsureSchoolMemberOrPlatformRoute::REASON);
        }

        try {
            $remis = $creation->creer($acteur->institution_id, $request->donneesDuCompte());
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->statutHttp());
        }

        $compte = $remis->compte->load('institution');

        return $this->successResponse($compte->toArray() + $vue->de($remis, $acteur), 'Utilisateur créé avec succès', 201);
    }

    /**
     * PUT /api/users/{user}
     * Mettre à jour un utilisateur
     */
    public function updateUser(UpdateUserRequest $request, User $user): JsonResponse
    {
        // Le mot de passe ne se change pas ici : `UpdateUserRequest` ne le valide pas, et la
        // branche qui le traitait était morte. Il a sa route (#1275,
        // `PUT /api/users/{user}/password`), réservée à l'administration de l'école.
        $data = $request->validated();

        $user->update($data);
        $user->load('institution');

        return $this->successResponse($user, 'Utilisateur mis à jour');
    }

    /**
     * DELETE /api/users/{user}
     * Supprimer un utilisateur — suppression LOGIQUE (#566) : le dossier
     * académique est préservé et l'accès du compte immédiatement révoqué.
     * La logique (atomicité, révocation, audit) vit dans le service (§5).
     */
    public function deleteUser(DeleteUserRequest $request, User $user, UserDeletionService $deletion): JsonResponse
    {
        $deletion->softDelete($user);

        return $this->successResponse(null, 'Utilisateur supprimé');
    }

    /**
     * GET /api/admin/users
     * Liste paginee des COMPTES LMS du tenant (coordinateurs et admins inclus).
     *
     * L'ecran d'annuaire ne passait que par le proxy KLASSCI, qui ne connait ni
     * les coordinateurs ni les admins : ces comptes etaient invisibles. Ici, on
     * lit la base LMS, seule source des comptes qui peuvent se connecter.
     *
     * Le refus du supradmin plateforme est porte par ListUsersRequest::authorize().
     */
    public function listUsers(
        ListUsersRequest $request,
        UserListService $users,
        UserListPresenter $presenter,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        return $this->successResponse(
            $presenter->paginated($users->paginate($actor, $request->validated())),
            '',
            200,
            ['counts' => $users->counts($actor)],
        );
    }
}
