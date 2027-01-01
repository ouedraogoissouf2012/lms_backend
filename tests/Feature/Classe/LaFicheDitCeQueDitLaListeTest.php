<?php

declare(strict_types=1);

namespace Tests\Feature\Classe;

use App\Enums\InstitutionMode;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\User;
use App\Services\KlassciProxyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1957 (suite de #1911, recette du 22/12 : « même capacité et même statut dans les deux vues ») — pour une même
 * classe, la fiche (`GET /lms/classes/{id}`, par ses deux portes) dit ce que dit la ligne de la liste des classes de
 * l'établissement (`GET /proxy/classes`) : statut, filière, niveau, inscrits et capacité.
 *
 * École créée depuis le LMS : la fiche codait `filiere` et `niveau` à `null` et ne rendait pas `is_active`. Les
 * classes sont écrites par les routes du produit (création rattachée, capacité, archive), lues par un vrai jeton,
 * dans DEUX écoles qui portent les mêmes libellés et le même code de filière : une fiche qui lirait la structure ou
 * la classe de la voisine se verrait. Chaque vue est aussi comparée à l'ATTENDU écrit ici : deux vues également
 * fausses ne passent pas. Aucun id n'est écrit en dur, tous viennent des écritures.
 *
 * École créée depuis KLASSCI : son volet n'est pas touché ; la liste et la fiche relaient ce que KLASSCI rend.
 */
final class LaFicheDitCeQueDitLaListeTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const LISTE = '/api/proxy/classes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function portes(): iterable
    {
        yield 'porte historique' => ['/api/lms/classes/', '/lms/classes/{classeId}'];
        yield 'porte locale' => ['/api/lms/classes/local/', '/lms/classes/local/{classeId}'];
    }

    #[DataProvider('portes')]
    public function test_la_fiche_d_une_classe_autonome_dit_ce_que_dit_la_liste(string $porte, string $chemin): void
    {
        $ecole = $this->ecole();
        $voisine = $this->ecole();
        $this->ecrireLesClasses($voisine, $this->membre($voisine, 'admin'));
        $gestion = $this->membre($ecole, 'coordinateur');
        $attendu = $this->ecrireLesClasses($ecole, $gestion);

        $liste = (array) $this->asTenant($gestion)->getJson(self::LISTE)->assertOk()->json('data');
        // Les libellés de la voisine sont les mêmes : une fuite doublerait la liste au lieu de se fondre dans les clés.
        self::assertCount(3, $liste);
        [$selonLaListe, $selonLaFiche] = [[], []];
        foreach ($liste as $ligne) {
            self::assertIsArray($ligne);
            [$id, $libelle] = [$ligne['id'] ?? null, $ligne['libelle'] ?? null];
            self::assertIsInt($id);
            self::assertIsString($libelle);
            $fiche = $this->asTenant($gestion)->getJson($porte.$id)->assertOk()->assertJsonPath('data.classe.id', $id);
            $this->assertMatchesOpenApiResponse($fiche, $chemin, 'get');
            $selonLaListe[$libelle] = self::selonLaListe($ligne);
            $selonLaFiche[$libelle] = self::selonLaFiche($fiche);
        }
        ksort($selonLaListe);
        ksort($selonLaFiche);

        self::assertSame($attendu, $selonLaListe, 'la liste ne dit pas ce qui a été écrit');
        self::assertSame($attendu, $selonLaFiche, 'la fiche ne dit pas ce que dit la liste');
    }

    public function test_le_volet_klassci_relaie_la_meme_classe_dans_la_liste_et_la_fiche(): void
    {
        $ecole = $this->ecole(InstitutionMode::Klassci);
        $gestion = User::factory()->create(['institution_id' => $ecole->getKey(), 'role' => 'coordinateur', 'klassci_token' => 'jeton-coordinateur']);
        // Ids de l'espace KLASSCI, rendus par la doublure de KLASSCI : aucune ligne locale ne les porte.
        $filiere = ['id' => 4, 'nom' => 'Commerce', 'code' => 'COM'];
        $niveau = ['id' => 2, 'nom' => 'B2', 'code' => 'B2'];
        $this->mock(KlassciProxyService::class, function (MockInterface $mock) use ($filiere, $niveau): void {
            $mock->shouldReceive('getClasses')->once()->andReturn(['success' => true, 'data' => [
                ['id' => 12, 'name' => 'B2 COM', 'libelle' => 'B2 COM', 'filiere' => $filiere, 'niveau' => $niveau, 'is_active' => false, 'places_occupees' => 1, 'places_totales' => 30],
            ]]);
            $mock->shouldReceive('requestWithUserToken')
                ->with('jeton-coordinateur', 'classes/12?with=filiere,niveau', 'GET')
                ->andReturn(['data' => [
                    'classe' => ['id' => 12, 'name' => 'B2 COM', 'code' => 'B2C', 'filiere' => $filiere, 'niveau' => $niveau, 'is_active' => false, 'nombre_places' => 30],
                    'etudiants' => [['id' => 5, 'matricule' => 'M5', 'nom_complet' => 'Élève Cinq', 'email' => 'e5@ecole.test', 'statut' => 'actif']],
                    'matieres' => [],
                    'emploi_temps_semaine' => [],
                ]]);
            $mock->shouldReceive('requestWithUserToken')->andReturn(['data' => []]);
        });

        $ligne = (array) $this->asTenant($gestion)->getJson(self::LISTE)->assertOk()->json('data.0');
        $fiche = $this->asTenant($gestion)->getJson('/api/lms/classes/12')->assertOk();

        $relaye = ['is_active' => false, 'filiere' => $filiere, 'niveau' => $niveau, 'inscrits' => 1, 'capacite' => 30];
        self::assertSame($relaye, self::selonLaListe($ligne));
        self::assertSame($relaye, self::selonLaFiche($fiche));
    }

    /**
     * Trois classes, une par cas : rattachée, dotée d'une capacité et d'un inscrit actif ; rattachée à sa seule filière
     * puis archivée ; sans rattachement ni capacité. Par les routes du produit, sous le vrai jeton de la gestion.
     *
     * @return array<string, array{is_active: bool, filiere: array{id: int, nom: string, code: string|null}|null, niveau: array{id: int, nom: string, code: string|null}|null, inscrits: int, capacite: int|null}>
     */
    private function ecrireLesClasses(Institution $ecole, User $gestion): array
    {
        $filiere = ['id' => $this->structure('filieres', $ecole, 'Commerce', 'COM'), 'nom' => 'Commerce', 'code' => 'COM'];
        $niveau = ['id' => $this->structure('niveaux_etudes', $ecole, 'Licence 1', 'L1'), 'nom' => 'Licence 1', 'code' => 'L1'];

        $rattachee = $this->creer($gestion, ['libelle' => 'L1 Commerce', 'filiere_id' => $filiere['id'], 'niveau_id' => $niveau['id']]);
        $this->asTenant($gestion)->putJson("/api/classes/{$rattachee}/capacite", ['effectif' => 30])->assertOk();
        $this->inscrire($this->membre($ecole, 'etudiant'), Classe::query()->withoutGlobalScopes()->findOrFail($rattachee), 'actif');
        $this->inscrire($this->membre($ecole, 'etudiant'), Classe::query()->withoutGlobalScopes()->findOrFail($rattachee), 'inactif');

        $archivee = $this->creer($gestion, ['libelle' => 'L2 Commerce', 'filiere_id' => $filiere['id']]);
        $this->asTenant($gestion)->postJson("/api/classes/{$archivee}/archiver")->assertOk();

        $this->creer($gestion, ['libelle' => 'Sans rattachement']);

        return [
            'L1 Commerce' => ['is_active' => true, 'filiere' => $filiere, 'niveau' => $niveau, 'inscrits' => 1, 'capacite' => 30],
            'L2 Commerce' => ['is_active' => false, 'filiere' => $filiere, 'niveau' => null, 'inscrits' => 0, 'capacite' => null],
            'Sans rattachement' => ['is_active' => true, 'filiere' => null, 'niveau' => null, 'inscrits' => 0, 'capacite' => null],
        ];
    }

    /** @param  array<string, mixed>  $champs */
    private function creer(User $gestion, array $champs): int
    {
        $id = $this->asTenant($gestion)->postJson('/api/classes', $champs)->assertCreated()->json('data.id');
        self::assertIsInt($id);

        return $id;
    }

    private function structure(string $table, Institution $ecole, string $libelle, string $code): int
    {
        return (int) DB::table($table)->insertGetId([
            'institution_id' => $ecole->getKey(), 'libelle' => $libelle, 'code' => $code, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $ligne
     * @return array<string, mixed>
     */
    private static function selonLaListe(array $ligne): array
    {
        return [
            'is_active' => self::lu($ligne, 'is_active'),
            'filiere' => self::lu($ligne, 'filiere'),
            'niveau' => self::lu($ligne, 'niveau'),
            'inscrits' => self::lu($ligne, 'places_occupees'),
            'capacite' => self::lu($ligne, 'places_totales'),
        ];
    }

    /**
     * @param  TestResponse<Response>  $fiche
     * @return array<string, mixed>
     */
    private static function selonLaFiche(TestResponse $fiche): array
    {
        $classe = (array) $fiche->json('data.classe');
        $statistiques = (array) $fiche->json('data.statistiques');

        return [
            'is_active' => self::lu($classe, 'is_active'),
            'filiere' => self::lu($classe, 'filiere'),
            'niveau' => self::lu($classe, 'niveau'),
            'inscrits' => self::lu($statistiques, 'nombre_etudiants'),
            'capacite' => self::lu($statistiques, 'capacite_classe'),
        ];
    }

    /**
     * Une clé ABSENTE se lit `'absent'`, jamais `null` : une vue muette ne passe pas pour une vue qui dit `null`.
     *
     * @param  array<array-key, mixed>  $vue
     */
    private static function lu(array $vue, string $cle): mixed
    {
        return array_key_exists($cle, $vue) ? $vue[$cle] : 'absent';
    }
}
