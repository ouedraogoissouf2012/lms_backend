<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #1883 — le rapport d'import compte les liens d'activation mis en file : un par compte CRÉÉ qui a une adresse, quand
 * le canal de courriel existe. Un compte déjà là n'en reçoit pas (#118), un compte sans adresse non plus.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('imports', 'liens_count')) {
            return;
        }

        Schema::table('imports', function (Blueprint $table): void {
            $table->unsignedInteger('liens_count')->default(0)->after('error_count');
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table): void {
            $table->dropColumn('liens_count');
        });
    }
};
