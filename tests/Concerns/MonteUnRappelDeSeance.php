<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Enums\ClasseEtudiantStatut;
use App\Enums\InstitutionMode;
use App\Enums\Role;
use App\Jobs\EnvoyerLeRappelDeSeance;
use App\Models\Classe;
use App\Models\EnvoiDeRappel;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Models\UserClass;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;

/**
 * lms#1936 (R6) : la scène d'un rappel de séance, dans les deux volets, et le passage de la commande suivi de ses
 * tâches. Aucun courriel ne part : les tests posent `Notification::fake()`. Requiert `BuildsEcoleIndependante`.
 */
trait MonteUnRappelDeSeance
{
    protected const KLASSCI_CLASSE = 7_301;

    protected const KLASSCI_ENSEIGNANT = 8_402;

    /**
     * Une école autonome, sa classe, l'enseignant responsable et deux élèves inscrits et actifs.
     *
     * @return array{0: Institution, 1: Classe, 2: User, 3: list<User>}
     */
    protected function ecoleAutonome(): array
    {
        $ecole = $this->ecole();
        $ecole->forceFill(['name' => 'Lycée Les Bougainvilliers'])->save();
        $classe = $this->classe($ecole, 'Terminale D2');
        $enseignant = $this->nomme($this->membre($ecole, Role::Enseignant->value), 'Koffi Yao');
        $eleves = [];
        foreach (['Mariam Traoré', 'Awa Koné'] as $nom) {
            $eleve = $this->nomme($this->membre($ecole, Role::Etudiant->value), $nom);
            $this->inscrire($eleve, $classe, ClasseEtudiantStatut::Actif->value);
            $eleves[] = $eleve;
        }

        return [$ecole, $classe, $enseignant, $eleves];
    }

    /**
     * Une école KLASSCI : la séance miroir désigne sa classe et son enseignant par leurs identités KLASSCI, l'élève
     * est connu par le miroir `user_classes`.
     *
     * @return array{0: Institution, 1: Seance, 2: User, 3: User}
     */
    protected function ecoleKlassci(string $debut): array
    {
        $ecole = $this->ecole(InstitutionMode::Klassci);
        $classe = Classe::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => self::KLASSCI_CLASSE, 'libelle' => 'Terminale D2']);
        $enseignant = $this->nomme($this->membre($ecole, Role::Enseignant->value), 'Koffi Yao');
        $enseignant->forceFill(['klassci_enseignant_id' => self::KLASSCI_ENSEIGNANT])->save();
        $eleve = $this->nomme($this->membre($ecole, Role::Etudiant->value), 'Mariam Traoré');
        UserClass::query()->withoutGlobalScopes()->create([
            'user_id' => $eleve->id,
            'institution_id' => $ecole->id,
            'klassci_classe_id' => $classe->klassci_id,
            'classe_nom' => 'Terminale D2',
        ]);
        $seance = Seance::factory()->for($ecole)->create([
            'klassci_seance_id' => 4_821,
            'classe_id' => null,
            'klassci_classe_id' => self::KLASSCI_CLASSE,
            'klassci_enseignant_id' => self::KLASSCI_ENSEIGNANT,
            'enseignant_nom' => 'Koffi Yao',
            'classe_nom' => 'Terminale D2',
            'matiere_nom' => 'Mathématiques',
            'titre' => 'Suites : théorème des gendarmes',
            'date_seance' => $debut,
            'fin_seance' => Carbon::parse($debut)->addHours(2),
        ]);

        return [$ecole, $seance, $enseignant, $eleve];
    }

    /** @param  array<string, mixed>  $attributs */
    protected function seanceLocale(Institution $ecole, Classe $classe, User $enseignant, string $debut, array $attributs = []): Seance
    {
        return Seance::factory()->for($ecole)->create($attributs + [
            'classe_id' => $classe->id,
            'klassci_seance_id' => null,
            'klassci_classe_id' => null,
            'klassci_matiere_id' => null,
            'klassci_enseignant_id' => null,
            'created_by' => $enseignant->id,
            'responsable_id' => $enseignant->id,
            'matiere_nom' => 'Mathématiques',
            'titre' => 'Suites : théorème des gendarmes',
            'date_seance' => $debut,
            'fin_seance' => Carbon::parse($debut)->addHours(2),
        ]);
    }

    /**
     * Les réglages de l'école, comme `PUT /lms/rappels/reglages` les écrit (R3) ; une clé absente garde son défaut.
     *
     * @param  array<string, bool|int>  $rappels
     */
    protected function regler(Institution $ecole, array $rappels = [], string $zone = 'Africa/Abidjan'): void
    {
        $ecole->forceFill(['settings' => ['rappels' => $rappels, 'fuseau' => ['zone' => $zone]]])->save();
    }

    /** La commande seule : les tâches mises en file, sans les exécuter. @return Collection<int, EnvoyerLeRappelDeSeance> */
    protected function prendre(): Collection
    {
        Queue::fake();
        $this->artisan('seances:rappeler')->assertSuccessful();

        return Queue::pushed(EnvoyerLeRappelDeSeance::class)->values();
    }

    /** @param  Collection<int, EnvoyerLeRappelDeSeance>  $taches */
    protected function executer(Collection $taches): void
    {
        $taches->each(fn (EnvoyerLeRappelDeSeance $tache) => $this->app->call([$tache, 'handle']));
    }

    /** La commande, puis chaque tâche qu'elle a mise en file : le nombre de tâches. */
    protected function passer(): int
    {
        $taches = $this->prendre();
        $this->executer($taches);

        return $taches->count();
    }

    /** @return Collection<int, EnvoiDeRappel> */
    protected function envois(): Collection
    {
        return EnvoiDeRappel::query()->withoutGlobalScopes()->orderBy('id')->get();
    }

    private function nomme(User $compte, string $nom): User
    {
        $compte->forceFill(['name' => $nom])->save();

        return $compte;
    }
}
