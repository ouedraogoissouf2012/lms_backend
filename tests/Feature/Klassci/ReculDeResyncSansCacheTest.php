<?php

declare(strict_types=1);

namespace Tests\Feature\Klassci;

use App\Enums\InstitutionMode;
use App\Models\Institution;
use App\Models\User;
use App\Services\Klassci\Sync\TokenPresentSyncGate;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #1912 (relevé en cherchant le 500 du 22/12, dont la cause n'est pas établie) — école KLASSCI, compte synchronisé
 * il y a plus de 24 h : `klassci.sync` lit puis écrit l'entrée de recul (`klassci:resync:recul:{compte}`) dans le
 * cache, hors de toute garde (EnsureKlassciSync : la lecture avant son `try`, l'écriture dans son `catch`). Une erreur
 * du cache (en base en production : indisponible, ou une transaction refusée) sortait du middleware et rendait un 500.
 *
 * Le recul n'est qu'un frein aux appels `auth/me` : une panne du cache ne doit jamais coûter la requête. Lecture
 * impossible : pas de re-synchronisation (la donnée reste tolérée 24 h, aucun droit n'en dépend). Écriture
 * impossible : l'échec est journalisé, la requête continue. Vrai jeton porteur, middleware et garde réels ; seuls le
 * cache de la garde et la frontière réseau sont feints.
 */
final class ReculDeResyncSansCacheTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private const ADRESSE = 'https://klassci-recul.tenant.test';

    /** Une route du groupe `klassci.sync` qui n'appelle pas KLASSCI elle-même : un chapitre absent, donc 404. */
    private const ROUTE_SYNCHRONISEE = '/api/chapters/999999';

    /** @var list<string> */
    private array $envoyees = [];

    public function test_le_recul_illisible_ne_coute_pas_la_requete_et_ne_relance_pas_klassci(): void
    {
        $this->cacheDeLaGarde(lectureEnPanne: true, ecritureEnPanne: false);

        $this->asTenant($this->comptePerime())->getJson(self::ROUTE_SYNCHRONISEE)->assertNotFound();

        self::assertSame([], $this->envoyees, 'sans recul lisible, aucun auth/me');
    }

    public function test_le_recul_impossible_a_ecrire_apres_un_echec_de_klassci_ne_coute_pas_la_requete(): void
    {
        $this->cacheDeLaGarde(lectureEnPanne: false, ecritureEnPanne: true);

        $this->asTenant($this->comptePerime())->getJson(self::ROUTE_SYNCHRONISEE)->assertNotFound();

        self::assertSame([self::ADRESSE.'/auth/me'], $this->envoyees, 'la re-synchronisation a bien été tentée');
    }

    private function cacheDeLaGarde(bool $lectureEnPanne, bool $ecritureEnPanne): void
    {
        $magasin = new class($lectureEnPanne, $ecritureEnPanne) extends ArrayStore
        {
            public function __construct(private readonly bool $lecture, private readonly bool $ecriture)
            {
                parent::__construct();
            }

            public function get($key): mixed
            {
                return $this->lecture ? throw new RuntimeException('cache illisible (interblocage simulé)') : parent::get($key);
            }

            public function put($key, $value, $seconds): bool
            {
                return $this->ecriture ? throw new RuntimeException('cache inscriptible nulle part (interblocage simulé)') : parent::put($key, $value, $seconds);
            }
        };
        $this->app->when(TokenPresentSyncGate::class)->needs(CacheRepository::class)->give(fn (): CacheRepository => new Repository($magasin));

        $factory = new HttpFactory;
        $factory->fake(function (ClientRequest $requete) {
            $this->envoyees[] = $requete->url();

            return Http::response(['success' => false, 'message' => 'Jeton KLASSCI expiré'], 401);
        });
        $this->app->instance(HttpFactory::class, $factory);
    }

    private function comptePerime(): User
    {
        $ecole = Institution::factory()->create(['klassci_api_url' => self::ADRESSE, 'mode' => InstitutionMode::Klassci, 'is_active' => true]);

        return User::factory()->for($ecole)->create([
            'role' => 'enseignant',
            'klassci_role' => 'enseignant',
            'klassci_token' => 'jeton-personnel-perime',
            'klassci_tenant_url' => self::ADRESSE,
            'last_klassci_sync' => now()->subHours(25),
        ]);
    }
}
