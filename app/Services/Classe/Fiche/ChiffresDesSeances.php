<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Enums\AttendanceMark;
use App\Models\User;
use App\Services\Attendances\PresenceRetenue;
use App\Services\Audience\ElevesDeLaClasse;
use App\Services\Notification\Preferences\PreferencesDeRappel;
use App\Services\Visio\VisioActorAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * frontend_lms#913 (F4a) : les chiffres d'une séance, pour le personnel. La gestion les lit sur toutes les séances, le
 * formateur sur les SIENNES ({@see VisioActorAuthorization::teacherOwns()}, les deux volets) ; toute autre ligne garde
 * `chiffres: null` (décision P5 du 25/12). L'apprenant n'arrive jamais ici.
 *
 * Les élèves sont ceux de la classe AUJOURD'HUI ({@see ElevesDeLaClasse}) : rien ne date une
 * inscription dans les deux volets (limite déclarée).
 *
 * - `presents`, `absents` : séance terminée, école du LMS ({@see PresenceRetenue}) ; une séance facultative n'a pas
 *   d'absents (décision du 25/12 : une facultative manquée n'est jamais « manquée »).
 * - `connectes` : séance en direct. `ouvert_par` et `ouvert_le` : enregistrement `disponible`.
 * - `rappels` : les élèves à qui un rappel est parti, chaque palier à son premier envoi, et ceux qui les ont coupés.
 */
final class ChiffresDesSeances
{
    public function __construct(
        private readonly VisioActorAuthorization $visio,
        private readonly PreferencesDeRappel $preferences,
    ) {}

    /**
     * @param  list<array{quand: CarbonImmutable, seance: SeanceDuProgramme, ligne: array<string, mixed>}>  $lignes
     * @param  Collection<int, User>  $eleves
     * @return list<array{quand: CarbonImmutable, seance: SeanceDuProgramme, ligne: array<string, mixed>}>
     */
    public function poser(array $lignes, Collection $eleves, int $ecole, User $lecteur, LecteurDeLaFiche $role, PresencesDeLEleve $presences): array
    {
        $chiffrees = array_filter($lignes, fn (array $l): bool => $role === LecteurDeLaFiche::Gestion
            || ($role === LecteurDeLaFiche::Formateur && $this->visio->teacherOwns($l['seance']->seance, $lecteur)));
        if ($chiffrees === []) {
            return $lignes;
        }

        $ids = array_values(array_map(static fn (User $e): int => $e->id, $eleves->all()));
        $faits = FaitsDesSeances::lire(
            $ecole,
            $ids,
            array_values(array_map(static fn (array $l): int => $l['seance']->seance->id, $chiffrees)),
            array_values(array_map(static fn (array $l): int => $l['seance']->seance->id, array_filter($chiffrees, static fn (array $l): bool => $l['ligne']['statut'] === StatutDeSeance::EnDirect->value))),
            array_values(array_filter(array_map(self::chapitreDisponible(...), $chiffrees), 'is_int')),
            $presences,
            $this->preferences,
        );
        $noms = $eleves->mapWithKeys(static fn (User $e): array => [$e->id => (string) $e->name])->all();
        $posees = [];
        foreach ($lignes as $i => $l) {
            if (isset($chiffrees[$i])) {
                $l['ligne']['chiffres'] = self::chiffres($l, count($ids), $noms, $faits);
            }
            $posees[] = $l;
        }

        return $posees;
    }

    /**
     * @param  array{quand: CarbonImmutable, seance: SeanceDuProgramme, ligne: array<string, mixed>}  $l
     * @param  array<int, string>  $noms
     * @return array<string, mixed>
     */
    private static function chiffres(array $l, int $effectif, array $noms, FaitsDesSeances $faits): array
    {
        $id = $l['seance']->seance->id;
        $statut = $l['ligne']['statut'];
        $marques = $faits->marques === null || $statut !== StatutDeSeance::Terminee->value ? null : ($faits->marques[$id] ?? []);
        $chapitre = self::chapitreDisponible($l);
        $ouvertures = $chapitre === null ? [] : ($faits->ouvertures[$chapitre] ?? []);

        return [
            'effectif' => $effectif,
            'connectes' => $statut === StatutDeSeance::EnDirect->value ? ($faits->connectes[$id] ?? 0) : null,
            'presents' => $marques === null ? null : count(array_filter($marques, PresenceRetenue::compteePresente(...))),
            'absents' => $marques === null || $l['seance']->facultative() ? null : self::absents($marques, $noms, $ouvertures),
            'ouvert_par' => $chapitre === null ? null : count($ouvertures),
            'rappels' => self::rappels($faits->envois[$id] ?? [], $faits->coupes),
        ];
    }

    /**
     * @param  array<int, AttendanceMark>  $marques
     * @param  array<int, string>  $noms
     * @param  array<int, string>  $ouvertures
     * @return list<array{id: int, nom: string, justifiee: bool, ouvert_le: string|null}>
     */
    private static function absents(array $marques, array $noms, array $ouvertures): array
    {
        $absents = [];
        foreach ($marques as $eleve => $marque) {
            if (! PresenceRetenue::compteePresente($marque) && isset($noms[$eleve])) {
                $absents[] = ['id' => $eleve, 'nom' => $noms[$eleve], 'justifiee' => $marque === AttendanceMark::Excused, 'ouvert_le' => $ouvertures[$eleve] ?? null];
            }
        }
        usort($absents, static fn (array $a, array $b): int => [$a['nom'], $a['id']] <=> [$b['nom'], $b['id']]);

        return $absents;
    }

    /**
     * @param  list<array{eleve: int, palier: int, le: string}>  $envois
     * @return array{destinataires: int, coupes: int, envois: list<array{palier_minutes: int, envoye_le: string}>}
     */
    private static function rappels(array $envois, int $coupes): array
    {
        $paliers = [];
        foreach ($envois as $envoi) {
            $deja = $paliers[$envoi['palier']] ?? null;
            $paliers[$envoi['palier']] = $deja === null || $envoi['le'] < $deja ? $envoi['le'] : $deja;
        }
        krsort($paliers);
        $lignes = [];
        foreach ($paliers as $palier => $le) {
            $lignes[] = ['palier_minutes' => $palier, 'envoye_le' => $le];
        }

        return ['destinataires' => count(array_unique(array_column($envois, 'eleve'))), 'coupes' => $coupes, 'envois' => $lignes];
    }

    /**
     * Le chapitre de l'enregistrement `disponible` pour le lecteur de la ligne ; `null` sinon.
     *
     * @param  array{quand: CarbonImmutable, seance: SeanceDuProgramme, ligne: array<string, mixed>}  $l
     */
    public static function chapitreDisponible(array $l): ?int
    {
        $enregistrement = $l['ligne']['enregistrement'] ?? null;

        return is_array($enregistrement) && ($enregistrement['etat'] ?? null) === 'disponible' && is_int($enregistrement['chapitre_id'] ?? null)
            ? $enregistrement['chapitre_id'] : null;
    }
}
