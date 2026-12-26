<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\EtatDuRappel;
use App\Enums\MotifDuRappel;
use App\Models\EnvoiDeRappel;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Rappels\RedactionDuRappel;
use App\Services\Rappels\RegleDuRappel;
use App\Support\Logging\CaughtExceptionLog;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * lms#1936 (R6) : envoie UN rappel de séance, pris par `seances:rappeler` (`PriseDesEnvois`).
 *
 * La tâche RELIT tout au moment d'envoyer (décision P11), par la règle de la commande ({@see RegleDuRappel}) : la
 * séance (annulée, déplacée, commencée), l'école et ses réglages, le compte et sa préférence. Ce qui a changé depuis
 * la prise l'emporte : le rappel est abandonné, avec son motif, et rien ne part.
 *
 * - Une ligne déjà tranchée (`envoye`, `abandonne`, `echec`) ne repart jamais : une tâche rejouée ne double rien.
 * - Hors requête, aucun tenant n'est posé : chaque lecture est bornée à l'école de la ligne, explicitement.
 * - Deux essais espacés d'une minute couvrent une panne passagère du relais ; la règle est relue à chaque essai
 *   (jamais d'envoi après le début). Au dernier essai, la ligne passe en `echec`.
 */
final class EnvoyerLeRappelDeSeance implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [60];

    /** Rester dans le budget de drain (`queue:work --max-time=55`, #539). */
    public int $timeout = 50;

    public function __construct(public readonly int $envoiId) {}

    public function handle(RegleDuRappel $regle, RedactionDuRappel $redaction): void
    {
        $envoi = EnvoiDeRappel::query()->withoutGlobalScopes()->find($this->envoiId);
        if (! $envoi instanceof EnvoiDeRappel || $envoi->etat !== EtatDuRappel::EnFile) {
            return;
        }

        $seance = Seance::query()->withoutGlobalScope('institution')->where('institution_id', $envoi->institution_id)->find($envoi->seance_id);
        $compte = User::query()->withoutGlobalScope('institution')->where('institution_id', $envoi->institution_id)->find($envoi->user_id);
        $ecole = Institution::query()->find($envoi->institution_id);

        // SONDE (falsification, a revertir) : la regle n'est plus relue a l'envoi tant que la seance existe.
        $motif = $seance instanceof Seance ? null : $regle->pourLEnvoi($envoi, $seance, $compte, $ecole, CarbonImmutable::now());
        if ($motif !== null || ! $seance instanceof Seance || ! $compte instanceof User || ! $ecole instanceof Institution) {
            $envoi->trancher(EtatDuRappel::Abandonne, $motif ?? MotifDuRappel::SeanceAnnulee);

            return;
        }

        $compte->notify($redaction->pour($envoi, $seance, $compte, $ecole));
        $envoi->trancher(EtatDuRappel::Envoye);
    }

    /** Ni l'adresse ni le contenu n'entrent au journal : la ligne suffit à retrouver le rappel. */
    public function failed(Throwable $exception): void
    {
        app(CaughtExceptionLog::class)->error('Job EnvoyerLeRappelDeSeance failed', $exception, [
            'envoi_de_rappel_id' => $this->envoiId,
        ]);
        EnvoiDeRappel::query()->withoutGlobalScopes()->find($this->envoiId)?->trancher(EtatDuRappel::Echec, MotifDuRappel::EnvoiRefuse);
    }
}
