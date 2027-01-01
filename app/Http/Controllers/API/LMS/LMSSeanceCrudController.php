<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Exceptions\BusinessException;
use App\Exceptions\ConflitDHoraireException;
use App\Http\Controllers\AuthenticatedController;
use App\Http\Requests\ResponsablesEligiblesRequest;
use App\Http\Requests\StoreLocalSeanceRequest;
use App\Http\Requests\UpdateLocalSeanceRequest;
use App\Models\User;
use App\Services\Seances\Conflits\ConflitsDHoraire;
use App\Services\Seances\CreationDeSeance;
use App\Services\Seances\ModificationDeSeance;
use Illuminate\Http\JsonResponse;

/**
 * #710 — POST /api/lms/seances (création locale).
 *
 * #1121 — PUT|PATCH /api/lms/seances/{seanceId} (modification) : la source de
 * l'école ({@see ModificationDeSeance}) est reçue par la MÉTHODE, jamais par le
 * constructeur (Laravel garde le contrôleur sur l'objet Route, ADR-EI-01).
 *
 * Une classe qui n'est pas celle de l'établissement rend le refus du service
 * (404, « Classe introuvable dans cet établissement. »), et non un 500 : aucun
 * rendu global de BusinessException n'existe, le contrôleur l'attrape donc,
 * comme LMSClasseMatiereController.
 *
 * #1941 (point 3) — GET /api/lms/seances/responsables-eligibles : les enseignants que la
 * gestion peut nommer responsables d'une séance du couple, et celui que le serveur propose.
 */
final class LMSSeanceCrudController extends AuthenticatedController
{
    /**
     * #1182 : la source de l'école ({@see CreationDeSeance}) est reçue par la
     * MÉTHODE : une école KLASSCI refuse, une école autonome crée.
     */
    public function store(StoreLocalSeanceRequest $request, CreationDeSeance $creation): JsonResponse
    {
        try {
            $seance = $creation->create(
                $this->authenticatedUser($request),
                $request->validated(),
            );
        } catch (ConflitDHoraireException $e) {
            return $this->conflitDHoraire($e);
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->statutHttp(), reason: $e->reason);
        }

        return $this->successResponse($seance, 'Séance créée', 201);
    }

    public function update(UpdateLocalSeanceRequest $request, int $seanceId, ModificationDeSeance $modification): JsonResponse
    {
        try {
            $seance = $modification->modifier($seanceId, $this->authenticatedUser($request), $request->validated());
        } catch (ConflitDHoraireException $e) {
            return $this->conflitDHoraire($e);
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->statutHttp(), reason: $e->reason);
        }

        return $this->successResponse($seance, 'Séance modifiée');
    }

    /**
     * #1941 (point 3) : la liste du champ « Enseignant responsable », par la source de l'école.
     * `activation_en_attente` suit la règle de #1950 : un booléen pour la gestion, `null` sinon.
     */
    public function responsablesEligibles(ResponsablesEligiblesRequest $request, CreationDeSeance $creation): JsonResponse
    {
        $lecteur = $this->authenticatedUser($request);
        try {
            $choix = $creation->responsablesEligibles($lecteur, $request->classe(), $request->matiere());
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->statutHttp(), reason: $e->reason);
        }

        $eligibles = array_map(static fn (User $enseignant): array => [
            'id' => (int) $enseignant->id,
            'nom' => $enseignant->name,
            'activation_en_attente' => $lecteur->isManager() ? (bool) $enseignant->activation_en_attente : null,
        ], $choix['eligibles']);

        return $this->successResponse($eligibles, 'Responsables éligibles', meta: [
            'responsable_propose_id' => $choix['propose']?->id,
        ]);
    }

    /**
     * #1668 : le 409 nomme les séances en conflit, sous `conflicts`, à côté de l'enveloppe
     * d'erreur commune. Seul ce refus porte une liste : l'enveloppe partagée n'est pas élargie.
     */
    private function conflitDHoraire(ConflitDHoraireException $e): JsonResponse
    {
        $reponse = $this->errorResponse(ConflitDHoraireException::MESSAGE, 409, reason: ConflitsDHoraire::REASON);

        return $reponse->setData((array) $reponse->getData(true) + ['conflicts' => $e->conflits]);
    }
}
