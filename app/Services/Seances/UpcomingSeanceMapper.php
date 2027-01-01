<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Enums\TypeDeSeance;
use Illuminate\Support\Collection;

/**
 * Projette les séances programmées KLASSCI d'une matière vers la forme de sortie
 * legacy attendue par le frontend (structure `programmation` + `matiere` +
 * `classe`), en réalignant les datetimes de programmation sur la date de séance.
 *
 * ## Issue #476 — extrait de {@see UpcomingSeancesFetcher} (§1.1 ≤300 lignes)
 *
 * Data-mapping pur (aucune I/O), extrait pour faire repasser
 * `UpcomingSeancesFetcher` sous la limite de 300 lignes après l'ajout du
 * pré-chargement anti-N+1. Injecté par constructeur (pattern MANIFESTE_REFACTORING).
 */
final class UpcomingSeanceMapper
{
    /**
     * @param  Collection<int, array<string, mixed>>  $seances
     * @param  array<string, mixed>  $matiere
     * @return Collection<int, array<string, mixed>>
     */
    public function map(Collection $seances, array $matiere): Collection
    {
        // IMPORTANT: Le frontend attend seance.programmation.date, pas seance.date_seance.
        /** @var Collection<int, array<string, mixed>> $mapped */
        $mapped = $seances->map(fn (array $seance): array => $this->mapRow($seance, $matiere));

        return $mapped;
    }

    /**
     * Construit la ligne de sortie d'une séance (structure `programmation` +
     * `matiere` + `classe`), datetimes réalignés sur la date de séance.
     *
     * @param  array<string, mixed>  $seance
     * @param  array<string, mixed>  $matiere
     * @return array<string, mixed>
     */
    private function mapRow(array $seance, array $matiere): array
    {
        $prog = KlassciPayload::asArray($seance['programmation'] ?? null);
        $classe = KlassciPayload::asArray($seance['classe'] ?? null);

        return [
            'id' => $seance['id'] ?? null,
            // Heures réalignées sur la date de la séance ; fin rendue par KLASSCI.
            'programmation' => SeanceProgrammationNormalizer::blocKlassci($prog),
            'salle' => $prog['salle'] ?? null, // Aussi en racine pour compatibilité
            'type_seance' => TypeDeSeance::depuisKlassci($seance['type_cours'] ?? null)?->value, // #1668
            'facultative' => false, // #913 : KLASSCI ne connaît pas la séance facultative
            'matiere' => [
                'id' => $matiere['id'] ?? null,
                'libelle' => $matiere['nom'] ?? $matiere['libelle'] ?? 'N/A', // KLASSCI utilise 'nom'
                'code' => $matiere['code'] ?? null,
            ],
            'classe' => [
                'id' => $classe['id'] ?? null,
                'libelle' => $classe['nom'] ?? 'N/A',
            ],
            // `enseignant` intentionnellement null : KLASSCI ne le fournit pas à ce
            // niveau ; résolu côté frontend via /enseignants/{matiere_id} si besoin.
            'enseignant' => null,
        ];
    }
}
