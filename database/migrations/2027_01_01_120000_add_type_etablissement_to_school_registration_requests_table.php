<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #1976 (frontend_lms#865 E01) — la demande d'ouverture déclare le type de l'établissement.
 *
 * NULLABLE, et ce n'est pas une règle métier : les demandes déposées avant #1976 n'en ont pas, et le front déjà
 * en ligne ne l'envoie pas encore. Le champ deviendra obligatoire à la VALIDATION, pas en base, une fois le front
 * déployé. La base ne peut pas l'exiger : elle garde les demandes antérieures, « non renseigné » pour toujours.
 *
 * - `type_etablissement` : une valeur de l'énumération `TypeEtablissement` (app/Enums) (35 caractères au plus).
 * - `type_etablissement_precision` : le texte libre d'« Autre » ; 191 caractères, comme les champs voisins.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('school_registration_requests', 'type_etablissement')) {
            return;
        }

        Schema::table('school_registration_requests', function (Blueprint $table): void {
            $table->string('type_etablissement', 40)->nullable()->after('nom_ecole');
            $table->string('type_etablissement_precision', 191)->nullable()->after('type_etablissement');
        });
    }

    public function down(): void
    {
        Schema::table('school_registration_requests', function (Blueprint $table): void {
            $table->dropColumn(['type_etablissement', 'type_etablissement_precision']);
        });
    }
};
