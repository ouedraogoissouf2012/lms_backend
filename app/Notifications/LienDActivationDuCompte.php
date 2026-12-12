<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\RaisonDuLien;
use App\Enums\Role;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Le courriel qui porte un lien d'activation (Brevo, par le mailer SMTP).
 *
 * - #1620, `ouverture_ecole` : le titulaire d'une école qu'on vient d'ouvrir. Le lien est celui que le supradmin a
 *   reçu en secours : il n'y en a qu'un.
 * - #1883, `compte_cree` : un compte créé par l'école. Le courriel nomme le rôle et l'école (« Votre compte élève à
 *   l'école X »).
 *
 * Le courriel dit l'école, la durée du lien et son usage unique, rien d'autre. Envoyé depuis la tâche
 * `EnvoyerLeLienDActivation`, qui tourne déjà en file.
 *
 * En français quelle que soit `APP_LOCALE` (patron de `LienDeReinitialisationDuMotDePasse`).
 */
final class LienDActivationDuCompte extends Notification
{
    public function __construct(
        private readonly string $lien,
        private readonly string $ecole,
        private readonly int $jours,
        private readonly RaisonDuLien $raison = RaisonDuLien::OuvertureDEcole,
        private readonly ?Role $role = null,
    ) {
        $this->locale = 'fr';
    }

    /** @return list<string> */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        $message = (new MailMessage)->greeting('Bonjour,');

        $message = $this->raison === RaisonDuLien::OuvertureDEcole
            ? $message->subject("Votre école {$this->ecole} est ouverte")
                ->line("Votre demande d'ouverture a été acceptée : l'école {$this->ecole} est ouverte, et vous en êtes l'administrateur.")
            : $message->subject("Votre compte {$this->libelleDuRole()} à l'école {$this->ecole}")
                ->line("L'école {$this->ecole} vous a créé un compte {$this->libelleDuRole()}.");

        return $message
            ->line('Pour accéder à votre espace, choisissez votre mot de passe.')
            ->action('Activer mon compte', $this->lien)
            ->line("Ce lien est valable {$this->jours} jours et ne sert qu'une fois.")
            ->salutation('À bientôt.');
    }

    private function libelleDuRole(): string
    {
        return match ($this->role) {
            Role::Etudiant => 'élève',
            Role::Enseignant => 'enseignant',
            Role::Coordinateur => 'coordinateur',
            Role::Admin, Role::SuperAdmin => 'administrateur',
            default => 'utilisateur',
        };
    }
}
