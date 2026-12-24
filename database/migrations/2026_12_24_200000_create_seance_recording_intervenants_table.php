<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #1917, PR-3 — les INTERVENANTS d'un enregistrement : les apprenants à qui le modérateur a donné la
 * parole pendant qu'il tournait, après vérification de leur Captation et de leur Diffusion. Leurs
 * retraits ultérieurs comptent comme ceux du lanceur (ADR-1917-01, point 7).
 *
 * Additive. L'apprenant est en `restrictOnDelete`, comme dans `consents` : la ligne est la preuve qu'il
 * est dans le fichier. Le compte qui la porte a de toute façon des consentements, qui l'épargnent déjà
 * de la purge des comptes. L'enregistrement est en `cascadeOnDelete` : sa purge emporte ses intervenants.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seance_recording_intervenants', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('institution_id')->constrained('institutions')->restrictOnDelete();
            $table->foreignId('seance_recording_id')->constrained('seance_recordings')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['seance_recording_id', 'user_id']);
            $table->index(['institution_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seance_recording_intervenants');
    }
};
