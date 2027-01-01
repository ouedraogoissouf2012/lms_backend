<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * lms#1936 (R6) — pourquoi un rappel n'est pas parti. La tâche relit tout au moment d'envoyer (décision P11) : ce qui a
 * changé depuis la prise l'emporte.
 */
enum MotifDuRappel: string
{
    /** Supprimée, inactive ou archivée. */
    case SeanceAnnulee = 'seance_annulee';
    /** L'heure de début n'est plus celle de la prise : le rappel de la nouvelle heure est pris à part. */
    case SeanceDeplacee = 'seance_deplacee';
    /** Jamais d'envoi à partir du début de la séance. */
    case SeanceCommencee = 'seance_commencee';
    case EcoleDesactivee = 'ecole_desactivee';
    /** Les réglages de l'école ne prévoient plus ce rappel (coupés, palier, destinataires, séances facultatives). */
    case HorsDesReglages = 'hors_des_reglages';
    /** Le compte a coupé ses rappels (préférence de R1). */
    case RappelsCoupes = 'rappels_coupes';
    /** Le compte est supprimé, sans adresse ou en attente d'activation. */
    case CompteInjoignable = 'compte_injoignable';
    /** Le relais a refusé le courriel au dernier essai. */
    case EnvoiRefuse = 'envoi_refuse';
}
