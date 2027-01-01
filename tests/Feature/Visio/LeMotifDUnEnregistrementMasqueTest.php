<?php

declare(strict_types=1);

namespace Tests\Feature\Visio;

use App\Enums\ConsentPurpose;
use App\Enums\InstitutionMode;
use App\Enums\MotifDeMasquage;
use App\Models\Chapter;
use App\Models\Classe;
use App\Models\Consent;
use App\Models\Institution;
use App\Models\Lesson;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\User;
use App\Models\UserClass;
use App\Services\Visio\Recording\DiffusionDesEnregistrements;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * frontend_lms#913 (F1) — `DiffusionDesEnregistrements::motifsPour()` dit POURQUOI un enregistrement est
 * masqué à un lecteur, par la règle même qui le masque (#1917) :
 * - `non_diffuse` : le lanceur, ou un apprenant entendu, n'accorde pas la Diffusion ;
 * - `reserve_aux_presents` : la Diffusion sans la Réutilisation, et le lecteur n'était pas dans la
 *   classe le jour du cours.
 *
 * La gestion et le lanceur ne voient aucun motif. Les motifs ont exactement les clés des masques : une
 * seule règle. Aucune route ne les sert encore (la fiche de classe, F2, les servira) : lecture par le
 * service, hors de toute requête, comme le décrochage. Deux volets (l'arrivée vient du pivot ou du
 * miroir KLASSCI) ; une seconde école, où tout est accordé, ne change rien à la première.
 */
final class LeMotifDUnEnregistrementMasqueTest extends TestCase
{
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private const CLASSE_KLASSCI = 913002;

    private int $matricule = 913200;

    /** @return iterable<string, array{0: InstitutionMode}> */
    public static function volets(): iterable
    {
        yield 'école KLASSCI' => [InstitutionMode::Klassci];
        yield 'école autonome' => [InstitutionMode::Standalone];
    }

    #[DataProvider('volets')]
    public function test_chaque_lecteur_lit_le_motif_de_ce_qui_lui_est_masque(InstitutionMode $volet): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $a = $this->scene($this->ecole($volet), $volet === InstitutionMode::Klassci, toutAccorde: false);
        $b = $this->scene($this->ecole(InstitutionMode::Standalone), false, toutAccorde: true);
        [$refuse, $reserve, $ouvert] = $a['chapitres'];

        self::assertSame([$refuse => 'non_diffuse', $reserve => 'reserve_aux_presents'], $this->motifs($a['arriveApres'], $a['chapitres']));
        self::assertSame([$refuse => 'non_diffuse'], $this->motifs($a['present'], $a['chapitres']));
        self::assertSame([], $this->motifs($a['gestion'], $a['chapitres']), 'la gestion voit tout');
        self::assertSame([], $this->motifs($a['lanceur'], $a['chapitres']), 'le lanceur voit tout');
        self::assertSame([], $this->motifs($b['arriveApres'], $b['chapitres']), 'l\'autre école, où tout est accordé');
        self::assertNotContains($ouvert, array_keys($this->motifs($a['arriveApres'], $a['chapitres'])));
    }

    #[DataProvider('volets')]
    public function test_les_motifs_ont_les_cles_des_masques(InstitutionMode $volet): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $a = $this->scene($this->ecole($volet), $volet === InstitutionMode::Klassci, toutAccorde: false);
        $diffusion = $this->app->make(DiffusionDesEnregistrements::class);

        foreach (['arriveApres', 'present', 'gestion', 'lanceur'] as $lecteur) {
            $motifs = array_keys($diffusion->motifsPour($a[$lecteur], $a['chapitres']));
            $masques = $diffusion->masquesPour($a[$lecteur], $a['chapitres']);
            sort($motifs);
            sort($masques);
            self::assertSame($masques, $motifs, $lecteur);
        }
    }

    /**
     * @param  list<int>  $chapitres
     * @return array<int, string>
     */
    private function motifs(User $lecteur, array $chapitres): array
    {
        $motifs = $this->app->make(DiffusionDesEnregistrements::class)->motifsPour($lecteur, $chapitres);
        ksort($motifs);

        return array_map(static fn (MotifDeMasquage $motif): string => $motif->value, $motifs);
    }

    /**
     * Trois enregistrements d'un même lanceur, chacun de sa séance il y a dix jours : Diffusion refusée ;
     * Diffusion sans Réutilisation ; les deux. Sauf `$toutAccorde` : les deux, partout.
     *
     * @return array{chapitres: list<int>, arriveApres: User, present: User, gestion: User, lanceur: User}
     */
    private function scene(Institution $ecole, bool $klassci, bool $toutAccorde): array
    {
        $classe = Classe::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => $klassci ? self::CLASSE_KLASSCI : null]);
        $matiere = $this->matiere($ecole, 'Physique');
        $lanceur = $this->membre($ecole, 'enseignant');
        $lecon = Lesson::factory()->create([
            'institution_id' => $ecole->id, 'classe_id' => $classe->id, 'matiere_id' => $matiere->id,
            'enseignant_id' => $lanceur->id, 'status' => 'published', 'published_at' => now()->subDays(9),
        ]);

        $chapitres = [];
        foreach ([[false, false], [true, false], [true, true]] as $ordre => [$diffusion, $reutilisation]) {
            $chapitre = Chapter::factory()->create([
                'lesson_id' => $lecon->id, 'matiere_id' => $matiere->id, 'enseignant_id' => $lanceur->id,
                'institution_id' => $ecole->id, 'order' => $ordre + 1, 'content_type' => 'video',
            ]);
            $seance = Seance::factory()->forInstitution($ecole)->create(['created_by' => $lanceur->id, 'date_seance' => now()->subDays(10)->toDateString()]);
            SeanceRecording::factory()->forSeance($seance)->ready()->create([
                'lesson_id' => $lecon->id, 'chapter_id' => $chapitre->id, 'started_by_user_id' => $lanceur->id, 'started_at' => now()->subDays(10),
            ]);
            $this->consent($lanceur, $seance, ConsentPurpose::Diffusion, $toutAccorde || $diffusion);
            $this->consent($lanceur, $seance, ConsentPurpose::Reutilisation, $toutAccorde || $reutilisation);
            $chapitres[] = $chapitre->id;
        }

        return [
            'chapitres' => $chapitres,
            'arriveApres' => $this->eleve($classe, $klassci, now()->subDays(2)),
            'present' => $this->eleve($classe, $klassci, now()->subDays(20)),
            'gestion' => $this->membre($ecole, 'admin'),
            'lanceur' => $lanceur,
        ];
    }

    private function consent(User $lanceur, Seance $seance, ConsentPurpose $finalite, bool $accorde): void
    {
        Consent::query()->create([
            'institution_id' => $lanceur->institution_id, 'user_id' => $lanceur->id, 'seance_id' => $seance->id,
            'purpose' => $finalite, 'granted' => $accorde, 'granted_at' => now()->subDays(11),
            'revoked_at' => $accorde ? null : now()->subDays(11), 'actor_user_id' => $lanceur->id,
        ]);
    }

    /** Un élève actif, arrivé le jour donné : par le pivot (autonome) ou par le miroir KLASSCI. */
    private function eleve(Classe $classe, bool $klassci, CarbonInterface $arrivee): User
    {
        $ecole = Institution::query()->findOrFail($classe->institution_id);
        $eleve = $this->membre($ecole, 'etudiant');
        if (! $klassci) {
            $this->inscrire($eleve, $classe, 'actif');
            DB::table('classe_etudiant')->where('user_id', $eleve->id)->update(['date_inscription' => $arrivee->toDateString(), 'created_at' => $arrivee]);

            return $eleve;
        }
        $eleve->forceFill(['klassci_id' => ++$this->matricule])->save();
        $miroir = UserClass::create([
            'user_id' => $eleve->id, 'klassci_classe_id' => self::CLASSE_KLASSCI, 'classe_nom' => $classe->libelle,
            'institution_id' => $ecole->id, 'synced_at' => now(),
        ]);
        DB::table('user_classes')->where('id', $miroir->id)->update(['created_at' => $arrivee]);

        return $eleve;
    }
}
