<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Attendances\Appel\KlassciSaisieDeLAppel;
use App\Services\Attendances\Appel\LocalSaisieDeLAppel;
use App\Services\Attendances\Appel\SaisieDeLAppel;
use App\Services\Attendances\Emargement\EmargementParCode;
use App\Services\Attendances\Emargement\KlassciEmargementParCode;
use App\Services\Attendances\Emargement\LocalEmargementParCode;
use App\Services\Attendances\Heures\HeuresDeLEnseignant;
use App\Services\Attendances\Heures\KlassciHeuresDeLEnseignant;
use App\Services\Attendances\Heures\LocalHeuresDeLEnseignant;
use App\Services\Attendances\Justification\JustificationDAbsence;
use App\Services\Attendances\Justification\KlassciJustificationDAbsence;
use App\Services\Attendances\Justification\LocalJustificationDAbsence;
use App\Services\Attendances\KlassciSeanceSansLigneLocale;
use App\Services\Attendances\LocalSeanceSansLigneLocale;
use App\Services\Attendances\SeanceSansLigneLocale;
use App\Services\Attendances\Suivi\KlassciSuiviDesPresences;
use App\Services\Attendances\Suivi\LocalSuiviDesPresences;
use App\Services\Attendances\Suivi\SuiviDesPresences;
use App\Services\Catalogue\InstitutionStructureReader;
use App\Services\Catalogue\KlassciInstitutionStructureReader;
use App\Services\Catalogue\LocalInstitutionStructureReader;
use App\Services\Classe\ClasseDetailsQueryService;
use App\Services\Classe\ClasseDetailsReader;
use App\Services\Classe\ClasseEtudiantsQueryService;
use App\Services\Classe\ClasseEtudiantsReader;
use App\Services\Classe\ClasseLocalDetailsService;
use App\Services\Classe\ClasseLocalDoorReader;
use App\Services\Classe\InstitutionClassesReader;
use App\Services\Classe\KlassciInstitutionClassesReader;
use App\Services\Classe\LocalClasseDetailsReader;
use App\Services\Classe\LocalInstitutionClassesReader;
use App\Services\Classe\LocalTeacherClassesReader;
use App\Services\Classe\TeacherClassesQueryService;
use App\Services\Classe\TeacherClassesReader;
use App\Services\Dashboard\KlassciStudentDashboardReader;
use App\Services\Dashboard\KlassciTeacherDashboardReader;
use App\Services\Dashboard\LocalStudentDashboardReader;
use App\Services\Dashboard\LocalTeacherDashboardReader;
use App\Services\Dashboard\StudentDashboardReader;
use App\Services\Dashboard\TeacherDashboardReader;
use App\Services\Enseignant\InstitutionTeachersReader;
use App\Services\Enseignant\KlassciInstitutionTeachersReader;
use App\Services\Enseignant\LocalInstitutionTeachersReader;
use App\Services\Enseignant\Profil\KlassciProfilEnseignant;
use App\Services\Enseignant\Profil\LocalProfilEnseignant;
use App\Services\Enseignant\Profil\ProfilEnseignantSource;
use App\Services\Evaluation\Programming\KlassciProgrammationDesEvaluations;
use App\Services\Evaluation\Programming\LocalProgrammationDesEvaluations;
use App\Services\Evaluation\Programming\ProgrammationDesEvaluationsReader;
use App\Services\Matiere\ClassesDeLaMatiere;
use App\Services\Matiere\InstitutionMatieresReader;
use App\Services\Matiere\KlassciClassesDeLaMatiere;
use App\Services\Matiere\KlassciInstitutionMatieresReader;
use App\Services\Matiere\LocalClassesDeLaMatiere;
use App\Services\Matiere\LocalInstitutionMatieresReader;
use App\Services\Matiere\LocalMatiereDetailsReader;
use App\Services\Matiere\LocalTeacherMatieresReader;
use App\Services\Matiere\MatiereDetailsQueryService;
use App\Services\Matiere\MatiereDetailsReader;
use App\Services\Matiere\MyMatieresQueryService;
use App\Services\Matiere\TeacherMatieresReader;
use App\Services\Roster\RosterAuthorityFactory;
use App\Services\SeanceDetailQueryService;
use App\Services\Seances\CreationDeSeance;
use App\Services\Seances\KlassciCreationDeSeance;
use App\Services\Seances\KlassciModificationDeSeance;
use App\Services\Seances\KlassciSeanceDesigneeStricte;
use App\Services\Seances\LocalModificationDeSeance;
use App\Services\Seances\LocalSeanceCreator;
use App\Services\Seances\LocalSeanceDesignee;
use App\Services\Seances\LocalSeanceDetailReader;
use App\Services\Seances\LocalSeancesListReader;
use App\Services\Seances\ModificationDeSeance;
use App\Services\Seances\SeanceDesigneeStrictement;
use App\Services\Seances\SeanceDetailReader;
use App\Services\Seances\SeancesListReader;
use App\Services\SeancesListQueryService;
use Illuminate\Support\ServiceProvider;

