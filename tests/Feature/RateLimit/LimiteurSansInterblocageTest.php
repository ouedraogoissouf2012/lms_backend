<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimit;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EnParallele;
use Tests\TestCase;
use Throwable;

/**
 * #1912 — recette du 22/12 : le PREMIER chargement de « Classes » rend un 500, le second passe.
 *
 * La page lance en parallèle `GET /api/proxy/classes` et `GET /api/training-sessions`, pour le même compte. Toute
 * route API porte `throttle:lecture` (bootstrap/app.php), dont la clé est `lecture|famille|compte`
 * (LimiteDesLectures) : les deux requêtes comptent sur les MÊMES entrées. En production le cache est en base
 * (CACHE_STORE=database) : après plus d'une minute d'inactivité, ces lignes ont expiré. `RateLimiter::hit` fait alors,
 * dans chaque requête, `add()` → lecture qui SUPPRIME la ligne échue, puis `INSERT IGNORE` de la même clé primaire.
 * Deux suppressions puis deux insertions concurrentes de la même clé : InnoDB tue l'une des deux en interblocage
 * (SQLSTATE 40001, 1213), levé dans ThrottleRequests, avant tout contrôleur : 500. Au second essai, les lignes sont
 * fraîches : plus de suppression, la page se charge.
 *
 * Ce test rejoue la rafale : quatre PROCESSUS, chacun sa connexion, frappent le limiteur de l'application au même
 * instant (un premier chargement lance plusieurs lectures à la fois), ronde après ronde, l'horloge de l'application
 * avançant de deux minutes à chaque ronde (les entrées de la ronde précédente sont donc échues, comme après une
 * pause). Aucune frappe ne doit lever d'erreur. Joué par la jambe MySQL, parité production : c'est le moteur qui
 * interbloque. L'interblocage demande que les écritures se croisent à la microseconde : les départs sont alignés par
 * attente active, et les rondes sont nombreuses.
 */
final class LimiteurSansInterblocageTest extends TestCase
{
    use EnParallele;

    private const RONDES = 400;

    private const PROCESSUS = 4;

    /** Secondes réelles entre deux rondes : chaque processus attend le même top. */
    private const PAS = 0.03;

    public function test_deux_rafales_simultanees_apres_une_pause_ne_rendent_jamais_d_erreur(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Interblocage InnoDB : joué par la jambe MySQL (parité production).');
        }

        $cle = 'lecture|navigation|1912-'.bin2hex(random_bytes(4));
        $limiteur = app(RateLimiter::class);
        $origine = Carbon::now();
        $depart = microtime(true) + 1.0;

        $erreurs = $this->enParallele(self::PROCESSUS, function () use ($limiteur, $cle, $origine, $depart): array {
            $erreurs = [];
            for ($ronde = 0; $ronde < self::RONDES; $ronde++) {
                Carbon::setTestNow($origine->copy()->addMinutes(2 * $ronde));
                $this->attendreJusqua($depart + $ronde * self::PAS);
                try {
                    $limiteur->hit($cle, 60);
                } catch (Throwable $e) {
                    $erreurs[] = "ronde {$ronde} : ".$e::class.' '.strtok($e->getMessage(), "\n");
                }
            }

            return $erreurs;
        });

        $this->nettoyer($cle);
        $toutes = array_merge(...$erreurs);
        self::assertSame([], $toutes, count($toutes).' frappe(s) en erreur sur '.(self::PROCESSUS * self::RONDES).', dont : '.($toutes[0] ?? ''));
    }

    /** Les entrées écrites par les processus sont validées hors de toute transaction de test : on les retire. */
    private function nettoyer(string $cle): void
    {
        Carbon::setTestNow();
        $magasin = Cache::store(is_string(config('cache.limiter')) ? config('cache.limiter') : null);
        $magasin->forget($cle);
        $magasin->forget($cle.':timer');
    }
}
