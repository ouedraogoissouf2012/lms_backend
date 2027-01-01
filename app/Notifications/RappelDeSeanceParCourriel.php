<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Services\Rappels\RappelARediger;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/**
 * lms#1936 (R6) : le courriel de rappel d'une séance, selon la maquette validée le 25/12. Quatre variantes : pour
 * l'apprenant ou pour l'enseignant, premier rappel (la veille par défaut) ou second (15 min avant par défaut).
 *
 * - Les heures sont dans le fuseau de l'école, écrit en toutes lettres ; « aujourd'hui » et « demain » se lisent dans
 *   ce fuseau.
 * - Le bouton ouvre la fiche de séance, jamais la salle : la fiche vérifie l'accès.
 * - Désabonnement en un clic (décision P9) : `List-Unsubscribe` et `List-Unsubscribe-Post` (RFC 8058) visent l'API ;
 *   le lien du pied de page mène à la page du front, qui attend un clic.
 */
final class RappelDeSeanceParCourriel extends Notification
{
    public function __construct(
        public readonly RappelARediger $rappel,
        private readonly string $lienDeLaMessagerie,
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
        $rappel = $this->rappel;
        $mail = (new MailMessage)->subject($this->objet())->greeting("Bonjour {$rappel->nom},")->line($this->introduction());
        foreach ($this->details() as $ligne) {
            $mail->line($ligne);
        }
        $mail->action('Ouvrir la fiche de séance', $rappel->lienFiche);
        foreach ($this->pied() as $ligne) {
            $mail->line($ligne);
        }
        $lien = $this->lienDeLaMessagerie;

        return $mail->salutation($rappel->ecole)->withSymfonyMessage(static function (Email $message) use ($lien): void {
            $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$lien.'>');
            $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        });
    }

    private function objet(): string
    {
        $r = $this->rappel;
        $sujet = $r->pourLEnseignant ? "votre séance de {$r->matiere}" : $r->matiere;

        return $r->second
            ? "Dans {$this->delai(false)} : {$sujet} · {$r->classe}"
            : 'Rappel : '.$sujet.' '.($this->relatif() ?? 'le '.$this->jour($r->debut)).' à '.$this->heure($r->debut)." · {$r->classe}";
    }

    private function introduction(): string
    {
        $r = $this->rappel;
        $quand = ($this->relatif() === null ? 'le ' : $this->relatif().', ').$this->jour($r->debut);
        $horaire = $r->fin === null ? 'à '.$this->heure($r->debut) : 'de '.$this->heure($r->debut).' à '.$this->heure($r->fin);
        $bientot = "commence dans {$this->delai(true)}, à {$this->heure($r->debut)}.";

        return match (true) {
            $r->second && $r->pourLEnseignant => "Votre séance de {$r->matiere} en {$r->classe} {$bientot} Démarrez-la depuis la fiche de séance.",
            $r->second => "Votre séance de {$r->matiere} {$bientot} Rejoignez-la depuis la fiche de séance.",
            $r->pourLEnseignant => "Vous animez la séance de {$r->matiere} en {$r->classe} {$quand}, {$horaire}.",
            default => "Votre séance en direct de {$r->matiere} a lieu {$quand}, {$horaire}.",
        };
    }

    /** @return list<string> */
    private function details(): array
    {
        $r = $this->rappel;
        $plage = $this->heure($r->debut).($r->fin === null ? '' : ' – '.$this->heure($r->fin));

        return array_values(array_filter([
            $r->titre === null ? null : "Séance : {$r->titre}",
            'Date : '.$r->debut->settings(['locale' => 'fr'])->isoFormat('dddd D MMMM YYYY'),
            "Heure : {$plage}, {$r->fuseau->enClair()}",
            $r->animateur === null ? null : "Enseignant : {$r->animateur}",
            "Classe : {$r->classe}",
        ], static fn (?string $ligne): bool => $ligne !== null));
    }

    /** @return list<string> */
    private function pied(): array
    {
        $r = $this->rappel;

        return [
            $r->pourLEnseignant
                ? 'Vous ne pouvez pas assurer cette séance ? Prévenez la coordination de votre école.'
                : 'Vous ne pourrez pas y assister ? Si l’enseignant diffuse l’enregistrement, vous le retrouverez dans le LMS.',
            'Vous recevez ce courriel parce que '.($r->pourLEnseignant ? 'vous animez cette séance' : "vous faites partie de la classe {$r->classe}")
                ." à {$r->ecole} et que les rappels de séance sont activés sur votre compte.",
            "Ne plus recevoir les rappels de séance : {$r->lienDesabonnement}",
            "Gérer mes notifications : {$r->lienParametres}",
            'Message envoyé automatiquement, merci de ne pas y répondre.',
        ];
    }

    /** « aujourd’hui » ou « demain », lus dans le fuseau de l'école ; sinon `null`. */
    private function relatif(): ?string
    {
        $jour = $this->rappel->debut->toDateString();

        return match ($jour) {
            $this->rappel->envoyeLe->toDateString() => 'aujourd’hui',
            $this->rappel->envoyeLe->addDay()->toDateString() => 'demain',
            default => null,
        };
    }

    private function delai(bool $long): string
    {
        $minutes = $this->rappel->palierMinutes;
        if ($minutes % 60 === 0) {
            $heures = intdiv($minutes, 60);

            return $long ? $heures.($heures > 1 ? ' heures' : ' heure') : "{$heures} h";
        }

        return $minutes.($long ? ' minutes' : ' min');
    }

    private function jour(CarbonImmutable $instant): string
    {
        return $instant->settings(['locale' => 'fr'])->isoFormat('dddd D MMMM');
    }

    private function heure(CarbonImmutable $instant): string
    {
        return $instant->format('H:i');
    }
}
