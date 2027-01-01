<?php

declare(strict_types=1);

namespace App\Services\Classe\Synthese;

use App\Models\Classe;
use App\Models\Institution;
use App\Models\User;
use App\Services\Audience\ElevesDeLaClasse;
use App\Services\Classe\ClasseDeLEspaceSource;
use App\Services\Classe\Fiche\ChiffresDesSeances;
use App\Services\Classe\Fiche\FaitsDesSeances;
use App\Services\Classe\Fiche\FenetreDuProgramme;
use App\Services\Classe\Fiche\LignesDesSeances;
use App\Services\Classe\Fiche\PlageDeLaClasse;
use App\Services\Classe\Fiche\SeanceDuProgramme;
use App\Services\Classe\Fiche\StatutDeSeance;
use App\Services\Classe\Fiche\VoletDeLaFiche;
use App\Services\Classe\KlassciClasseDeLEspaceSource;
use App\Services\Classe\LocalClasseDeLEspaceSource;
use App\Services\Ecole\FuseauDeLEcole;
use App\Services\Enrollment\EnrollmentSource;
use App\Services\Roster\RosterAuthorityFactory;
use App\Services\Visio\VisioActorAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * frontend_lms#913 (F4b) : la synthèse des classes d'un enseignant, une ligne par classe
 * ({@see EnrollmentSource::classeIdsForTeacher()}), désignée comme la fiche la désigne
 * ({@see ClasseDeLEspaceSource::identifiant()} ; sans identifiant, elle n'est pas listée), par libellé puis id.
 *
 * Périmètre, celui des chiffres de F4a : SES séances ({@see VisioActorAuthorization::teacherOwns()}), terminées
 * ({@see StatutDeSeance}), non facultatives, dans la fenêtre de CHAQUE classe ({@see FenetreDuProgramme::choisie()}).
 * Chaque lecture est faite une fois pour toutes les classes (formes en lot), puis rendue classe par classe
 * ({@see LigneDeLaSynthese}) : le nombre de requêtes ne dépend pas du nombre de classes.
 */
final class SyntheseDesClasses
{
    public function __construct(
        private readonly RosterAuthorityFactory $autorites,
        private readonly EnrollmentSource $inscriptions,
        private readonly ElevesDeLaClasse $eleves,
        private readonly LignesDesSeances $lignes,
        private readonly VisioActorAuthorization $visio,
    ) {}

    /** @return list<array{id: int, libelle: string, effectif: int, seances: int, presence_moyenne: int|null, absents: int|null, absents_ayant_ouvert: int|null, ouvertures: int}> */
    public function de(User $enseignant, ?string $du, ?string $au): array
    {
        $ecole = $enseignant->institution_id;
        $institution = is_int($ecole) ? Institution::query()->find($ecole) : null;
        if (! is_int($ecole) || ! $institution instanceof Institution) {
            return [];
        }
        $identifiants = $this->classesDe($enseignant, $ecole, $institution);
        if ($identifiants === []) {
            return [];
        }

        $classes = array_column($identifiants, 'classe');
        $volet = VoletDeLaFiche::de($institution, $this->autorites);
        $retenues = $this->seancesRetenues($volet, $classes, $enseignant, $ecole, $du, $au);
        $eleves = array_map(static fn (Collection $e): array => array_values(array_map(static fn (User $u): int => $u->id, $e->all())), $this->eleves->desClasses($classes, $ecole));
        $tous = array_values(array_unique(array_merge(...array_values($eleves))));
        $seances = array_map(static fn (array $l): int => $l['seance']->seance->id, array_merge(...array_values($retenues)));
        $marques = $volet->presences->marquesDesEleves($ecole, $tous, $seances);
        $ouvertures = FaitsDesSeances::ouvertures($ecole, $tous, array_values(array_filter(array_map(ChiffresDesSeances::chapitreDisponible(...), array_merge(...array_values($retenues))), 'is_int')));

        return array_map(static fn (array $c): array => LigneDeLaSynthese::de(
            $c['classe'],
            $c['identifiant'],
            $eleves[$c['classe']->id] ?? [],
            $retenues[$c['classe']->id] ?? [],
            $marques,
            $ouvertures,
        ), $identifiants);
    }

    /** @return list<array{classe: Classe, identifiant: int}> */
    private function classesDe(User $enseignant, int $ecole, Institution $institution): array
    {
        $espace = $this->autorites->sourceForInstitution($institution, KlassciClasseDeLEspaceSource::class, LocalClasseDeLEspaceSource::class);
        $lues = Classe::query()
            ->where('institution_id', $ecole)
            ->whereKey($this->inscriptions->classeIdsForTeacher($enseignant))
            ->orderBy('libelle')
            ->orderBy('id')
            ->get();

        $classes = [];
        foreach ($lues as $classe) {
            $identifiant = $espace->identifiant($classe);
            if ($identifiant !== null) {
                $classes[] = ['classe' => $classe, 'identifiant' => $identifiant];
            }
        }

        return $classes;
    }

    /**
     * Les lignes des séances comptées, par id de classe.
     *
     * @param  list<Classe>  $classes
     * @return array<int, list<array{quand: CarbonImmutable, seance: SeanceDuProgramme, ligne: array<string, mixed>}>>
     */
    private function seancesRetenues(VoletDeLaFiche $volet, array $classes, User $enseignant, int $ecole, ?string $du, ?string $au): array
    {
        $fuseau = FuseauDeLEcole::deLEcole($ecole)->zone->tz();
        $maintenant = CarbonImmutable::now();
        $periodes = $volet->periode->desClasses($classes, $maintenant->setTimezone($fuseau));
        $plages = array_map(static function (Classe $classe) use ($du, $au, $periodes, $fuseau, $maintenant): PlageDeLaClasse {
            $fenetre = FenetreDuProgramme::choisie($du, $au, $periodes[$classe->id]['sous_periode'] ?? null, $fuseau, $maintenant);

            return new PlageDeLaClasse($classe, $fenetre->debutUtc(), $fenetre->finUtc());
        }, $classes);

        $classeDe = [];
        $siennes = [];
        foreach ($volet->seances->dansLesPlages($plages) as $classe => $seances) {
            foreach ($seances as $seance) {
                if (! $seance->facultative() && $this->visio->teacherOwns($seance->seance, $enseignant)) {
                    $classeDe[$seance->seance->id] = $classe;
                    $siennes[] = $seance;
                }
            }
        }

        $retenues = [];
        foreach ($this->lignes->de($siennes, $enseignant, null, $maintenant) as $ligne) {
            if ($ligne['ligne']['statut'] === StatutDeSeance::Terminee->value) {
                $retenues[$classeDe[$ligne['seance']->seance->id]][] = $ligne;
            }
        }

        return $retenues;
    }
}
