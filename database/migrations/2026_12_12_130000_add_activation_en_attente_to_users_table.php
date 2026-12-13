<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #1883 — un compte créé par l'école attend son activation : personne ne connaît son mot de passe tant que la personne
 * n'a pas suivi son lien.
 *
 * Un marqueur POSITIF, à `false` par défaut : aucune reprise de données. Les comptes existants (KLASSCI compris)
 * gardent leur accès, et aucune erreur de reprise ne peut fermer une connexion en production. Une colonne
 * `activated_at` aurait imposé de dater TOUS les comptes existants.
 *
 * - Posé à `true` à la création sans mot de passe : compte créé par la gestion, compte importé, titulaire d'une école
 *   validée.
 * - Remis à `false` quand un mot de passe est posé : par un lien (`ActivationController`, activation ou
 *   réinitialisation), ou par l'administration (#1275).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'activation_en_attente')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('activation_en_attente')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('activation_en_attente');
        });
    }
};
