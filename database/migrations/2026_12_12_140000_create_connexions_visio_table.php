<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #1885 — les intervalles de connexion d'un participant à la visio d'une séance (ARRÊT 1 validé le 12/12).
 *
 * `esbtp_attendance` ne garde qu'UNE ligne par (séance, participant), et `joined_at` repart à chaque retour : le temps
 * des sessions précédentes y est perdu. Chaque session laisse ici son intervalle, ouvert à l'entrée (`sortie_at`
 * nulle) et fermé par le seul point de sortie (`AttendanceLifecycleService::disconnect`). Le cumul et la première
 * entrée s'en déduisent, et se recalculent si le seuil ou la base change.
 *
 * L'école en RESTRICT, comme toute table de `tenancy.institution_scoped_tables` ; la séance et le compte en cascade (un
 * intervalle ne survit ni à l'une ni à l'autre). Index de lecture : `(seance_id, user_id)`, la liste d'une séance et
 * l'intervalle ouvert d'un participant. Aucune reprise : une séance d'avant compte sa ligne comme un seul intervalle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connexions_visio', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('institution_id')->constrained('institutions')->restrictOnDelete();
            $table->foreignId('seance_id')->constrained('seances')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('entree_at');
            $table->timestamp('sortie_at')->nullable();

            $table->index(['seance_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connexions_visio');
    }
};
