<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

/**
 * #1917, PR-5 — la politique de captation, servie au client modérateur avec ses CONSIGNES pour la durée
 * de l'enregistrement.
 *
 * Jibri filme la page que rend son propre navigateur et enregistre tout ce qu'il entend : aucun réglage
 * du dépôt ne choisit qui est capté (ADR-1917-01). C'est donc le client du modérateur qui applique la
 * politique, pendant l'enregistrement seulement :
 * - `couper_micros_apprenants` : modération audio de Jitsi (`toggleModeration`, `audio`) ;
 * - `couper_cameras_apprenants` : modération vidéo (`toggleModeration`, `video`) ;
 * - `enregistreur_suit_l_enseignant` : `setFollowMe` avec `recorderOnly`, pour que l'enregistreur montre
 *   la vue de l'enseignant et son partage d'écran, jamais la mosaïque.
 *
 * Tout se lit dans `config/visio.php` ({@see RecordingConsentGuard::defaultLayout()}) : rien n'est écrit
 * en dur côté front, et changer la configuration change les consignes servies.
 */
final class PolitiqueDeCaptation
{
    public function __construct(private readonly RecordingConsentGuard $consents) {}

    /**
     * @return array{
     *     capture_teacher_view: bool,
     *     capture_screen_share: bool,
     *     capture_learner_tiles: bool,
     *     capture_learner_audio: bool,
     *     pendant_l_enregistrement: array{couper_micros_apprenants: bool, couper_cameras_apprenants: bool, enregistreur_suit_l_enseignant: bool}
     * }
     */
    public function servie(): array
    {
        $politique = $this->consents->defaultLayout();

        return $politique + [
            'pendant_l_enregistrement' => [
                'couper_micros_apprenants' => ! $politique['capture_learner_audio'],
                'couper_cameras_apprenants' => ! $politique['capture_learner_tiles'],
                // Les vignettes des apprenants ne sont pas captées : l'enregistreur suit l'enseignant.
                'enregistreur_suit_l_enseignant' => ! $politique['capture_learner_tiles'],
            ],
        ];
    }
}
