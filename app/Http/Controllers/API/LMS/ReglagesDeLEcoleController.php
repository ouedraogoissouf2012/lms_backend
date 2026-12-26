<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Http\Controllers\AuthenticatedController;
use App\Models\Institution;
use App\Services\Audit\AuditLogger;
use App\Services\Ecole\ReglagesDeLEcole;
use App\Services\Ecole\SectionDeReglages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET|PUT` d'une section des réglages de l'école de l'appelant (#1704, #1885, lms#1936), sous la permission que pose
 * la route (`suivi.reglages` pour les seuils ; la lecture des rappels et du fuseau est ouverte au coordinateur).
 *
 * Le PUT remplace les valeurs de la section, bornées par ses règles, sous `settings.{cle}` seulement : les autres
 * réglages de l'école restent intacts. Écriture sous verrou de la ligne de l'école ({@see ReglagesDeLEcole}),
 * journalisée avant et après. Collaborateurs sans état : le contrôleur peut être gardé par la Route (ADR-EI-01).
 */
abstract class ReglagesDeLEcoleController extends AuthenticatedController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ReglagesDeLEcole $reglages,
    ) {}

    /** @return class-string<SectionDeReglages> */
    abstract protected function section(): string;

    /** L'action du journal d'audit, `…_settings_updated`. */
    abstract protected function journal(): string;

    /** Le message de la réponse d'un enregistrement. */
    protected function enregistre(): string
    {
        return 'Seuils enregistrés.';
    }

    public function show(Request $request): JsonResponse
    {
        $section = $this->section();
        $stockes = ReglagesDeLEcole::stockes($this->ecoleDe($request)?->id, $section::cle());

        return $this->successResponse($section::depuis($stockes)->enTableau());
    }

    public function update(Request $request): JsonResponse
    {
        $section = $this->section();
        $seuils = $section::saisis($request->validate($section::regles()));
        $ecole = $this->ecoleDe($request);
        if (! $ecole instanceof Institution) {
            return $this->errorResponse('Établissement introuvable.', 404);
        }

        $avant = $section::depuis($this->reglages->remplacer($ecole, $section::cle(), $seuils))->enTableau();
        $apres = $section::depuis($seuils)->enTableau();
        $this->audit->logSecurityEvent($this->journal(), $ecole, ['avant' => $avant, 'apres' => $apres]);

        return $this->successResponse($apres, $this->enregistre());
    }

    private function ecoleDe(Request $request): ?Institution
    {
        $id = $this->authenticatedUser($request)->institution_id;

        return is_numeric($id) ? Institution::query()->find((int) $id) : null;
    }
}
