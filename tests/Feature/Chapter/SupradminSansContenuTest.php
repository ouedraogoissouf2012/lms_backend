<?php

declare(strict_types=1);

namespace Tests\Feature\Chapter;

use App\Http\Middleware\EnsureSchoolMemberOrPlatformRoute;
use App\Models\Chapter;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\Lesson;
use App\Models\Seance;
use App\Models\User;
use App\Services\Chapter\ChapterReadGate;
use App\Services\Chapter\LectureDeLecon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #1918 — le supradmin de la plateforme ne lit AUCUN contenu pédagogique (décision du user : il gère les écoles, il
 * ne voit que l'audit). `ChapterReadGate` l'admettait pourtant à toute leçon et à tout chapitre, donc aux
 * enregistrements des séances, qui sont des chapitres vidéo (`SeanceRecordingAttachmentResolver`).
 *
 * ## Ce qu'il atteignait vraiment (mesuré)
 *
 * Par HTTP, rien aujourd'hui : la porte de l'API (`etablissement.requis`, EnsureSchoolMemberOrPlatformRoute) refuse
 * un compte sans établissement sur toute route non marquée `plateforme`, et aucune route de contenu ne l'est. Le
 * dernier cas le fige, sous vrai jeton porteur. La branche de la porte des chapitres était donc une ouverture
 * LATENTE : elle s'ouvrait dès qu'une route de contenu passerait `plateforme`, ou qu'un supradmin serait rattaché à
 * une école. Elle se ferme ici, à la source.
 */
final class SupradminSansContenuTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private Institution $ecole;

    private Lesson $lecon;

    private Chapter $chapitre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        $this->ecole = Institution::factory()->standalone()->create();
        $auteur = User::factory()->teacher()->for($this->ecole)->create();
        $classe = Classe::factory()->for($this->ecole)->create(['klassci_id' => null]);
        $this->lecon = Lesson::factory()->published()->create([
            'institution_id' => $this->ecole->id, 'classe_id' => $classe->id, 'enseignant_id' => $auteur->id,
        ]);
        $this->chapitre = Chapter::factory()->create([
            'lesson_id' => $this->lecon->id, 'institution_id' => $this->ecole->id, 'enseignant_id' => $auteur->id,
            'content_type' => 'video', 'order' => 0,
        ]);
    }

    public function test_la_porte_des_chapitres_refuse_le_supradmin_de_la_plateforme(): void
    {
        $porte = app(ChapterReadGate::class);
        $supradmin = $this->supradmin(null);

        self::assertSame(LectureDeLecon::Introuvable, $porte->lecture($this->chapitre, $supradmin));
        self::assertSame(LectureDeLecon::Introuvable, $porte->lectureLecon($this->lecon, $supradmin));
        self::assertFalse($porte->canRead($this->chapitre, $supradmin));
        self::assertFalse($porte->canReadLesson($this->lecon, $supradmin));
    }

    /** Même rattaché à l'école du chapitre, le supradmin reste un compte de plateforme : rien à lire. */
    public function test_rattache_a_une_ecole_le_supradmin_ne_lit_toujours_rien(): void
    {
        $porte = app(ChapterReadGate::class);
        $supradmin = $this->supradmin($this->ecole->id);

        self::assertSame(LectureDeLecon::Introuvable, $porte->lecture($this->chapitre, $supradmin));
        self::assertSame(LectureDeLecon::Introuvable, $porte->lectureLecon($this->lecon, $supradmin));
    }

    /**
     * Un compte sans établissement ne lit aucun chapitre, pas même un chapitre sans établissement : sans cette
     * règle, `null === null` passait la comparaison des écoles, et un rôle de gestion était admis.
     */
    public function test_un_compte_sans_ecole_ne_lit_aucun_chapitre_sans_ecole(): void
    {
        $porte = app(ChapterReadGate::class);
        $sansEcole = User::factory()->admin()->make(['institution_id' => null]);
        $chapitreSansEcole = Chapter::factory()->make(['institution_id' => null, 'lesson_id' => $this->lecon->id]);
        $leconSansEcole = Lesson::factory()->make(['institution_id' => null]);

        self::assertSame(LectureDeLecon::Introuvable, $porte->lecture($chapitreSansEcole, $sansEcole));
        self::assertSame(LectureDeLecon::Introuvable, $porte->lectureLecon($leconSansEcole, $sansEcole));
    }

    /** Témoin : la gestion de l'école et l'enseignant auteur lisent toujours. La fermeture ne touche qu'eux. */
    public function test_la_gestion_de_l_ecole_et_l_auteur_lisent_toujours(): void
    {
        $porte = app(ChapterReadGate::class);
        $auteur = User::query()->findOrFail($this->lecon->enseignant_id);

        foreach ([User::factory()->coordinator()->for($this->ecole)->create(), User::factory()->admin()->for($this->ecole)->create(), $auteur] as $compte) {
            self::assertSame(LectureDeLecon::Admise, $porte->lecture($this->chapitre, $compte), (string) $compte->role);
        }
    }

    /**
     * La mesure, sous vrai jeton porteur : le supradmin n'atteint aucune route de contenu, sur `/api` comme sur
     * `/api/v1`. Chacune répond 403 `no_institution` avant toute lecture (la porte de l'API).
     */
    public function test_sous_vrai_jeton_le_supradmin_n_atteint_aucune_route_de_contenu(): void
    {
        $seance = Seance::factory()->for($this->ecole)->create(['klassci_seance_id' => null]);
        $routes = [
            "lessons/{$this->lecon->id}/chapters",
            "chapters/{$this->chapitre->id}",
            "chapters/{$this->chapitre->id}/original",
            "knowledge-checks/chapter/{$this->chapitre->id}",
            "lessons/{$this->lecon->id}/progress",
            "lessons/{$this->lecon->id}/chapter-progress",
            "lms/seances/{$seance->id}/recording",
        ];
        $supradmin = $this->supradmin(null);

        foreach (['/api/', '/api/v1/'] as $prefixe) {
            foreach ($routes as $route) {
                $this->asTenant($supradmin)->getJson($prefixe.$route)
                    ->assertForbidden()
                    ->assertJsonPath('reason', EnsureSchoolMemberOrPlatformRoute::REASON);
            }
        }
    }

    private function supradmin(?int $ecoleId): User
    {
        return User::factory()->create(['role' => 'supradmin', 'institution_id' => $ecoleId, 'last_klassci_sync' => now()]);
    }
}
