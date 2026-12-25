<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Rappels de séance par courriel (lms#1936)
|--------------------------------------------------------------------------
|
| Les délais, les destinataires et le fuseau sont des réglages D'ÉCOLE (base). Ne vivent ici que les bornes
| de la plateforme.
|
*/

return [
    // Validité, en jours, du lien signé qui coupe les rappels d'un compte sans connexion (décision P9). Une valeur
    // absente ou illisible donne 60 (`LienDeDesabonnement::JOURS_PAR_DEFAUT`).
    'desabonnement_jours' => env('RAPPELS_DESABONNEMENT_JOURS', 60),
];
