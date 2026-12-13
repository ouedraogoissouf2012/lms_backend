<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #1885 lot 2 — la date à laquelle les présences calculées d'une séance ont été écrites (ARRÊT 1 validé le 13/12).
 *
 * La finalisation écrit les présences calculées UNE fois par séance (`LocalConsignationDesPresences`), dans la même
 * transaction que cette date. Sans elle, chaque passe relirait toutes les classes de toutes les séances terminées.
 *
 * **Le passé n'est pas réécrit.** Les séances dont la visio est déjà terminée au déploiement reçoivent la date du
 * déploiement, et aucune marque : des rapports déjà lus ne changent pas en silence. Aucune reprise de données, comme au
 * lot 1.
 *
 * Idempotente, et ne touche QUE cette colonne : la colonne n'est ajoutée que si elle manque, et la date n'est posée
 * que là où elle est nulle. Rejouée, la migration ne change rien.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('seances', 'presences_consignees_at')) {
            Schema::table('seances', static function (Blueprint $table): void {
                $table->timestamp('presences_consignees_at')->nullable()->after('visio_ended_at');
            });
        }

        DB::table('seances')
            ->whereNotNull('visio_ended_at')
            ->whereNull('presences_consignees_at')
            ->update(['presences_consignees_at' => now()]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('seances', 'presences_consignees_at')) {
            Schema::table('seances', static function (Blueprint $table): void {
                $table->dropColumn('presences_consignees_at');
            });
        }
    }
};
