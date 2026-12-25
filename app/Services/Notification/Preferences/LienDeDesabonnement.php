<?php

declare(strict_types=1);

namespace App\Services\Notification\Preferences;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Support\Config\LecteurDEntiers;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Carbon;

/**
 * Le lien qui coupe les rappels de séance d'UN compte sans connexion (lms#1936, décision P9).
 *
 * Une seule signature, deux adresses :
 * - {@see pourLaMessagerie()} : l'API, pour l'en-tête `List-Unsubscribe`. La messagerie y poste d'elle-même
 *   (`List-Unsubscribe-Post: List-Unsubscribe=One-Click`, RFC 8058) ;
 * - {@see pourLaPage()} : la page du front, qui attend un CLIC avant de poster vers la même porte. Un antivirus qui
 *   ouvre le lien ne coupe donc rien.
 *
 * La signature est celle de Laravel, RELATIVE au chemin (`signed:relative`) : elle vaut quel que soit l'hôte par
 * lequel la requête arrive. Elle lie le compte (dans le chemin) et l'échéance (`expires`) : la changer, ou viser un
 * autre compte, rend un 403. Elle expire, comme toute adresse signée du LMS (note de conformité, § 5).
 */
final class LienDeDesabonnement
{
    public const ROUTE = 'rappels.desabonnement';

    /** Durée de validité d'un lien, à défaut de `rappels.desabonnement_jours`. */
    public const JOURS_PAR_DEFAUT = 60;

    private const PAGE = '/rappels/desabonnement/';

    public function __construct(
        private readonly UrlGenerator $urls,
        private readonly Repository $config,
        private readonly LecteurDEntiers $entiers,
    ) {}

    /** L'adresse ABSOLUE de l'API, pour l'en-tête `List-Unsubscribe`. */
    public function pourLaMessagerie(User $compte): string
    {
        return $this->urls->to($this->cheminSigne($compte));
    }

    /**
     * L'adresse de la page du front : le même compte et la même signature, que la page renvoie telle quelle à
     * l'API. Sans adresse du front, un refus bruyant plutôt qu'un lien mort (même règle que `ActivationLinkBuilder`).
     *
     * @throws BusinessException 503 si `ACTIVATION_URL_FRONT` n'est pas posée
     */
    public function pourLaPage(User $compte): string
    {
        $base = $this->config->get('activation.url_front');
        if (! is_string($base) || trim($base) === '') {
            throw new BusinessException('L\'adresse de l\'application web n\'est pas configurée (ACTIVATION_URL_FRONT).', 503);
        }

        $requete = parse_url($this->cheminSigne($compte), PHP_URL_QUERY);

        return rtrim(trim($base), '/').self::PAGE.$compte->id.'?'.(is_string($requete) ? $requete : '');
    }

    /** `/api/rappels/desabonnement/{compte}?expires=…&signature=…`, signé sur le chemin seul. */
    private function cheminSigne(User $compte): string
    {
        $jours = $this->entiers->positif($this->config->get('rappels.desabonnement_jours'), self::JOURS_PAR_DEFAUT);

        return $this->urls->temporarySignedRoute(self::ROUTE, Carbon::now()->addDays($jours), ['compte' => $compte->id], false);
    }
}
