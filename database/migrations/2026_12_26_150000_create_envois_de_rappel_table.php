<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * lms#1936 (R6) — un rappel de séance par courriel : UNE ligne par destinataire, palier et début visé.
 *
 * Additive. La clé unique `(seance_id, user_id, palier_minutes, debut_vise)` est la prise de l'envoi : la commande
 * l'écrit par `insertOrIgnore`, et seule la ligne insérée met une tâche en file. Deux passages, ou deux serveurs, ne
 * prennent donc jamais deux fois le même rappel. Le début visé en fait partie : une séance déplacée reçoit son rappel
 * à sa nouvelle heure, et la tâche de l'ancienne heure l'abandonne.
 *
 * `etat` : `en_file`, `envoye`, `echec` ou `abandonne` (`EtatDuRappel`), avec son `motif` (`MotifDuRappel`). La ligne
 * suit la séance et le compte (`cascadeOnDelete`) ; l'école est en RESTRICT, comme toute table déclarée
 * (`database/tenancy/1936-envois-de-rappel.php`, #583, #1868).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('envois_de_rappel', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('institution_id')->constrained('institutions')->restrictOnDelete();
            $table->foreignId('seance_id')->constrained('seances')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('palier_minutes');
            $table->dateTime('debut_vise');
            $table->string('etat', 16);
            $table->string('motif', 32)->nullable();
            $table->timestamps();

            // Nommés : les noms par défaut dépassent les 64 caractères d'un identifiant MySQL (erreur 1059).
            $table->unique(['seance_id', 'user_id', 'palier_minutes', 'debut_vise'], 'envois_rappel_prise_unique');
            // Le plafond du jour compte les lignes prises depuis minuit, par état.
            $table->index(['created_at', 'etat'], 'envois_rappel_jour_etat_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envois_de_rappel');
    }
};
