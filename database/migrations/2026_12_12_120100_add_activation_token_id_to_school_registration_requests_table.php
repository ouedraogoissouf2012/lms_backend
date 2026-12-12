<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #1882 — la demande validée désigne LE jeton dont le lien a été remis à son titulaire.
 *
 * Comme `institution_id`, c'est un RÉSULTAT de la validation, jamais une donnée du client. Il permet de lire
 * l'état de l'envoi du lien d'une demande traitée. Le « dernier jeton » du titulaire ne le permettrait pas :
 * activation et réinitialisation partagent `activation_tokens`.
 *
 * `nullOnDelete` : une purge des jetons ne doit pas emporter la demande, qui reste une trace de la décision.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('school_registration_requests', 'activation_token_id')) {
            return;
        }

        Schema::table('school_registration_requests', function (Blueprint $table): void {
            $table->foreignId('activation_token_id')->nullable()->after('institution_id')
                ->constrained('activation_tokens')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('school_registration_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('activation_token_id');
        });
    }
};
