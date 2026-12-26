<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Jobs\EnvoyerLeRappelDeSeance;
use App\Models\Seance;
use App\Models\User;
use App\Services\Mail\CanalDeCourriel;
use Carbon\CarbonImmutable;

/**
 * lms#1936 (R6) : un passage de `seances:rappeler`. Pour chaque séance à rappeler et chaque palier dû, chaque
 * destinataire est PRIS ({@see PriseDesEnvois}), puis une tâche est mise en file pour lui seul.
 *
 * - Sans canal de courriel ({@see CanalDeCourriel}), rien n'est pris : aucune ligne ne resterait « en file » sans
 *   tâche pour la trancher.
 * - Le plafond du jour ({@see PlafondDesRappels}) arrête la prise : au-delà, rien de plus n'est mis en file, et la
 *   marge des liens d'activation reste entière.
 */
final class TourneeDesRappels
{
    private int $restant = 0;

    private int $pris = 0;

    public function __construct(
        private readonly CanalDeCourriel $canal,
        private readonly SeancesARappeler $seances,
        private readonly DestinatairesDuRappel $destinataires,
        private readonly PriseDesEnvois $prise,
        private readonly PlafondDesRappels $plafond,
    ) {}

    public function passer(CarbonImmutable $maintenant): BilanDeLaTournee
    {
        if (! $this->canal->estDisponible()) {
            return new BilanDeLaTournee(canal: false, pris: 0, plafondAtteint: false);
        }

        $this->restant = $this->plafond->restant($maintenant);
        $this->pris = 0;
        foreach ($this->seances->a($maintenant) as [$seance, $reglages]) {
            $dus = $seance->date_seance === null ? [] : EcheancesDuRappel::dus($seance->date_seance, $reglages->paliers(), $maintenant);
            $comptes = $dus === [] ? [] : $this->destinataires->de($seance, $reglages);
            foreach ($dus as $palier) {
                if (! $this->prendreLePalier($seance, $palier, $comptes)) {
                    return new BilanDeLaTournee(canal: true, pris: $this->pris, plafondAtteint: true);
                }
            }
        }

        return new BilanDeLaTournee(canal: true, pris: $this->pris, plafondAtteint: false);
    }

    /**
     * @param  list<User>  $comptes
     * @return bool faux quand le plafond du jour arrête la prise
     */
    private function prendreLePalier(Seance $seance, int $palier, array $comptes): bool
    {
        $deja = array_flip($this->prise->dejaPris($seance, $palier));
        foreach ($comptes as $compte) {
            if (isset($deja[(int) $compte->id])) {
                continue;
            }
            if ($this->restant <= 0) {
                return false;
            }
            $envoi = $this->prise->prendre($seance, (int) $compte->id, $palier);
            if ($envoi !== null) {
                EnvoyerLeRappelDeSeance::dispatch($envoi);
                $this->restant--;
                $this->pris++;
            }
        }

        return true;
    }
}
