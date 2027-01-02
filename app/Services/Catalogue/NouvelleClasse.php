<?php

declare(strict_types=1);

namespace App\Services\Catalogue;

use App\Exceptions\BusinessException;
use App\Models\Classe;
use App\Services\Enrollment\ClasseEnrolmentCodeService;
use Illuminate\Database\ConnectionInterface;

/**
 * #1967 (frontend_lms#868, recette CL10, décision du 23/12/2026) : créer une classe et, si on le demande, émettre son
 * code d'inscription en UN SEUL geste.
 *
 * Les deux écritures vivent dans une même transaction : une classe n'existe jamais sans le code demandé (un échec de
 * l'émission annule la création). {@see LocalClasseCreator} reste le seul point d'écriture de la classe, et
 * {@see ClasseEnrolmentCodeService::generer()} le seul de son code ; ce service ne fait que les enchaîner.
 */
final class NouvelleClasse
{
    public function __construct(
        private readonly LocalClasseCreator $classes,
        private readonly ClasseEnrolmentCodeService $codes,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * @param  array{libelle: string, code?: string|null, description?: string|null, effectif?: int|null, training_session_id?: int|null}  $donnees
     * @return array{classe: Classe, code_inscription: string|null}
     *
     * @throws BusinessException en école KLASSCI (403), ou si le code ne peut être tiré (503).
     */
    public function creer(array $donnees, bool $emettreCode): array
    {
        /** @var array{classe: Classe, code_inscription: string|null} $creee la transaction rend ce que rend sa fermeture */
        $creee = $this->db->transaction(function () use ($donnees, $emettreCode): array {
            $classe = $this->classes->creer($donnees);
            $code = $emettreCode ? $this->codes->generer($classe->id) : null;

            return ['classe' => $emettreCode ? $classe->refresh() : $classe, 'code_inscription' => $code];
        });

        return $creee;
    }
}
