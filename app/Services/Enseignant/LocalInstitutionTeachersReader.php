<?php

declare(strict_types=1);

namespace App\Services\Enseignant;

use App\Enums\Role;
use App\Http\Presenters\StatutEtRattachementDeClasse;
use App\Models\Classe;
use App\Models\ProfilEnseignant;
use App\Models\User;
use App\Services\Klassci\TeacherDirectory\TeacherDirectoryVisibility;
use App\Support\Catalogue\SourceLocale;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Les enseignants d'une école créée depuis le LMS, ou basculée (ADR-EI-01,
 * lot 3b). Aucun appel à KLASSCI, aucune écriture de cache.
 *
 * - **Qui est lu** : la règle unique `TeacherDirectoryVisibility::restrictLocal`
 *   (D120), bornée explicitement à l'établissement. La gestion lit tous les
 *   enseignants, un enseignant sa ligne, tout autre rôle aucune.
 * - **Les ids sont LOCAUX** : `users.id`, jamais un id KLASSCI, et aucune clé
 *   `klassci_*` (D132 Q3). Un compte d'une école basculée garde son
 *   `klassci_id`, qui n'est pas rendu.
 * - **Les détails** : les matières où l'enseignant est désigné, avec leurs
 *   classes, et ses classes. C'est la règle de `ClassesEnseignees` (désignation
 *   sur `classe_matiere`, matière et classe de l'établissement), lue en UNE
 *   requête pour toute la liste. Ce que le LMS ne tient pas (heures, taux,
 *   séances) vaut `null`, et aucun bloc `statistiques` n'est rendu (D120) : le
 *   front masque alors ces blocs. La filière et le niveau d'une classe sont son
 *   rattachement LOCAL, dans la forme de sa fiche, `null` sans rattachement
 *   (#1969, {@see StatutEtRattachementDeClasse::rattachement()}), lus en lot.
 */
final class LocalInstitutionTeachersReader implements InstitutionTeachersReader
{
    public function __construct(
        private readonly TeacherDirectoryVisibility $visibility,
    ) {}

    public function annuaire(User $lecteur): array
    {
        return $this->reponse($this->lignes($lecteur, false));
    }

    public function listeEnrichie(User $lecteur, bool $details): array
    {
        return $this->reponse($this->lignes($lecteur, $details));
    }

    /** L'annuaire local émet l'id LOCAL d'un enseignant (`ligne()`), et ne liste que des enseignants. */
    public function idDansLAnnuaire(User $compte): ?int
    {
        return $compte->isTeacher() ? self::entier($compte->getKey()) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     * @return array{success: true, data: list<array<string, mixed>>, meta: array{total: int, source: string}}
     */
    private function reponse(array $lignes): array
    {
        return ['success' => true, 'data' => $lignes, 'meta' => ['total' => count($lignes), 'source' => SourceLocale::LMS_LOCAL]];
    }

    /** @return list<array<string, mixed>> */
    private function lignes(User $lecteur, bool $details): array
    {
        $enseignants = $this->visibility
            ->restrictLocal($lecteur, User::query()->whereIn('role', Role::Enseignant->aliases()))
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $institution = self::entier($lecteur->institution_id);
        $profils = $institution !== null && $enseignants->isNotEmpty() ? $this->profils($enseignants->modelKeys(), $institution) : [];
        $lireDetails = $details && $enseignants->isNotEmpty() && $institution !== null;
        $parEnseignant = $lireDetails ? $this->designationsParEnseignant($enseignants->modelKeys(), $institution) : [];
        $ordreDesClasses = $lireDetails ? $this->ordreDesClasses($enseignants->modelKeys(), $institution) : [];
        $rattachements = $lireDetails ? $this->rattachements($parEnseignant, $institution) : [];

        return array_values($enseignants->map(fn (User $enseignant): array => $details
            ? $this->ligne($enseignant, $profils[$enseignant->id] ?? null)
                + $this->details($parEnseignant[$enseignant->id] ?? [], $ordreDesClasses[$enseignant->id] ?? [], $rattachements)
            : $this->ligne($enseignant, $profils[$enseignant->id] ?? null))->all());
    }

    /**
     * La filière et le niveau LOCAUX des classes désignées (#1969), en UNE requête pour les classes et une par
     * relation, bornés à l'établissement, rangés par id de classe.
     *
     * @param  array<int, list<array{matiere_id: int, matiere_nom: ?string, matiere_code: ?string, classe_id: int, classe_nom: ?string}>>  $parEnseignant
     * @return array<int, array{filiere: array{id: int, nom: string, code: string|null}|null, niveau: array{id: int, nom: string, code: string|null}|null}>
     */
    private function rattachements(array $parEnseignant, int $institution): array
    {
        $ids = array_values(array_unique(array_merge([], ...array_map(
            static fn (array $designations): array => array_column($designations, 'classe_id'),
            array_values($parEnseignant),
        ))));

        if ($ids === []) {
            return [];
        }
        $rattachements = [];
        foreach (Classe::query()->withoutGlobalScopes()->where('institution_id', $institution)->whereKey($ids)
            ->with(['filiereLocale', 'niveauLocale'])->get() as $classe) {
            $id = self::entier($classe->getKey());
            if ($id !== null) {
                $rattachements[$id] = StatutEtRattachementDeClasse::rattachement($classe);
            }
        }

        return $rattachements;
    }

    /**
     * Les profils des enseignants lus, en UNE requête, bornés à l'établissement (#1666).
     *
     * @param  array<int, int|string>  $enseignantIds
     * @return array<int, ProfilEnseignant>
     */
    private function profils(array $enseignantIds, int $institution): array
    {
        return ProfilEnseignant::query()->withoutGlobalScope('institution')
            ->where('institution_id', $institution)->whereIn('user_id', $enseignantIds)->get()
            ->keyBy('user_id')->all();
    }

    /** @return array<string, mixed> */
    private function ligne(User $enseignant, ?ProfilEnseignant $profil): array
    {
        return [
            'id' => $enseignant->id,
            'nom' => $enseignant->name,
            'name' => $enseignant->name,
            'prenom' => '',
            'email' => $enseignant->email,
            'telephone' => $enseignant->phone,
            // #1666 : le profil local, et `null` seulement quand l'enseignant n'en a pas.
            'matricule' => $profil?->matricule,
            'specialization' => $profil?->specialite,
            'status' => $profil?->statut?->value,
        ];
    }

    /**
     * Les désignations des enseignants lus, bornées à l'établissement par la
     * classe ET par la matière, triées par matière puis par classe, rangées
     * par enseignant.
     *
     * @param  array<int, int|string>  $enseignantIds
     * @return array<int, list<array{matiere_id: int, matiere_nom: ?string, matiere_code: ?string, classe_id: int, classe_nom: ?string}>>
     */
    private function designationsParEnseignant(array $enseignantIds, int $institution): array
    {
        $lignes = $this->designations($enseignantIds, $institution)
            ->orderBy('matieres.libelle')->orderBy('matieres.id')
            ->orderBy('classes.libelle')->orderBy('classes.id')
            ->get([
                'classe_matiere.enseignant_id',
                'matieres.id as matiere_id', 'matieres.libelle as matiere_nom', 'matieres.code as matiere_code',
                'classes.id as classe_id', 'classes.libelle as classe_nom',
            ]);

        $parEnseignant = [];
        foreach ($lignes as $ligne) {
            $enseignant = self::entier($ligne->enseignant_id ?? null);
            $matiere = self::entier($ligne->matiere_id ?? null);
            $classe = self::entier($ligne->classe_id ?? null);
            if ($enseignant === null || $matiere === null || $classe === null) {
                continue;
            }
            $parEnseignant[$enseignant][] = [
                'matiere_id' => $matiere,
                'matiere_nom' => self::texte($ligne->matiere_nom ?? null),
                'matiere_code' => self::texte($ligne->matiere_code ?? null),
                'classe_id' => $classe,
                'classe_nom' => self::texte($ligne->classe_nom ?? null),
            ];
        }

        return $parEnseignant;
    }

    /**
     * @param  list<array{matiere_id: int, matiere_nom: ?string, matiere_code: ?string, classe_id: int, classe_nom: ?string}>  $designations  celles d'UN enseignant
     * @param  list<int>  $ordreDesClasses  ses classes, dans l'ordre de la base
     * @param  array<int, array{filiere: mixed, niveau: mixed}>  $rattachements  par id de classe (#1969)
     * @return array{matieres: list<array<string, mixed>>, classes: list<array<string, mixed>>}
     */
    private function details(array $designations, array $ordreDesClasses, array $rattachements): array
    {
        $matieres = [];
        $classes = [];
        foreach ($designations as $d) {
            $matieres[$d['matiere_id']] ??= [
                'id' => $d['matiere_id'],
                'nom' => $d['matiere_nom'],
                'code' => $d['matiere_code'],
                'classes' => [],
                // Aucune donnée locale : le front masque ces statistiques.
                'heures_prevues' => null,
                'heures_effectuees' => null,
                'taux_realisation' => null,
                'nb_seances_total' => null,
                'nb_seances_effectuees' => null,
            ];
            $matieres[$d['matiere_id']]['classes'][] = ['id' => $d['classe_id'], 'nom' => $d['classe_nom']];
            $classes[$d['classe_id']] ??= ['id' => $d['classe_id'], 'nom' => $d['classe_nom']]
                + ($rattachements[$d['classe_id']] ?? ['filiere' => null, 'niveau' => null]);
        }

        // Les classes de l'enseignant dans l'ordre de la base, comme celles d'une
        // matière : la collation classe la casse et les accents, pas l'octet.
        $ordonnees = [];
        foreach ($ordreDesClasses as $classeId) {
            if (isset($classes[$classeId])) {
                $ordonnees[] = $classes[$classeId];
            }
        }

        return ['matieres' => array_values($matieres), 'classes' => $ordonnees];
    }

    /**
     * Les désignations des enseignants lus, bornées à l'établissement par la
     * classe ET par la matière. Écrite une fois, pour les deux lectures.
     *
     * @param  array<int, int|string>  $enseignantIds
     */
    private function designations(array $enseignantIds, int $institution): QueryBuilder
    {
        return DB::table('classe_matiere')
            ->join('classes', 'classes.id', '=', 'classe_matiere.classe_id')
            ->join('matieres', 'matieres.id', '=', 'classe_matiere.matiere_id')
            ->where('classes.institution_id', $institution)
            ->where('matieres.institution_id', $institution)
            ->whereIn('classe_matiere.enseignant_id', $enseignantIds);
    }

    /**
     * Les classes de chaque enseignant, dans l'ordre de la base (libellé, puis
     * id) : celui que suivent aussi les classes d'une matière.
     *
     * @param  array<int, int|string>  $enseignantIds
     * @return array<int, list<int>>
     */
    private function ordreDesClasses(array $enseignantIds, int $institution): array
    {
        $ordre = [];
        foreach ($this->designations($enseignantIds, $institution)
            ->orderBy('classes.libelle')->orderBy('classes.id')
            ->get(['classe_matiere.enseignant_id', 'classes.id as classe_id']) as $ligne) {
            $enseignant = self::entier($ligne->enseignant_id ?? null);
            $classe = self::entier($ligne->classe_id ?? null);
            if ($enseignant !== null && $classe !== null && ! in_array($classe, $ordre[$enseignant] ?? [], true)) {
                $ordre[$enseignant][] = $classe;
            }
        }

        return $ordre;
    }

    private static function entier(mixed $valeur): ?int
    {
        if (is_int($valeur)) {
            return $valeur;
        }

        return is_string($valeur) && ctype_digit($valeur) ? (int) $valeur : null;
    }

    private static function texte(mixed $valeur): ?string
    {
        return is_string($valeur) ? $valeur : null;
    }
}
