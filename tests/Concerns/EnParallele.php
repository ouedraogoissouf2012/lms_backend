<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Jouer un travail dans plusieurs PROCESSUS à la fois (#1912), pas en appels successifs : une concurrence se mesure
 * entre deux processus qui tiennent chacun leur connexion et leurs fichiers, comme deux requêtes servies en même temps.
 *
 * - `pcntl_fork` est exigé, jamais contourné : sans lui, le test ÉCHOUE (un saut vert ne prouverait rien).
 * - Le parent ferme ses connexions avant de forker : un enfant qui parlerait sur la socket héritée corromprait le
 *   protocole de la base. Chacun rouvre la sienne au premier usage.
 * - L'enfant écrit son résultat, puis se tue (SIGKILL) : aucun destructeur ni arrêt de PHPUnit ne tourne dans une copie
 *   du processus de test, donc rien n'est fermé au nom du parent.
 * - `attendreJusqua()` aligne les départs sur une même horloge réelle.
 */
trait EnParallele
{
    /**
     * @template T
     *
     * @param  callable(int): T  $travail  reçoit le rang du processus (0, 1, …)
     * @return list<T> les résultats, dans l'ordre des rangs
     */
    private function enParallele(int $processus, callable $travail): array
    {
        self::assertTrue(function_exists('pcntl_fork') && function_exists('posix_kill'), 'pcntl et posix requis : deux processus réels.');
        DB::disconnect();

        $enfants = [];
        for ($rang = 0; $rang < $processus; $rang++) {
            $fichier = (string) tempnam(sys_get_temp_dir(), 'lms-parallele-');
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid, 'fork impossible');
            if ($pid === 0) {
                $this->jouerDansLEnfant($rang, $travail, $fichier);
            }
            $enfants[] = ['pid' => $pid, 'fichier' => $fichier];
        }

        return array_map(fn (array $enfant): mixed => $this->resultatDe($enfant['pid'], $enfant['fichier']), $enfants);
    }

    /**
     * Attend que l'horloge réelle atteigne `$instant` (secondes, microtime) : sommeil jusqu'à 2 ms avant, puis attente
     * active. Le réveil d'un `usleep` dérive de plusieurs dixièmes de milliseconde : trop pour aligner deux requêtes.
     */
    private function attendreJusqua(float $instant): void
    {
        $reste = $instant - microtime(true) - 0.002;
        if ($reste > 0) {
            usleep((int) ($reste * 1_000_000));
        }
        while (microtime(true) < $instant) {
            // attente active, voulue
        }
    }

    /** @param  callable(int): mixed  $travail */
    private function jouerDansLEnfant(int $rang, callable $travail, string $fichier): never
    {
        try {
            $sortie = ['ok' => true, 'resultat' => $travail($rang)];
        } catch (Throwable $e) {
            $sortie = ['ok' => false, 'erreur' => $e::class.' : '.$e->getMessage()];
        }
        file_put_contents($fichier, serialize($sortie));
        posix_kill(getmypid(), SIGKILL);
        exit(1);
    }

    private function resultatDe(int $pid, string $fichier): mixed
    {
        pcntl_waitpid($pid, $statut);
        $sortie = unserialize((string) file_get_contents($fichier), ['allowed_classes' => false]);
        if (is_file($fichier)) {
            unlink($fichier);
        }
        self::assertIsArray($sortie, "le processus {$pid} n'a rien rendu");
        self::assertTrue($sortie['ok'] ?? false, "le processus {$pid} a échoué : ".($sortie['erreur'] ?? '?'));

        return $sortie['resultat'];
    }
}
