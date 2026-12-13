<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Enums\EtatDeLEnvoi;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Presenters\DemandeDOuvertureEnListe;
use App\Http\Presenters\EnvoiDuLienEnVue;
use App\Http\Requests\DecideSchoolRequestRequest;
use App\Http\Requests\ListerDemandesDOuvertureRequest;
use App\Http\Requests\RefuseSchoolRequestRequest;
use App\Models\SchoolRegistrationRequest;
use App\Models\User;
use App\Services\SchoolRegistration\DemandesDOuvertureListees;
use App\Services\SchoolRegistration\SchoolRequestDecisionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Décision du supradmin plateforme sur une demande d'ouverture (#803).
 *
 * @see docs/adr/2026-09-15-803-02-validation-atomique.md
 */
final class SchoolRequestDecisionController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly SchoolRequestDecisionService $decisions,
        private readonly DemandesDOuvertureListees $demandes,
    ) {}

    /**
     * Les demandes d'un statut (#1882) : la file d'attente du supradmin par défaut, ou les demandes traitées.
     *
     * `usage_prevu` est renvoyé : c'est la seule pièce sur laquelle la décision se prend. Une demande traitée porte
     * sa décision, sa date et l'état de l'envoi de son lien (`activation_envoi`).
     */
    public function index(ListerDemandesDOuvertureRequest $request): JsonResponse
    {
        $page = $this->demandes->page($request->statut(), $request->parPage());

        return $this->successResponse(array_map(DemandeDOuvertureEnListe::de(...), $page->items()), '', 200, [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    /**
     * Le lien d'activation est renvoyé UNE FOIS, et n'est stocké nulle part en
     * clair. L'écran doit le présenter comme tel : il ne sera pas réaffiché.
     */
    public function validate(
        DecideSchoolRequestRequest $request,
        SchoolRegistrationRequest $schoolRequest,
    ): JsonResponse {
        try {
            $resultat = $this->decisions->valider(
                $schoolRequest,
                $request->slugImpose(),
                $this->acteur($request),
            );
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->statutHttp());
        }

        $institution = $resultat->institution;
        $envoi = EnvoiDuLienEnVue::de($schoolRequest->load('jetonDActivation')->jetonDActivation);

        return $this->successResponse([
            'institution' => [
                'id' => $institution->getKey(),
                'slug' => $institution->slug,
                'name' => $institution->name,
            ],
            'activation_url' => $resultat->lienActivation,
            // #1620 : l'adresse à laquelle le lien part par courriel ; `null` sans canal.
            'activation_envoyee_a' => $resultat->activationEnvoyeeA,
            // #1882 : où en est cet envoi, relu sur le jeton.
            'activation_envoi' => $envoi,
        ], self::messageDeValidation($envoi['etat'], $resultat->activationEnvoyeeA));
    }

    public function refuse(
        RefuseSchoolRequestRequest $request,
        SchoolRegistrationRequest $schoolRequest,
    ): JsonResponse {
        try {
            $this->decisions->refuser($schoolRequest, $request->motif(), $this->acteur($request));
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->statutHttp());
        }

        return $this->successResponse(null, 'Demande refusée.');
    }

    private function acteur(Request $request): User
    {
        $acteur = $request->user();

        // La route impose `auth:sanctum` : un acteur nul signalerait un
        // middleware retiré, pas un cas métier. On ne le suppose pas résolu.
        if (! $acteur instanceof User) {
            throw new BusinessException('Acteur non résolu.', 401);
        }

        return $acteur;
    }

    /**
     * #1882 : le message dit ce qui s'est RÉELLEMENT passé. Avant, il disait « est envoyé » pendant que la tâche
     * attendait encore en file.
     */
    private static function messageDeValidation(?string $etat, ?string $adresse): string
    {
        $secours = 'gardez-le en secours : il ne sera plus affiché.';

        return match ($etat) {
            EtatDeLEnvoi::EnFile->value => "École ouverte. Le lien d'activation est mis en file d'envoi vers {$adresse} ; {$secours}",
            EtatDeLEnvoi::Envoye->value => "École ouverte. Le lien d'activation est remis au service d'envoi pour {$adresse} ; {$secours}",
            EtatDeLEnvoi::Echec->value => 'École ouverte. L\'envoi du lien d\'activation a échoué : transmettez-le vous-même à son '
                .'responsable, il ne sera plus affiché.',
            default => 'École ouverte. Transmettez le lien d\'activation à son responsable : il ne sera plus affiché.',
        };
    }
}
