<?php

declare(strict_types=1);

namespace Tests\Feature\Cache;

use App\Support\Cache\MagasinFichierVerrouille;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\EnParallele;
use Tests\TestCase;

/**
 * #1912 — la limite de débit compte dans un magasin de FICHIERS, propre au conteneur web (ADR-1912-01).
 *
 * En base, deux rafales simultanées interbloquaient (LimiteurSansInterblocageTest). Le magasin `file` de Laravel
 * n'est pas une réponse telle quelle : son `increment()` lit puis réécrit sans verrou, et des frappes simultanées se
 * perdent en silence. Le magasin du limiteur lit, ajoute et réécrit sous UN verrou exclusif, en gardant l'échéance.
 *
 * - le limiteur de l'application est branché sur ce magasin, dans `storage/framework` du conteneur, jamais sur le
 *   volume partagé `storage/app` ;
 * - deux processus qui incrémentent ensemble N fois chacun laissent EXACTEMENT 2N ;
 * - un incrément garde l'échéance de l'entrée ; une entrée absente ou échue repart de zéro.
 */
final class MagasinDuLimiteurTest extends TestCase
{
    use EnParallele;

    private const INCREMENTS = 2000;

    public function test_le_limiteur_de_l_application_compte_dans_le_magasin_verrouille_du_conteneur(): void
    {
        self::assertSame('limiteur', config('cache.limiter'));

        $magasin = Cache::store('limiteur')->getStore();

        self::assertInstanceOf(MagasinFichierVerrouille::class, $magasin);
        self::assertStringStartsWith(storage_path('framework').DIRECTORY_SEPARATOR, $magasin->getDirectory());
        self::assertStringStartsNotWith(storage_path('app'), $magasin->getDirectory());
    }

    public function test_deux_processus_qui_incrementent_ensemble_ne_perdent_aucune_frappe(): void
    {
        $cle = '1912-concurrence-'.bin2hex(random_bytes(4));
        Cache::store('limiteur')->put($cle, 0, 600);
        $depart = microtime(true) + 0.5;

        $this->enParallele(2, function () use ($cle, $depart): int {
            $magasin = Cache::store('limiteur');
            $this->attendreJusqua($depart);
            for ($i = 0; $i < self::INCREMENTS; $i++) {
                $magasin->increment($cle);
            }

            return self::INCREMENTS;
        });

        $total = Cache::store('limiteur')->get($cle);
        Cache::store('limiteur')->forget($cle);
        self::assertSame(2 * self::INCREMENTS, (int) $total, 'des incréments simultanés se sont perdus');
    }

    public function test_un_increment_garde_l_echeance_de_l_entree(): void
    {
        $magasin = Cache::store('limiteur');
        $cle = '1912-echeance-'.bin2hex(random_bytes(4));
        $magasin->put($cle, 3, 120);
        $fichier = $magasin->getStore()->path($cle);
        $echeance = substr((string) file_get_contents($fichier), 0, 10);

        self::assertSame(4, $magasin->increment($cle));
        self::assertSame(6, $magasin->increment($cle, 2));

        self::assertSame($echeance, substr((string) file_get_contents($fichier), 0, 10), 'l’échéance a bougé');
        Carbon::setTestNow(Carbon::now()->addSeconds(121));
        self::assertNull($magasin->get($cle), 'l’entrée doit échoir à son heure');
        Carbon::setTestNow();
    }

    public function test_une_entree_absente_ou_echue_repart_de_zero(): void
    {
        $magasin = Cache::store('limiteur');
        $cle = '1912-absente-'.bin2hex(random_bytes(4));

        self::assertSame(1, $magasin->increment($cle));

        $magasin->put($cle, 50, 10);
        Carbon::setTestNow(Carbon::now()->addSeconds(11));
        self::assertSame(1, $magasin->increment($cle));
        Carbon::setTestNow();
        $magasin->forget($cle);
    }
}
