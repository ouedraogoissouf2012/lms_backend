<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Rappels\PlafondDesRappels;
use App\Services\Rappels\TourneeDesRappels;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Log\LoggerInterface;

/**
 * lms#1936 (R6) : chaque minute (`routes/console.php`), prend les rappels de séance dus et met en file une tâche par
 * destinataire ({@see TourneeDesRappels}). Sans canal de courriel, rien n'est pris.
 *
 * Le plafond du jour atteint est journalisé UNE fois par jour : la commande repasse chaque minute.
 */
final class RappelerLesSeances extends Command
{
    protected $signature = 'seances:rappeler';

    protected $description = 'Prend les rappels de séance dus et met en file un courriel par destinataire (lms#1936)';

    public function handle(TourneeDesRappels $tournee, PlafondDesRappels $plafond, Cache $cache, LoggerInterface $journal): int
    {
        $maintenant = CarbonImmutable::now();
        $bilan = $tournee->passer($maintenant);
        if (! $bilan->canal) {
            $this->line('Canal de courriel indisponible : aucun rappel pris.');

            return self::SUCCESS;
        }

        $this->line("{$bilan->pris} rappel(s) mis en file.");
        if ($bilan->plafondAtteint && $cache->add('rappels:plafond-atteint:'.$maintenant->toDateString(), true, $maintenant->endOfDay())) {
            $journal->warning('Plafond quotidien des rappels de séance atteint : plus aucun rappel ce jour.', [
                'plafond' => $plafond->duJour(),
            ]);
        }

        return self::SUCCESS;
    }
}
