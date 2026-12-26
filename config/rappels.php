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

    // R6 : le plafond des envois (`PlafondDesRappels`). L'offre du compte d'envoi, en courriels par jour, pour TOUTE la
    // plateforme ; 300 est l'offre gratuite de Brevo. EN ATTENTE de la réponse du user sur l'offre réelle.
    'courriels_par_jour' => env('COURRIELS_PAR_JOUR', 300),

    // La part de l'offre que les rappels ne prennent jamais : elle reste aux liens d'activation (#1883) et aux autres
    // courriels. Une valeur sous 50 (`PlafondDesRappels::MARGE_MINIMALE`) est relevée à 50.
    'marge_activation' => env('RAPPELS_MARGE_ACTIVATION', 100),
];
