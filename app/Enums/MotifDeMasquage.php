<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * frontend_lms#913 (F1) — pourquoi un enregistrement est masqué à un lecteur, par la règle de
 * `DiffusionDesEnregistrements` (#1917, ADR-1917-01). La valeur est celle que l'API rend.
 */
enum MotifDeMasquage: string
{
    /** Le lanceur, ou un apprenant entendu pendant l'enregistrement, n'accorde pas la Diffusion. */
    case NonDiffuse = 'non_diffuse';

    /** La Diffusion sans la Réutilisation, et le lecteur n'était pas dans la classe le jour du cours. */
    case ReserveAuxPresents = 'reserve_aux_presents';
}