/**
 * Liaison de l'autorité sur le catalogue pédagogique (#848), et des sources
 * qui LISENT l'école (école créée depuis le LMS : lot 1, les matières ; lot 2,
 * les classes ; lot 3, les listes de l'établissement et les séances ; R4, le
 * tableau de bord de l'enseignant) : la même
 * route sert les deux types d'école, la fabrique choisit la source.
 *
 * Fournisseur dédié, comme `RosterServiceProvider` et `RetentionServiceProvider`
 * avant lui. Ce n'est pas un choix de style : `AppServiceProvider` mesure 299
 * lignes pour une garde à 300, et son propre docblock rappelle que la CI a déjà
 * refusé une liaison de cinq lignes ajoutée là.
 *
 * @see docs/adr/2026-09-18-848-01-catalogue-pedagogique-local.md
 * @see docs/adr/2026-10-30-ecole-independante-01-meme-route-autre-source.md
 */
final class CatalogueServiceProvider extends ServiceProvider
{
    /**
     * Les sources de lecture, port par port : `[source KLASSCI, source locale]`.
     *
     * Une table plutôt qu'une liaison écrite par port : chaque lot y ajoute une
     * ligne, et la règle de liaison (ci-dessous) reste écrite une fois.
     *
     * @var array<class-string, array{class-string, class-string}>
     */
    private const SOURCES = [
        // Lot 1 : les matières de l'enseignant et la fiche matière.
        TeacherMatieresReader::class => [MyMatieresQueryService::class, LocalTeacherMatieresReader::class],
        MatiereDetailsReader::class => [MatiereDetailsQueryService::class, LocalMatiereDetailsReader::class],
        // #1103 : les classes que la page d'une matière propose, seules admises pour une leçon.
        ClassesDeLaMatiere::class => [KlassciClassesDeLaMatiere::class, LocalClassesDeLaMatiere::class],
        // Lot 2 : les classes. Une seule source locale sert la fiche par ses
        // deux portes et le roster ; elle applique une seule grille d'accès.
        TeacherClassesReader::class => [TeacherClassesQueryService::class, LocalTeacherClassesReader::class],
        ClasseDetailsReader::class => [ClasseDetailsQueryService::class, LocalClasseDetailsReader::class],
        ClasseLocalDoorReader::class => [ClasseLocalDetailsService::class, LocalClasseDetailsReader::class],
        ClasseEtudiantsReader::class => [ClasseEtudiantsQueryService::class, LocalClasseDetailsReader::class],
        // Lot 3a : les classes de l'établissement, pour les écrans de gestion.
        InstitutionClassesReader::class => [KlassciInstitutionClassesReader::class, LocalInstitutionClassesReader::class],
        // Lot 3c : les matières et la structure de l'établissement.
        InstitutionMatieresReader::class => [KlassciInstitutionMatieresReader::class, LocalInstitutionMatieresReader::class],
        InstitutionStructureReader::class => [KlassciInstitutionStructureReader::class, LocalInstitutionStructureReader::class],
        // #1666 : le profil d'un enseignant ; une école KLASSCI le tient dans KLASSCI.
        ProfilEnseignantSource::class => [KlassciProfilEnseignant::class, LocalProfilEnseignant::class],
        // Lot 3d : les séances de l'utilisateur, et son emploi du temps.
        SeancesListReader::class => [SeancesListQueryService::class, LocalSeancesListReader::class],
        // Lot 3b : les enseignants de l'établissement.
        InstitutionTeachersReader::class => [KlassciInstitutionTeachersReader::class, LocalInstitutionTeachersReader::class],
        // La programmation des évaluations du porteur (`/proxy/evaluations`).
        ProgrammationDesEvaluationsReader::class => [KlassciProgrammationDesEvaluations::class, LocalProgrammationDesEvaluations::class],
        // R4 : le tableau de bord de l'enseignant, composé des sources ci-dessus.
        TeacherDashboardReader::class => [KlassciTeacherDashboardReader::class, LocalTeacherDashboardReader::class],
        // Le tableau de bord de l'élève, composé des lecteurs de l'élève (E2a, E4a).
        StudentDashboardReader::class => [KlassciStudentDashboardReader::class, LocalStudentDashboardReader::class],
        // Le détail d'une séance, sous la règle de la liste du lot 3d.
        SeanceDetailReader::class => [SeanceDetailQueryService::class, LocalSeanceDetailReader::class],
        // La séance que désignent la suppression, le masquage, les présences de la visio et la
        // désactivation : strictement dans l'espace de l'école (#1154, #1566, ADR-1154-01).
        SeanceDesigneeStrictement::class => [KlassciSeanceDesigneeStricte::class, LocalSeanceDesignee::class],
        // Modifier une séance : l'école autonome modifie, l'école KLASSCI refuse (#1121).
        ModificationDeSeance::class => [KlassciModificationDeSeance::class, LocalModificationDeSeance::class],
        // #1649 : l'appel d'une séance ; une école KLASSCI le saisit dans KLASSCI.
        SaisieDeLAppel::class => [KlassciSaisieDeLAppel::class, LocalSaisieDeLAppel::class],
        // #1680 : l'émargement par code ; une école KLASSCI émarge dans KLASSCI.
        EmargementParCode::class => [KlassciEmargementParCode::class, LocalEmargementParCode::class],
        // #1681 : la justification des absences ; une école KLASSCI justifie dans KLASSCI.
        JustificationDAbsence::class => [KlassciJustificationDAbsence::class, LocalJustificationDAbsence::class],
        // #1682 : les heures des enseignants ; une école KLASSCI les tient dans KLASSCI.
        HeuresDeLEnseignant::class => [KlassciHeuresDeLEnseignant::class, LocalHeuresDeLEnseignant::class],
        // #1683 : le suivi des présences ; une école KLASSCI tient ses présences dans KLASSCI.
        SuiviDesPresences::class => [KlassciSuiviDesPresences::class, LocalSuiviDesPresences::class],
        // Créer une séance : l'école autonome crée, l'école KLASSCI refuse (#1182).
        CreationDeSeance::class => [KlassciCreationDeSeance::class, LocalSeanceCreator::class],
        // Les présences d'une séance KLASSCI sans ligne locale (#1098).
        SeanceSansLigneLocale::class => [KlassciSeanceSansLigneLocale::class, LocalSeanceSansLigneLocale::class],
    ];

    /**
     * `bind()` et JAMAIS `singleton()`.
     *
     * La closure est évaluée À LA RÉSOLUTION, donc après `ResolveInstitution`.
     * Un singleton capturerait le premier tenant résolu et le rejouerait pour
     * tous les suivants : sous Octane comme en suite PHPUnit, le conteneur
     * survit entre requêtes, et une source figée servirait l'école d'une autre
     * (épique #697, art. 3). Le contrôleur reçoit la source par sa MÉTHODE, pas par
     * son constructeur : Laravel garde le contrôleur sur l'objet Route.
     *
     * Le DROIT d'écrire le catalogue local n'est plus lié ici (#1142) : il se lit
     * par `RosterAuthorityFactory::catalogueForInstitution()`, au moment de l'appel
     * (`PorteDuCatalogueLocal`, #1128).
     */
    public function register(): void
    {
        foreach (self::SOURCES as $port => [$klassci, $local]) {
            $this->app->bind(
                $port,
                static fn ($app) => $app->make(RosterAuthorityFactory::class)->sourceForCurrentTenant($klassci, $local),
            );
        }
    }
}
