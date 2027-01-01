<?php

declare(strict_types=1);

namespace Tests\Feature\Rappels;

use App\Models\User;
use App\Notifications\RappelDeSeanceParCourriel;
use App\Services\Notification\Preferences\PreferencesDeRappel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mime\Email;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BrancheLeCanalDeCourriel;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\MonteUnRappelDeSeance;
use Tests\TestCase;

/**
 * lms#1936 (R6) : le courriel de rappel, tel que la maquette validée le 25/12 le décrit. Quatre variantes (apprenant ou
 * enseignant ; premier rappel ou second), les heures dans le fuseau de l'école, un bouton vers la fiche de séance dans
 * l'espace d'identifiants de l'école, et le désabonnement en un clic (`List-Unsubscribe`, RFC 8058) vers la porte de R1.
 *
 * Le courriel est lu sur la notification que la tâche a remise : `Notification::fake()`, aucun envoi.
 */
final class RappelDeSeanceParCourrielTest extends TestCase
{
    use ActsAsTenantUser;
    use BrancheLeCanalDeCourriel;
    use BuildsEcoleIndependante;
    use MonteUnRappelDeSeance;
    use RefreshDatabase;

    private const DEBUT = '2027-01-21 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-20 10:00:00');
        Notification::fake();
        $this->brancherLeCanal();
    }

    public function test_les_quatre_variantes_de_la_maquette(): void
    {
        [$ecole, $classe, $enseignant, $eleves] = $this->ecoleAutonome();
        $seance = $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        $this->passer();
        $veille = [$this->courriel($eleves[0]), $this->courriel($enseignant)];
        Carbon::setTestNow('2027-01-21 09:45:00');
        Notification::fake();
        $this->passer();
        $bientot = [$this->courriel($eleves[0]), $this->courriel($enseignant)];

        self::assertSame('Rappel : Mathématiques demain à 10:00 · Terminale D2', $veille[0]->subject);
        self::assertSame('Rappel : votre séance de Mathématiques demain à 10:00 · Terminale D2', $veille[1]->subject);
        self::assertSame('Dans 15 min : Mathématiques · Terminale D2', $bientot[0]->subject);
        self::assertSame('Dans 15 min : votre séance de Mathématiques · Terminale D2', $bientot[1]->subject);

        self::assertContains('Votre séance en direct de Mathématiques a lieu demain, jeudi 21 janvier, de 10:00 à 12:00.', $veille[0]->introLines);
        self::assertContains('Vous animez la séance de Mathématiques en Terminale D2 demain, jeudi 21 janvier, de 10:00 à 12:00.', $veille[1]->introLines);
        self::assertContains('Votre séance de Mathématiques commence dans 15 minutes, à 10:00. Rejoignez-la depuis la fiche de séance.', $bientot[0]->introLines);
        self::assertContains('Votre séance de Mathématiques en Terminale D2 commence dans 15 minutes, à 10:00. Démarrez-la depuis la fiche de séance.', $bientot[1]->introLines);

        foreach ([...$veille, ...$bientot] as $rang => $mail) {
            self::assertSame('Ouvrir la fiche de séance', $mail->actionText, (string) $rang);
            self::assertSame('https://lms.test/seances/'.$seance->id, $mail->actionUrl, (string) $rang);
            self::assertContains('Date : jeudi 21 janvier 2027', $mail->introLines, (string) $rang);
            self::assertContains('Heure : 10:00 – 12:00, heure d’Abidjan (GMT)', $mail->introLines, (string) $rang);
            self::assertContains('Message envoyé automatiquement, merci de ne pas y répondre.', $mail->outroLines, (string) $rang);
            self::assertSame('Lycée Les Bougainvilliers', $mail->salutation, (string) $rang);
        }
        self::assertSame('Bonjour Mariam Traoré,', $veille[0]->greeting);
        self::assertSame('Bonjour Koffi Yao,', $veille[1]->greeting);
        self::assertContains('Enseignant : Koffi Yao', $veille[0]->introLines);
        self::assertNotContains('Enseignant : Koffi Yao', $veille[1]->introLines);
        self::assertContains('Vous ne pouvez pas assurer cette séance ? Prévenez la coordination de votre école.', $veille[1]->outroLines);
        self::assertContains('Gérer mes notifications : https://lms.test/student/settings', $veille[0]->outroLines);
        self::assertContains('Gérer mes notifications : https://lms.test/teacher/settings', $veille[1]->outroLines);
    }

    public function test_les_heures_et_le_jour_dans_le_fuseau_de_l_ecole(): void
    {
        [$ecole, $classe, $enseignant, $eleves] = $this->ecoleAutonome();
        $this->regler($ecole, [], 'Africa/Lagos');
        // 23:30 UTC le jeudi 21 : 00:30 le vendredi 22 à GMT+1. Le premier rappel part le 20 à 23:30 UTC, le 21 à GMT+1.
        $this->seanceLocale($ecole, $classe, $enseignant, '2027-01-21 23:30:00');
        Carbon::setTestNow('2027-01-20 23:30:00');

        $this->passer();
        $mail = $this->courriel($eleves[0]);

        self::assertSame('Rappel : Mathématiques demain à 00:30 · Terminale D2', $mail->subject);
        self::assertContains('Votre séance en direct de Mathématiques a lieu demain, vendredi 22 janvier, de 00:30 à 02:30.', $mail->introLines);
        self::assertContains('Date : vendredi 22 janvier 2027', $mail->introLines);
        self::assertContains('Heure : 00:30 – 02:30, heure de Cotonou (GMT+1)', $mail->introLines);
    }

    public function test_l_en_tete_de_desabonnement_mene_a_la_porte_de_r1(): void
    {
        [$ecole, $classe, $enseignant, $eleves] = $this->ecoleAutonome();
        $this->seanceLocale($ecole, $classe, $enseignant, self::DEBUT);
        $this->passer();
        $mail = $this->courriel($eleves[0]);

        // Les en-têtes que Laravel pose sur le message Symfony au moment de l'envoi (`withSymfonyMessage`).
        $message = new Email;
        foreach ($mail->callbacks as $poser) {
            $poser($message);
        }
        $entetes = $message->getHeaders();
        self::assertSame('List-Unsubscribe=One-Click', $entetes->get('List-Unsubscribe-Post')?->getBodyAsString());
        $entete = (string) $entetes->get('List-Unsubscribe')?->getBodyAsString();
        self::assertMatchesRegularExpression('#^<(https?://[^>]+/api/rappels/desabonnement/'.$eleves[0]->id.'\?[^>]+)>$#', $entete);
        $lien = substr($entete, 1, -1);

        // Le client de messagerie poste le corps de la RFC 8058, sans connexion.
        $this->anonyme()->post($lien, ['List-Unsubscribe' => 'One-Click'])
            ->assertOk()->assertJsonPath('data.rappels_de_seance', false);
        self::assertFalse($this->app->make(PreferencesDeRappel::class)->actifs($eleves[0]->refresh()));
        self::assertNotEmpty(array_filter($mail->outroLines, static fn (mixed $ligne): bool => is_string($ligne)
            && str_starts_with($ligne, 'Ne plus recevoir les rappels de séance : https://lms.test/rappels/desabonnement/'.$eleves[0]->id.'?')));
    }

    public function test_l_ecole_klassci_ouvre_la_fiche_par_son_identifiant_klassci(): void
    {
        [, $seance, $enseignant, $eleve] = $this->ecoleKlassci(self::DEBUT);

        $this->passer();

        foreach ([$eleve, $enseignant] as $compte) {
            self::assertSame('https://lms.test/seances/4821', $this->courriel($compte)->actionUrl);
        }
        self::assertNotSame(4_821, $seance->id, 'l\'identifiant local diffère : le test discrimine les deux espaces');
    }

    private function courriel(User $compte): MailMessage
    {
        $mail = null;
        Notification::assertSentTo($compte, RappelDeSeanceParCourriel::class, static function (RappelDeSeanceParCourriel $rappel) use ($compte, &$mail): bool {
            $mail = $rappel->toMail($compte);

            return true;
        });
        self::assertInstanceOf(MailMessage::class, $mail);

        return $mail;
    }
}
