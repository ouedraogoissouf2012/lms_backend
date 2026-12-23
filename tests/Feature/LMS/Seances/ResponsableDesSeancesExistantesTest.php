<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Seances;

use App\Models\Classe;
use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * #1908 — la reprise des séances locales existantes : une séance que la gestion a programmée
 * avant le responsable reçoit pour responsable le formateur de son couple classe + matière.
 *
 * Rien d'autre ne bouge : ni la séance qu'un enseignant a créée (il en reste le responsable par
 * son auteur), ni un couple sans formateur, ni une séance KLASSCI, ni les présences. Rejouée, la
 * reprise ne change rien.
 */
final class ResponsableDesSeancesExistantesTest extends TestCase
{
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_23_100000_add_responsable_id_to_seances_table.php';

    private Institution $ecole;

    private Classe $classe;

    private Matiere $matiere;

    private User $enseignante;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ecole = $this->ecole();
        $this->classe = $this->classe($this->ecole, 'Terminale B');
        $this->matiere = $this->matiere($this->ecole, 'Physique');
        $this->enseignante = $this->membre($this->ecole, 'enseignant');
        $this->programme($this->classe, $this->matiere, $this->enseignante);
        $this->admin = $this->membre($this->ecole, 'superAdmin');
    }

    public function test_la_seance_programmee_par_la_gestion_recoit_le_formateur_du_couple(): void
    {
        $seance = $this->locale($this->admin);
        $presence = ESBTPAttendance::factory()->create([
            'seance_id' => $seance->id,
            'user_id' => $this->membre($this->ecole, 'etudiant')->id,
            'status' => 'disconnected',
        ]);
        $presenceAvant = $this->brute('esbtp_attendance', (int) $presence->id);

        $this->migrer();

        $apres = $this->brute('seances', (int) $seance->id);
        self::assertSame((int) $this->enseignante->id, (int) $apres['responsable_id']);
        self::assertSame((int) $this->admin->id, (int) $apres['created_by'], 'l\'auteur reste l\'admin');
        self::assertEquals($presenceAvant, $this->brute('esbtp_attendance', (int) $presence->id), 'les présences ne bougent pas');
    }

    public function test_rien_d_autre_ne_bouge_et_la_reprise_est_rejouable(): void
    {
        $parLEnseignant = $this->locale($this->collegue());
        $sansFormateur = $this->classe($this->ecole, 'Seconde A');
        $this->programme($sansFormateur, $this->matiere, null);
        $coupleVide = $this->locale($this->admin, ['classe_id' => $sansFormateur->id]);
        $sansMatiere = $this->locale($this->admin, ['matiere_id' => null]);
        // Un miroir KLASSCI sur le même couple, du même auteur : seul son identifiant KLASSCI l'écarte.
        $klassci = Seance::factory()->for($this->ecole)->create([
            'created_by' => $this->admin->id, 'classe_id' => $this->classe->id, 'matiere_id' => $this->matiere->id,
        ]);
        $ciblee = $this->locale($this->admin);
        $intactes = [$parLEnseignant, $coupleVide, $sansMatiere, $klassci];
        $avant = array_map(fn (Seance $s): array => $this->brute('seances', (int) $s->id), $intactes);

        $this->migrer();
        $apresUnePasse = $this->brute('seances', (int) $ciblee->id);
        $this->migrer();

        self::assertEquals($avant, array_map(fn (Seance $s): array => $this->brute('seances', (int) $s->id), $intactes));
        self::assertSame((int) $this->enseignante->id, (int) $apresUnePasse['responsable_id']);
        self::assertEquals($apresUnePasse, $this->brute('seances', (int) $ciblee->id), 'une seconde passe ne change rien');
    }

    /** Un responsable déjà posé n'est jamais écrasé par la reprise. */
    public function test_un_responsable_deja_pose_est_garde(): void
    {
        $choisie = $this->collegue();
        $seance = $this->locale($this->admin);
        DB::table('seances')->where('id', $seance->id)->update(['responsable_id' => $choisie->id]);

        $this->migrer();

        self::assertSame((int) $choisie->id, (int) $this->brute('seances', (int) $seance->id)['responsable_id']);
    }

    private function collegue(): User
    {
        return $this->membre($this->ecole, 'enseignant');
    }

    /**
     * Une séance locale comme `LocalSeanceCreator` l'écrivait AVANT le responsable.
     *
     * @param  array<string, mixed>  $attributs
     */
    private function locale(User $auteur, array $attributs = []): Seance
    {
        return Seance::factory()->for($this->ecole)->create($attributs + [
            'created_by' => $auteur->id,
            'classe_id' => $this->classe->id,
            'matiere_id' => $this->matiere->id,
            'klassci_seance_id' => null,
            'klassci_enseignant_id' => null,
            'klassci_classe_id' => null,
            'klassci_matiere_id' => null,
        ]);
    }

    private function migrer(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->up();
    }

    /** @return array<string, mixed> */
    private function brute(string $table, int $id): array
    {
        return (array) DB::table($table)->where('id', $id)->first();
    }
}
