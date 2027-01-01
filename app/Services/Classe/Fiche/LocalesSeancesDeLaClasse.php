<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Models\Seance;
use App\Models\User;
use App\Services\Seances\ResponsableDeSeance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * École créée depuis le LMS : la séance désigne la classe par `classe_id`, et l'identifiant de l'espace est l'id
 * local. L'enseignant est celui qui l'anime ({@see ResponsableDeSeance::idDe()}), les noms lus en une requête.
 */
final class LocalesSeancesDeLaClasse implements SeancesDeLaClasse
{
    public function dans(Classe $classe, CarbonInterface $du, CarbonInterface $au): array
    {
        return $this->dansLesPlages([new PlageDeLaClasse($classe, $du, $au)])[$classe->id] ?? [];
    }

    public function dansLesPlages(array $plages): array
    {
        $parClasse = self::parPlage($plages, 'classe_id', static fn (Classe $classe): int => $classe->id);
        $toutes = array_merge(...array_values($parClasse));
        $ids = array_values(array_filter(array_map(static fn (Seance $s): ?int => ResponsableDeSeance::idDe($s), $toutes)));
        $comptes = $ids === [] ? collect() : User::query()->whereKey($ids)->get(['id', 'name', 'institution_id'])->keyBy('id');

        $lues = [];
        foreach ($parClasse as $classe => $seances) {
            $lues[$classe] = [];
            foreach ($seances as $seance) {
                $compte = $comptes->get(ResponsableDeSeance::idDe($seance) ?? 0);
                $nom = $compte instanceof User && $compte->institution_id === $seance->institution_id ? $compte->name : null;
                $lue = SeanceDuProgramme::depuis($seance, $seance->id, is_string($nom) ? $nom : null);
                if ($lue !== null) {
                    $lues[$classe][] = $lue;
                }
            }
        }

        return $lues;
    }

    /**
     * La base des deux volets, pour plusieurs classes : les séances actives, non archivées, de l'établissement de
     * chaque classe, que `$colonne` rattache à la classe (`$identite` en donne la valeur ; `null` : aucune séance),
     * dans SA plage, par début puis id. Le SQL lit les classes en `in (…)` et la plage qui les couvre toutes : son
     * texte ne dépend pas du nombre de classes ; chaque séance est ensuite rendue à la classe dont elle tombe dans la
     * plage. Une classe sans établissement n'a aucune séance.
     *
     * @param  list<PlageDeLaClasse>  $plages
     * @param  callable(Classe): ?int  $identite
     * @param  (callable(Builder<Seance>): mixed)|null  $affiner
     * @return array<int, list<Seance>> par id de classe, dans l'ordre des plages
     */
    public static function parPlage(array $plages, string $colonne, callable $identite, ?callable $affiner = null): array
    {
        $parClasse = [];
        $parCle = [];
        foreach ($plages as $plage) {
            $parClasse[$plage->classe->id] = [];
            $valeur = $identite($plage->classe);
            if ($valeur !== null && is_int($plage->classe->institution_id)) {
                $parCle[$plage->classe->institution_id.':'.$valeur][] = $plage;
            }
        }
        if ($parCle === [] || $plages === []) {
            return $parClasse;
        }

        $requete = self::bornees($plages, $colonne, $identite);
        if ($affiner !== null) {
            $affiner($requete);
        }
        foreach ($requete->get() as $seance) {
            $valeur = $seance->getAttribute($colonne);
            $debut = $seance->date_seance;
            if (! is_numeric($valeur) || $debut === null) {
                continue;
            }
            foreach ($parCle[$seance->institution_id.':'.(int) $valeur] ?? [] as $plage) {
                if ($plage->contient($debut)) {
                    $parClasse[$plage->classe->id][] = $seance;
                }
            }
        }

        return $parClasse;
    }

    /**
     * @param  non-empty-list<PlageDeLaClasse>  $plages
     * @param  callable(Classe): ?int  $identite
     * @return Builder<Seance>
     */
    private static function bornees(array $plages, string $colonne, callable $identite): Builder
    {
        $classes = array_map(static fn (PlageDeLaClasse $p): Classe => $p->classe, $plages);

        return Seance::query()
            ->whereIn('institution_id', array_values(array_unique(array_filter(array_map(static fn (Classe $c): ?int => $c->institution_id, $classes), 'is_int'))))
            ->whereIn($colonne, array_values(array_unique(array_filter(array_map($identite, $classes), 'is_int'))))
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->whereBetween('date_seance', [
                min(array_map(static fn (PlageDeLaClasse $p): CarbonInterface => $p->du, $plages)),
                max(array_map(static fn (PlageDeLaClasse $p): CarbonInterface => $p->au, $plages)),
            ])
            ->orderBy('date_seance')
            ->orderBy('id');
    }
}
