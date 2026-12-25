<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * front#914, lms#1936 (R1) — la préférence de notification d'un compte, enregistrée sur le serveur. Avant, les
 * Paramètres la gardaient dans le seul navigateur, et aucun envoi ne pouvait la respecter.
 *
 * Additive. Une ligne au plus par compte (`unique`), écrite à la première décision : sans ligne, les rappels de
 * séance sont actifs (décision P8 de la maquette validée le 25/12). Elle suit le compte et l'école
 * (`cascadeOnDelete`) : la purge du compte l'emporte (`config/conservation.php`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preferences_de_notification', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('institution_id')->constrained('institutions')->cascadeOnDelete();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->boolean('rappels_de_seance')->default(true);
            $table->timestamps();

            $table->index(['institution_id', 'rappels_de_seance']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('preferences_de_notification');
    }
};
