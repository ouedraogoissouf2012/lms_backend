<?php

declare(strict_types=1);

namespace App\Services\Classe;

use App\Http\Presenters\ElementDeStructureEnVue;
use App\Models\Classe;
use App\Models\Matiere;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Catalogue\CapaciteDeClasse;

/**
 * Les classes de l'établissement, lues dans les tables LOCALES, pour une école
 * créée depuis le LMS (lot 3a).
 *
 * ## Qui lit quoi
 *
 * La grille de la fiche ({@see ClassesAtteintes}) : la gestion lit toutes les
 * classes, un enseignant les siennes, un apprenant celles où son inscription est
 * active. Chaque classe porte son EFFECTIF, jamais sa liste d'élèves
 * (GHSA-gg7j).
 *
 * ## Ce que porte chaque classe
 *
 * - `id` : l'id LOCAL, celui que lisent les portes de la fiche. Dans une école
 *   basculée, c'est ce qui accorde la liste d'administration et la fiche (dette
 *   de la bascule, ADR-EI-01).
 * - `name` et `libelle` : le libellé. Le front lit l'un ou l'autre selon l'écran.
 * - `filiere`, `niveau` : le rattachement LOCAL (#1648 B, `filiere_locale_id`,
 *   `niveau_locale_id`), `{id, nom, code}` ou `null`. Les `filiere_id` et
 *   `niveau_id` KLASSCI d'une école basculée ne sont pas relus : ils parlent
 *   l'espace de KLASSCI.
 * - `is_active` : la classe n'est pas archivée (`archivee_le` nul), avec ou sans
 *   Période (#1911, recette du 22/12 ; il lisait la Période depuis #1021). La
 *   Période est rendue à part, dans `periode`.
 * - `places_occupees` : les inscriptions ACTIVES (D57) d'élèves de
 *   l'établissement. `places_totales` : la capacité réglée de la classe
 *   ({@see CapaciteDeClasse::lue()}), `null` quand elle n'est pas réglée (#1911).
 * - `nb_matieres` : le programme, en matières de l'établissement.
 *
 * Les filtres `filiere_id`, `niveau_id` et `annee_id` ne sont pas appliqués par
 * ce lecteur : il rend toutes les classes de l'école, chacune avec son rattachement.
 *
 * Bornage EXPLICITE partout : le scope global est fail-open sans tenant.
 *
 * @see docs/adr/2026-10-30-ecole-independante-01-meme-route-autre-source.md
 */
final class LocalInstitutionClassesReader implements InstitutionClassesReader
{
    /**
     * @param  array<string, mixed>  $filtres
     * @return array<string, mixed>
     */
    public function list(User $user, array $filtres): array
    {
        $institution = $user->institution_id;

        if ($institution === null) {
            return ['success' => true, 'data' => []];
        }

        $classes = ClassesAtteintes::par(Classe::query()->where('institution_id', $institution), $user, $institution)
            ->with(['filiereLocale', 'niveauLocale', 'trainingSession' => static function ($periode) use ($institution): void {
                $periode->where('institution_id', $institution);
            }])
            ->withCount([
                'etudiantsActifs as places_occupees' => static function ($inscrits) use ($institution): void {
                    $inscrits->whereIn('users.id', User::query()->where('institution_id', $institution)->select('id'));
                },
                'matieres as nb_matieres' => static function ($programme) use ($institution): void {
                    $programme->whereIn('classe_matiere.matiere_id', Matiere::query()->where('institution_id', $institution)->select('id'));
                },
            ])
            ->orderBy('libelle')
            ->orderBy('id')
            ->get();

        return [
            'success' => true,
            'data' => array_values($classes->map(fn (Classe $classe): array => $this->ligne($classe))->all()),
        ];
    }

    /**
     * La période (#1785) se lit sur la relation déjà chargée, bornée à l'école : aucune requête par classe ; sans
     * période, ou période supprimée ou d'une autre école, `null`. Le statut ne la lit plus (#1911).
     *
     * @return array{id: int, name: string, libelle: string, code: string|null, filiere: array{id: int, nom: string, code: string|null}|null, niveau: array{id: int, nom: string, code: string|null}|null, is_active: bool, periode: array{id: int, libelle: string|null}|null, places_occupees: int, places_totales: int|null, nb_matieres: int}
     */
    private function ligne(Classe $classe): array
    {
        $periode = $classe->trainingSession;
        $compte = $classe->getAttributes();

        return [
            'id' => $classe->id,
            'name' => $classe->libelle,
            'libelle' => $classe->libelle,
            'code' => $classe->code,
            // #1648 B : la filière et le niveau LOCAUX, dans la forme du volet KLASSCI ; `null` sans rattachement.
            'filiere' => ElementDeStructureEnVue::resume($classe->filiereLocale),
            'niveau' => ElementDeStructureEnVue::resume($classe->niveauLocale),
            'is_active' => true, // SONDE #1911 (statut) : l'archive n'est plus lue
            'periode' => $periode instanceof TrainingSession ? ['id' => $periode->id, 'libelle' => $periode->libelle] : null,
            'places_occupees' => is_numeric($compte['places_occupees'] ?? null) ? (int) $compte['places_occupees'] : 0,
            'places_totales' => CapaciteDeClasse::lue(new Classe), // SONDE #1911 (capacité, liste) : pas celle de la classe
            'nb_matieres' => is_numeric($compte['nb_matieres'] ?? null) ? (int) $compte['nb_matieres'] : 0,
        ];
    }
}
