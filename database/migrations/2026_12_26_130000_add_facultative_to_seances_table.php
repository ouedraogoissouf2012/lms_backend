<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #913 (R5) — une séance peut être FACULTATIVE (validée par le user le 25/12).
 *
 * Faux par défaut, jamais nul : chaque séance existante reste obligatoire, et rien n'est
 * deviné. Seules la création et la modification locales d'une école autonome l'écrivent ;
 * une séance d'une école KLASSCI n'est jamais facultative (`SeanceIdentite::klassci()`).
 *
 * Additive et sans index : aucun filtre ne lit encore cette colonne seule.
 *
 * Rejouable : la colonne n'est ajoutée ou retirée que si elle est dans l'état contraire.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('seances', 'facultative')) {
            Schema::table('seances', static function (Blueprint $table): void {
                $table->boolean('facultative')->default(false)->after('type_seance')
                    ->comment('#913 — séance facultative ; faux par défaut, jamais vrai pour KLASSCI.');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('seances', 'facultative')) {
            Schema::table('seances', static function (Blueprint $table): void {
                $table->dropColumn('facultative');
            });
        }
    }
};
