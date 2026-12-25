<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Http\Controllers\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Services\Notification\Preferences\PreferencesDeRappel;
use Illuminate\Http\JsonResponse;

/**
 * lms#1936, décision P9 : couper ou réactiver ses rappels de séance SANS connexion, par le lien signé du courriel
 * (`LienDeDesabonnement`).
 *
 * Route ANONYME par nature : la signature EST l'autorisation, et elle ne permet qu'une chose, sur un seul compte.
 * La route la vérifie (`signed:relative`) avant ce contrôleur, et borne les essais par IP. `POST` coupe (le POST de la
 * messagerie, RFC 8058, dont le corps est ignoré, ou le clic sur la page du front) ; `DELETE` réactive. Un `GET` n'a
 * pas de route : l'antivirus qui suit le lien ne coupe rien.
 *
 * Un compte supprimé n'est plus atteint (404). Aucun tenant n'est posé : la lecture du compte est bornée par son
 * identifiant seul, et l'écriture porte son établissement ({@see PreferencesDeRappel}).
 */
final class DesabonnementDesRappelsController extends Controller
{
    use RespondsWithJson;

    public function __construct(private readonly PreferencesDeRappel $preferences) {}

    public function couper(int $compte): JsonResponse
    {
        return $this->regler($compte, false, 'Rappels de séance désactivés.');
    }

    public function reactiver(int $compte): JsonResponse
    {
        return $this->regler($compte, true, 'Rappels de séance réactivés.');
    }

    private function regler(int $compte, bool $actifs, string $message): JsonResponse
    {
        $enregistree = $this->preferences->reglerParLien($compte, $actifs);

        return $enregistree === null
            ? $this->errorResponse('Ce lien ne correspond à aucun compte.', 404)
            : $this->successResponse(['rappels_de_seance' => $enregistree], $message);
    }
}
