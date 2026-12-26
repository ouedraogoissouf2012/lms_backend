<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Enums\MotifDuRappel;
use App\Models\EnvoiDeRappel;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Notification\Preferences\PreferencesDeRappel;
use Carbon\CarbonInterface;

/**
 * lms#1936 (R6) : un rappel de séance doit-il partir ? LA règle, lue deux fois : par la commande, qui prend les envois,
 * et par la tâche, qui RELIT tout au moment d'envoyer (décision P11). Ce qui a changé entre les deux l'emporte.
 *
 * - La séance : supprimée, inactive ou archivée (annulée) ; commencée (jamais d'envoi à partir du début).
 * - L'école : désactivée ; rappels coupés, ou séance facultative hors de ses réglages.
 * - L'envoi (à la tâche seulement) : séance déplacée depuis la prise ; palier ou destinataire que les réglages ne
 *   prévoient plus ; compte injoignable ; rappels coupés par le compte.
 */
final class RegleDuRappel
{
    public function __construct(private readonly PreferencesDeRappel $preferences) {}

    /** Les réglages de rappel de l'école, lus sur la ligne déjà chargée (aucune requête). */
    public static function reglagesDe(?Institution $ecole): ReglagesDesRappels
    {
        $reglages = $ecole?->settings;

        return ReglagesDesRappels::depuis(is_array($reglages) ? ($reglages[ReglagesDesRappels::CLE] ?? null) : null);
    }

    /** Un courriel peut-il atteindre ce compte ? Une adresse, et un compte activé (#1883). */
    public static function joignable(User $compte): bool
    {
        return is_string($compte->email) && trim($compte->email) !== '' && ! $compte->activation_en_attente;
    }

    /** Ce qui écarte toute la séance, ou `null`. */
    public function pourLaSeance(?Seance $seance, ?Institution $ecole, ReglagesDesRappels $reglages, CarbonInterface $maintenant): ?MotifDuRappel
    {
        if (! $seance instanceof Seance || $seance->trashed() || ! $seance->is_active || $seance->archived_at !== null) {
            return MotifDuRappel::SeanceAnnulee;
        }
        if (! $seance->date_seance instanceof CarbonInterface || $maintenant->greaterThanOrEqualTo($seance->date_seance)) {
            return MotifDuRappel::SeanceCommencee;
        }
        if (! $ecole instanceof Institution || ! $ecole->is_active) {
            return MotifDuRappel::EcoleDesactivee;
        }
        if (! $reglages->actifs || ($seance->facultative && ! $reglages->facultatives)) {
            return MotifDuRappel::HorsDesReglages;
        }

        return null;
    }

    /** Ce qui écarte CET envoi au moment de l'envoyer, ou `null`. */
    public function pourLEnvoi(EnvoiDeRappel $envoi, ?Seance $seance, ?User $compte, ?Institution $ecole, CarbonInterface $maintenant): ?MotifDuRappel
    {
        $reglages = self::reglagesDe($ecole);
        $motif = $this->pourLaSeance($seance, $ecole, $reglages, $maintenant);
        if ($motif !== null || ! $seance instanceof Seance) {
            return $motif ?? MotifDuRappel::SeanceAnnulee;
        }
        if (! $seance->date_seance instanceof CarbonInterface || ! $seance->date_seance->equalTo($envoi->debut_vise)) {
            return MotifDuRappel::SeanceDeplacee;
        }
        if (! $compte instanceof User || ! self::joignable($compte)) {
            return MotifDuRappel::CompteInjoignable;
        }
        // L'enseignant suit son réglage ; tout autre destinataire, celui des apprenants (#964 : jamais `isStudent()`
        // pour restreindre, un rôle non reconnu passerait).
        $prevu = $compte->isTeacher() ? $reglages->enseignant : $reglages->apprenants;
        if (! $prevu || ! in_array($envoi->palier_minutes, $reglages->paliers(), true)) {
            return MotifDuRappel::HorsDesReglages;
        }

        return $this->preferences->actifs($compte) ? null : MotifDuRappel::RappelsCoupes;
    }
}
