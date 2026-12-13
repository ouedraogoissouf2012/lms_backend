<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #1882 — l'état de l'envoi par courriel d'un lien, porté par SON jeton.
 *
 * Un jeton = un lien = un envoi. L'état vit donc ici, et non sur la demande d'ouverture d'école : un compte créé
 * par l'école (#1883) ou un lien renvoyé reçoit son propre jeton, donc son propre état, sans second foyer qui
 * finirait par diverger.
 *
 * - `envoi` : `en_file` | `envoye` | `echec` (`App\Enums\EtatDeLEnvoi`) ; `null` = aucun envoi posé (pas de canal
 *   de courriel, lien remis à la main). Ni le lien ni l'adresse n'y entrent.
 * - `envoi_le` : la date de la dernière transition.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('activation_tokens', 'envoi')) {
            return;
        }

        Schema::table('activation_tokens', function (Blueprint $table): void {
            $table->string('envoi', 16)->nullable()->after('consumed_at');
            $table->timestamp('envoi_le')->nullable()->after('envoi');
        });
    }

    public function down(): void
    {
        Schema::table('activation_tokens', function (Blueprint $table): void {
            $table->dropColumn(['envoi', 'envoi_le']);
        });
    }
};
