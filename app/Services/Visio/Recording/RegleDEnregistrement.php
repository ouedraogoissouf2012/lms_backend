<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

/**
 * #1917 — ce que les consentements du lanceur et des apprenants entendus permettent pour UN
 * enregistrement, lu à l'instant présent ({@see ReglesDesEnregistrements}).
 */
final readonly class RegleDEnregistrement
{
    public function __construct(
        /** Le compte qui a lancé l'enregistrement ; `null` s'il est inconnu. */
        public ?int $lanceur,
        /** Le lanceur a accordé la Diffusion. */
        public bool $diffuse,
        /** Le lanceur a accordé la Réutilisation. */
        public bool $reutilisable,
        /** La classe (`classes.id`) de la leçon qui porte la vidéo ; `null` si inconnue. */
        public ?int $classeId,
        /** Le jour du cours (`Y-m-d`) ; `null` s'il est inconnu. */
        public ?string $jourDuCours,
    ) {}

    /**
     * Sans Réutilisation, la vidéo n'est montrée qu'aux élèves présents dans la classe le jour du
     * cours. Un jour inconnu, d'un côté ou de l'autre, ne prouve aucune présence : refusé (ADR-1917-01).
     */
    public function presentLeJourDuCours(?string $arrivee): bool
    {
        return $arrivee !== null && $this->jourDuCours !== null && $arrivee <= $this->jourDuCours;
    }
}
