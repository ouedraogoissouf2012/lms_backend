<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Enums\EtatDuRappel;
use App\Models\EnvoiDeRappel;
use App\Support\Config\LecteurDEntiers;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Config\Repository;

/**
 * lms#1936 (R6) : combien de rappels de séance peuvent partir AUJOURD'HUI. Le fournisseur (Brevo) plafonne les
 * courriels du COMPTE par jour ; au-delà, il refuse tout, liens d'activation compris (#1883).
 *
 * Plafond des rappels = offre du jour − marge. La marge reste aux autres courriels, d'abord aux liens d'activation ;
 * elle ne descend jamais sous {@see MARGE_MINIMALE}, quoi que dise la configuration, et quelle que soit l'offre. Une
 * offre plus petite que la marge ne laisse rien aux rappels.
 *
 * Les valeurs viennent de `config/rappels.php`. Leur défaut (l'offre gratuite) attend la réponse du user sur l'offre
 * Brevo du compte.
 *
 * Le jour est celui de l'horloge de l'application (UTC) ; la plateforme partage UN compte d'envoi, le plafond compte
 * donc les rappels de TOUTES les écoles.
 */
final class PlafondDesRappels
{
    public const MARGE_MINIMALE = 50;

    /** L'offre gratuite de Brevo, à défaut de `rappels.courriels_par_jour`. */
    public const OFFRE_PAR_DEFAUT = 300;

    public function __construct(
        private readonly Repository $config,
        private readonly LecteurDEntiers $entiers,
    ) {}

    /** Le nombre de rappels autorisés sur une journée entière. */
    public function duJour(): int
    {
        $offre = $this->entiers->positif($this->config->get('rappels.courriels_par_jour'), self::OFFRE_PAR_DEFAUT);
        $marge = $this->entiers->auMoins($this->config->get('rappels.marge_activation'), self::MARGE_MINIMALE);

        return max(0, $offre - $marge);
    }

    /** Ce qui reste à prendre aujourd'hui : le plafond moins les rappels pris depuis minuit. */
    public function restant(CarbonInterface $maintenant): int
    {
        $pris = EnvoiDeRappel::query()->withoutGlobalScopes()
            ->where('created_at', '>=', $maintenant->copy()->startOfDay())
            ->whereIn('etat', EtatDuRappel::auPlafond())
            ->count();

        return max(0, $this->duJour() - $pris);
    }
}
