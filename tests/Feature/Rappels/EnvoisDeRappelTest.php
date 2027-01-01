<?php

declare(strict_types=1);

namespace Tests\Feature\Rappels;

use App\Enums\ClasseEtudiantStatut;
use App\Enums\EtatDuRappel;
use App\Enums\MotifDuRappel;
use App\Enums\Role;
use App\Models\EnvoiDeRappel;
use App\Models\SeanceUserHidden;
use App\Models\User;
use App\Notifications\RappelDeSeanceParCourriel;
use App\Services\Notification\Preferences\PreferencesDeRappel;
use App\Services\Rappels\PlafondDesRappels;
use App\Services\Rappels\PriseDesEnvois;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BrancheLeCanalDeCourriel;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\MonteUnRappelDeSeance;
use Tests\TestCase;

/**
 * lms#1936 (R6) : les rappels de séance par courriel. La commande `seances:rappeler` prend chaque envoi dû par la clé
 * unique `(seance, compte, palier, début visé)`, puis met en file une tâche par destinataire ; la tâche relit la
 * séance, son heure et la préférence au moment d'envoyer.
 *
 * L'horloge est figée la veille d'une séance du jeudi 21 janvier 2027 à 10:00 (UTC) : le premier rappel (la veille,
 * défaut de R3) est dû. AUCUN courriel ne part : `Notification::fake()`.
 */
final class EnvoisDeRappelTest extends TestCase
{
    use BrancheLeCanalDeCourriel;
    use BuildsEcoleIndependante;
    use MonteUnRappelDeSeance;
    use RefreshDatabase;

