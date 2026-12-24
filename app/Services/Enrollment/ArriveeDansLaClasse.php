<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Models\Classe;
use Illuminate\Support\Facades\DB;

/**
 * #1917 — le JOUR où un élève est arrivé dans une classe, pour la règle de Réutilisation : sans
 * elle, un enregistrement n'est montré qu'aux élèves déjà présents dans la classe le jour du cours.
 *
 * ## Deux portes, dans l'ordre de {@see CompositeEnrollmentSource}
 *
 * - **Le pivot local** (`classe_etudiant`) d'abord : `date_inscription`, la date que l'école déclare.
 *   Elle est nullable (lignes anciennes, ADR-711-02) : à défaut, `created_at`, le jour où la ligne a
 *   été écrite.
 * - **Le miroir KLASSCI** (`user_classes`, pour `classes.klassci_id`) sinon : `created_at`, le jour de
 *   la PREMIÈRE synchronisation. Pas `synced_at` : `StudentClassSynchronizer::remplacerLaClasse` le
 *   réécrit à chaque connexion, et chaque élève paraîtrait arrivé la veille de sa dernière connexion.
 *   Limite acceptée par le user (24/12) : KLASSCI ne transmet pas la date d'inscription. Un élève
 *   inscrit avant le cours mais synchronisé après paraît arrivé après.
 *
 * Les deux replis sont des BORNES HAUTES : une ligne n'est jamais écrite avant l'arrivée qu'elle
 * constate. Ils ne font donc jamais paraître un élève présent plus tôt qu'il ne l'était.
 *
 * Aucune date du tout : `null`. L'appelant le traite comme une arrivée après le cours (règle prudente
 * de l'ADR-1917-01).
 *
 * Les lectures sont explicites sur la classe et son établissement : la règle se lit aussi hors de toute
 * requête (le décrochage).
 */
final class ArriveeDansLaClasse
{
    /**
     * Le jour d'arrivée (`Y-m-d`) de chacun de ces comptes dans la classe ; `null` s'il est inconnu.
     *
     * @param  list<int>  $comptes
     * @return array<int, string|null>
     */
    public function des(array $comptes, int $classeId): array
    {
        $jours = array_fill_keys($comptes, null);
        $classe = Classe::query()->withoutGlobalScopes()->find($classeId, ['id', 'institution_id', 'klassci_id']);
        if ($comptes === [] || $classe === null) {
            return $jours;
        }

        $parLePivot = $this->parLePivot($comptes, $classe);
        $parLeMiroir = $this->parLeMiroir(array_values(array_diff($comptes, array_keys($parLePivot))), $classe);

        foreach ($parLePivot + $parLeMiroir as $compte => $jour) {
            $jours[$compte] = $jour;
        }

        return $jours;
    }

    /**
     * @param  list<int>  $comptes
     * @return array<int, string|null>
     */
    private function parLePivot(array $comptes, Classe $classe): array
    {
        $jours = [];
        $lignes = DB::table('classe_etudiant')
            ->where('classe_id', $classe->id)
            ->whereIn('user_id', $comptes)
            ->orderBy('id')
            ->get(['user_id', 'date_inscription', 'created_at']);

        foreach ($lignes as $ligne) {
            $compte = is_numeric($ligne->user_id) ? (int) $ligne->user_id : 0;
            $jours[$compte] ??= self::jour($ligne->date_inscription) ?? self::jour($ligne->created_at);
        }

        return $jours;
    }

    /**
     * @param  list<int>  $comptes
     * @return array<int, string|null>
     */
    private function parLeMiroir(array $comptes, Classe $classe): array
    {
        if ($comptes === [] || ! is_numeric($classe->klassci_id)) {
            return [];
        }

        $jours = [];
        $lignes = DB::table('user_classes')
            ->where('klassci_classe_id', (int) $classe->klassci_id)
            ->where('institution_id', $classe->institution_id)
            ->whereIn('user_id', $comptes)
            ->get(['user_id', 'created_at']);

        foreach ($lignes as $ligne) {
            $compte = is_numeric($ligne->user_id) ? (int) $ligne->user_id : 0;
            $jours[$compte] = self::jour($ligne->created_at);
        }

        return $jours;
    }

    private static function jour(mixed $date): ?string
    {
        return is_string($date) && strlen($date) >= 10 ? substr($date, 0, 10) : null;
    }
}
