<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\EtatDeLEnvoi;
use App\Enums\RaisonDuLien;
use App\Models\Institution;
use App\Models\User;
use App\Notifications\LienDActivationDuCompte;
use App\Services\Activation\SuiviDeLEnvoi;
use App\Services\Activation\UsageDuJeton;
use App\Support\Logging\CaughtExceptionLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * #1620 — envoie au titulaire d'une école qu'on vient d'ouvrir son lien d'activation.
 *
 * ## UN jeton, UN lien
 *
 * `ActivationTokenService::emettre()` invalide les jetons précédents du compte : émettre ici un
 * second jeton, comme le fait `EnvoyerLeLienDeReinitialisation`, tuerait le lien que le supradmin
 * a reçu en secours. La tâche transporte donc le lien déjà émis, et rien n'est réémis.
 *
 * ## Une charge CHIFFRÉE
 *
 * La file est en base (`QUEUE_CONNECTION=database`) : sans `ShouldBeEncrypted`, le jeton en clair
 * dormirait dans `jobs.payload`. Chiffrée par la clé de l'application, la charge ne le montre pas.
 *
 * ## Trois tentatives, l'inverse de la réinitialisation
 *
 * `EnvoyerLeLienDeReinitialisation` n'a qu'une tentative : rejouée, elle émettrait un nouveau
 * jeton, et son anti-bombardement la ferait taire. Ici, rien n'est émis : une tentative rejouée
 * après une panne SMTP renvoie le MÊME lien. Trois essais espacés couvrent une panne passagère de
 * Brevo ; au-delà, la tâche reste dans `failed_jobs`, et le supradmin garde le lien de secours.
 *
 * Le titulaire se retrouve par SA CLÉ et son école, filtrées explicitement, sans tenant (#880).
 *
 * ## L'état de l'envoi est écrit sur le jeton (#1882)
 *
 * - `handle` réussi → `envoye` : le relais SMTP a ACCEPTÉ le courriel (la notification n'est pas en file). Le LMS
 *   ne sait pas s'il est arrivé, et l'état ne le prétend pas.
 * - Titulaire ou école introuvable → `echec`, sans nouvel essai : un essai de plus ne les ferait pas réapparaître.
 *   Avant #1882, ce cas finissait en silence, comme une réussite.
 * - Dernier essai épuisé (`failed`) → `echec`. Entre deux essais, l'état reste `en_file`.
 *
 * `jetonId` est `null` pour une tâche mise en file avant #1882 : sa charge ne porte pas la propriété, que
 * `SerializesModels::__unserialize()` laisse alors NON INITIALISÉE. {@see self::jeton()} la lit par `isset`. Même
 * règle pour `raison` (#1883), lue par {@see self::raisonLue()} : `ouverture_ecole` par défaut.
 *
 * ## Un titulaire, ou tout compte créé par l'école (#1883)
 *
 * La tâche sert les deux : la raison ne choisit que le texte du courriel.
 */
final class EnvoyerLeLienDActivation implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Rester dans le budget de drain (`queue:work --max-time=55`, #539). */
    public int $timeout = 50;

    public function __construct(
        public readonly int $titulaireId,
        public readonly int $institutionId,
        public readonly string $lien,
        public readonly ?int $jetonId = null,
        public readonly ?RaisonDuLien $raison = null,
    ) {
        $this->onQueue('high');
    }

    public function handle(SuiviDeLEnvoi $suivi): void
    {
        $titulaire = User::query()->withoutGlobalScope('institution')
            ->whereKey($this->titulaireId)
            ->where('institution_id', $this->institutionId)
            ->first();
        $ecole = Institution::query()->whereKey($this->institutionId)->value('name');

        if (! $titulaire instanceof User || ! is_string($ecole)) {
            $suivi->poser($this->jeton(), EtatDeLEnvoi::Echec);

            return;
        }

        $titulaire->notify(new LienDActivationDuCompte($this->lien, $ecole, UsageDuJeton::joursDActivation(), $this->raisonLue(), $titulaire->asRoleEnum()));
        $suivi->poser($this->jeton(), EtatDeLEnvoi::Envoye);
    }

    /**
     * Ni le lien ni l'adresse n'entrent au journal : l'école suffit à situer la panne (SMTP, Brevo). Le journal
     * d'abord : si la base est la panne, l'écriture de l'état échouera, et le diagnostic doit déjà être écrit.
     */
    public function failed(Throwable $exception): void
    {
        app(CaughtExceptionLog::class)->error('Job EnvoyerLeLienDActivation failed', $exception, [
            'institution_id' => $this->institutionId,
        ]);

        app(SuiviDeLEnvoi::class)->poser($this->jeton(), EtatDeLEnvoi::Echec);
    }

    private function jeton(): ?int
    {
        return isset($this->jetonId) ? $this->jetonId : null;
    }

    /** #1883 : une charge d'avant n'a pas de raison ; elle ne servait qu'aux titulaires d'école. */
    private function raisonLue(): RaisonDuLien
    {
        return isset($this->raison) ? $this->raison : RaisonDuLien::OuvertureDEcole;
    }
}