    private const DEBUT = '2027-01-21 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-20 10:00:00');
        Notification::fake();
        $this->brancherLeCanal();
    }

    public function test_ecole_autonome_les_apprenants_et_l_enseignant_recoivent_la_veille(): void
    {
        [$ecole, $classe, $enseignant, $eleves] = $this->ecoleAutonome();
        $seance = $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        $inactif = $this->membre($ecole, Role::Etudiant->value);
        $this->inscrire($inactif, $classe, ClasseEtudiantStatut::Inactif->value);
        $coordinateur = $this->membre($ecole, Role::Coordinateur->value);
        $autreClasse = $this->membre($ecole, Role::Etudiant->value);
        $this->inscrire($autreClasse, $this->classe($ecole, '1re A'), ClasseEtudiantStatut::Actif->value);

        self::assertSame(3, $this->passer());

        foreach ([...$eleves, $enseignant] as $compte) {
            Notification::assertSentToTimes($compte, RappelDeSeanceParCourriel::class, 1);
        }
        foreach ([$inactif, $coordinateur, $autreClasse] as $ecarte) {
            Notification::assertNotSentTo($ecarte, RappelDeSeanceParCourriel::class);
        }
        foreach ($this->envois() as $envoi) {
            self::assertSame([EtatDuRappel::Envoye, null, 1440, $seance->id, $ecole->id], [$envoi->etat, $envoi->motif, $envoi->palier_minutes, $envoi->seance_id, $envoi->institution_id]);
            self::assertSame(self::DEBUT, $envoi->debut_vise->format('Y-m-d H:i:s'));
        }
    }

    public function test_ecole_klassci_le_miroir_et_l_identite_d_enseignant(): void
    {
        [$ecole, , $enseignant, $eleve] = $this->ecoleKlassci(self::DEBUT);
        $collegue = $this->membre($ecole, Role::Enseignant->value);
        $collegue->forceFill(['klassci_enseignant_id' => self::KLASSCI_ENSEIGNANT + 1])->save();

        self::assertSame(2, $this->passer());

        Notification::assertSentToTimes($eleve, RappelDeSeanceParCourriel::class, 1);
        Notification::assertSentToTimes($enseignant, RappelDeSeanceParCourriel::class, 1);
        Notification::assertNotSentTo($collegue, RappelDeSeanceParCourriel::class);
    }

    public function test_deux_passages_n_envoient_qu_un_rappel(): void
    {
        [$ecole, $classe, $enseignant, $eleves] = $this->ecoleAutonome();
        $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);

        self::assertSame(3, $this->passer());
        self::assertSame(0, $this->passer(), 'la même minute');
        Carbon::setTestNow('2027-01-20 10:04:00');
        self::assertSame(0, $this->passer(), 'plus tard dans la fenêtre');

        self::assertCount(3, $this->envois());
        Notification::assertSentToTimes($eleves[0], RappelDeSeanceParCourriel::class, 1);
    }

    public function test_la_cle_unique_tranche_la_course_entre_deux_prises(): void
    {
        [$ecole, $classe, $enseignant, $eleves] = $this->ecoleAutonome();
        $seance = $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        $prise = $this->app->make(PriseDesEnvois::class);

        self::assertIsInt($prise->prendre($seance, $eleves[0]->id, 1440));
        self::assertNull($prise->prendre($seance, $eleves[0]->id, 1440), 'la seconde prise perd');
        self::assertCount(1, $this->envois());

        // Sous MySQL comme sous SQLite, la base elle-même refuse le doublon : la course ne repose pas sur le code.
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('envois_de_rappel')->insert([
            'institution_id' => $ecole->id, 'seance_id' => $seance->id, 'user_id' => $eleves[0]->id, 'palier_minutes' => 1440,
            'debut_vise' => self::DEBUT, 'etat' => EtatDuRappel::EnFile->value, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_une_seance_deplacee_apres_la_prise_n_envoie_rien(): void
    {
        [$ecole, $classe, $enseignant] = $this->ecoleAutonome();
        $seance = $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        $taches = $this->prendre();

        $seance->forceFill(['date_seance' => '2027-01-21 14:00:00'])->save();
        $this->executer($taches);

        Notification::assertNothingSent();
        $this->assertAbandonnes(3, MotifDuRappel::SeanceDeplacee);
    }

    public function test_une_seance_annulee_apres_la_prise_n_envoie_rien(): void
    {
        foreach ([
            'supprimée' => static fn ($seance) => $seance->delete(),
            'inactive' => static fn ($seance) => $seance->forceFill(['is_active' => false])->save(),
            'archivée' => static fn ($seance) => $seance->forceFill(['archived_at' => now()])->save(),
        ] as $cas => $annuler) {
            [$ecole, $classe, $enseignant] = $this->ecoleAutonome();
            $seance = $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
            $taches = $this->prendre();
            self::assertCount(3, $taches, $cas);

            $annuler($seance);
            $this->executer($taches);

            Notification::assertNothingSent();
            self::assertSame(3, EnvoiDeRappel::query()->withoutGlobalScopes()->where('seance_id', $seance->id)
                ->where('etat', EtatDuRappel::Abandonne->value)->where('motif', MotifDuRappel::SeanceAnnulee->value)->count(), $cas);
        }
    }

    public function test_les_rappels_coupes_par_le_compte_avant_ou_apres_la_prise(): void
    {
        [$ecole, $classe, $enseignant, $eleves] = $this->ecoleAutonome();
        $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        $preferences = $this->app->make(PreferencesDeRappel::class);
        $preferences->regler($eleves[0], false);

        $taches = $this->prendre();
        self::assertCount(2, $taches, 'coupés avant : le compte n\'est pas pris');

        $preferences->regler($eleves[1], false);
        $this->executer($taches);

        Notification::assertNotSentTo($eleves[0], RappelDeSeanceParCourriel::class);
        Notification::assertNotSentTo($eleves[1], RappelDeSeanceParCourriel::class);
        Notification::assertSentToTimes($enseignant, RappelDeSeanceParCourriel::class, 1);
        $this->assertAbandonnes(1, MotifDuRappel::RappelsCoupes);
    }

    public function test_une_ecole_desactivee_ou_aux_rappels_coupes_n_envoie_rien(): void
    {
        [$ecole, $classe, $enseignant] = $this->ecoleAutonome();
        $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);

        $ecole->forceFill(['is_active' => false])->save();
        self::assertCount(0, $this->prendre(), 'désactivée avant');
        $this->regler($ecole->refresh(), ['actifs' => false]);
        $ecole->forceFill(['is_active' => true])->save();
        self::assertCount(0, $this->prendre(), 'rappels de l\'école coupés');

        $this->regler($ecole, ['actifs' => true]);
        $taches = $this->prendre();
        $ecole->forceFill(['is_active' => false])->save();
        $this->executer($taches);

        Notification::assertNothingSent();
        $this->assertAbandonnes(3, MotifDuRappel::EcoleDesactivee);
    }

    public function test_l_option_des_seances_facultatives(): void
    {
        [$ecole, $classe, $enseignant] = $this->ecoleAutonome();
        $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT, ['facultative' => true]);

        $this->regler($ecole, ['facultatives' => false]);
        self::assertSame(0, $this->passer(), 'facultatives exclues');

        $this->regler($ecole, ['facultatives' => true]);
        self::assertSame(3, $this->passer(), 'facultatives comprises');
    }

    public function test_un_palier_aucun_n_envoie_rien(): void
    {
        [$ecole, $classe, $enseignant] = $this->ecoleAutonome();
        $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);

        $this->regler($ecole, ['premier_rappel_minutes' => 0, 'second_rappel_minutes' => 0]);
        self::assertSame(0, $this->passer(), 'la veille');
        Carbon::setTestNow('2027-01-21 09:45:00');
        self::assertSame(0, $this->passer(), '15 min avant');

        $this->regler($ecole, ['premier_rappel_minutes' => 0, 'second_rappel_minutes' => 15]);
        self::assertSame(3, $this->passer());
        self::assertSame([15], $this->envois()->pluck('palier_minutes')->unique()->values()->all());
    }

    public function test_les_comptes_ecartes_ne_sont_pas_pris(): void
    {
        [$ecole, $classe, $enseignant, $eleves] = $this->ecoleAutonome();
        $seance = $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        SeanceUserHidden::query()->withoutGlobalScopes()->create(['seance_id' => $seance->id, 'user_id' => $eleves[0]->id, 'institution_id' => $ecole->id]);
        $sansAdresse = $this->membre($ecole, Role::Etudiant->value);
        $sansAdresse->forceFill(['email' => ''])->save();
        $enAttente = $this->membre($ecole, Role::Etudiant->value);
        $enAttente->forceFill(['activation_en_attente' => true])->save();
        foreach ([$sansAdresse, $enAttente] as $compte) {
            $this->inscrire($compte, $classe, ClasseEtudiantStatut::Actif->value);
        }

        self::assertSame(2, $this->passer());

        Notification::assertSentToTimes($eleves[1], RappelDeSeanceParCourriel::class, 1);
        Notification::assertSentToTimes($enseignant, RappelDeSeanceParCourriel::class, 1);
        foreach ([$eleves[0], $sansAdresse, $enAttente] as $ecarte) {
            Notification::assertNotSentTo($ecarte, RappelDeSeanceParCourriel::class);
        }
    }

    public function test_jamais_d_envoi_a_partir_du_debut(): void
    {
        [$ecole, $classe, $enseignant] = $this->ecoleAutonome();
        $this->seanceLocale($ecole, $classe, $enseignant, '2027-01-20 10:14:00');
        $this->seanceLocale($ecole, $classe, $enseignant, '2027-01-20 09:59:00');
        $this->regler($ecole, ['second_rappel_minutes' => 15]);

        $taches = $this->prendre();
        self::assertCount(3, $taches, 'seule la séance à venir est prise');

        Carbon::setTestNow('2027-01-20 10:14:00');
        $this->executer($taches);

        Notification::assertNothingSent();
        $this->assertAbandonnes(3, MotifDuRappel::SeanceCommencee);
    }

    public function test_sans_canal_de_courriel_rien_n_est_mis_en_file(): void
    {
        [$ecole, $classe, $enseignant] = $this->ecoleAutonome();
        $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        config(['mail.default' => 'log']);

        self::assertSame(0, $this->passer());

        self::assertCount(0, $this->envois(), 'aucune prise : rien ne resterait « en file » sans tâche');
        Notification::assertNothingSent();
    }

    public function test_le_plafond_du_jour_garde_la_marge_des_liens_d_activation(): void
    {
        // Une marge configurée trop basse (0) est relevée à la marge minimale : 53 - 50 = 3 rappels ce jour.
        config(['rappels.courriels_par_jour' => 53, 'rappels.marge_activation' => 0]);
        [$ecole, $classe, $enseignant] = $this->ecoleAutonome();
        foreach (range(1, 3) as $rang) {
            $this->inscrire($this->membre($ecole, Role::Etudiant->value), $classe, ClasseEtudiantStatut::Actif->value);
        }
        $seance = $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        $hier = $this->seanceLocale($ecole, $classe, $enseignant, '2027-01-20 09:00:00');
        $this->ancienEnvoi($hier->id, $enseignant, Carbon::parse('2027-01-19 12:00:00'), EtatDuRappel::Envoye);
        $this->ancienEnvoi($seance->id, $enseignant, now(), EtatDuRappel::Abandonne, 30);

        self::assertSame(3, $this->passer(), '6 destinataires, 3 au plafond ; hier et l\'abandon ne comptent pas');
        self::assertSame(0, $this->passer(), 'plafond atteint : plus rien n\'est mis en file');

        $duJour = EnvoiDeRappel::query()->withoutGlobalScopes()->where('created_at', '>=', '2027-01-20 00:00:00')
            ->where('etat', '!=', EtatDuRappel::Abandonne->value)->count();
        self::assertSame(3, $duJour);
        self::assertGreaterThanOrEqual(PlafondDesRappels::MARGE_MINIMALE, 53 - $duJour, 'la marge des liens d\'activation reste');
    }

    public function test_la_marge_tient_quelle_que_soit_l_offre(): void
    {
        $plafond = $this->app->make(PlafondDesRappels::class);
        foreach ([[300, 100, 200], [300, 0, 250], [20_000, 100, 19_900], [40, 10, 0]] as [$offre, $marge, $attendu]) {
            config(['rappels.courriels_par_jour' => $offre, 'rappels.marge_activation' => $marge]);
            self::assertSame($attendu, $plafond->duJour(), "offre {$offre}, marge {$marge}");
            // Une offre plus petite que la marge ne laisse rien aux rappels : tout reste aux liens d'activation.
            self::assertLessThanOrEqual(max(0, $offre - PlafondDesRappels::MARGE_MINIMALE), $plafond->duJour());
        }
    }

    private function ancienEnvoi(int $seanceId, User $compte, Carbon $le, EtatDuRappel $etat, int $palier = 1440): void
    {
        DB::table('envois_de_rappel')->insert([
            'institution_id' => $compte->institution_id, 'seance_id' => $seanceId, 'user_id' => $compte->id, 'palier_minutes' => $palier,
            'debut_vise' => $le, 'etat' => $etat->value, 'created_at' => $le, 'updated_at' => $le,
        ]);
    }

    private function assertAbandonnes(int $nombre, MotifDuRappel $motif): void
    {
        self::assertSame($nombre, EnvoiDeRappel::query()->withoutGlobalScopes()->where('etat', EtatDuRappel::Abandonne->value)
            ->where('motif', $motif->value)->count(), $motif->value);
    }
}
