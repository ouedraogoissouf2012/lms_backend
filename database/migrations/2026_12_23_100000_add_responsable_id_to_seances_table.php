<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Services\Seances\ResponsableDeSeance;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #1908 — le RESPONSABLE d'une séance locale ({@see ResponsableDeSeance}), distinct de son auteur
 * (`created_by`, gardé pour la traçabilité). Recette du 22/12 : une séance programmée par
 * l'administration gardait l'admin pour enseignant ; l'enseignante affectée ne la voyait pas.
 *
 * ## La reprise des séances existantes
 *
 * Une séance LOCALE (`klassci_seance_id` nul, sans identité d'enseignant KLASSCI) que la gestion a
 * créée, sans responsable, reçoit le formateur de son couple classe + matière (`classe_matiere`), s'il
 * est un enseignant de l'établissement de la séance. Rien d'autre ne bouge :
 * - une séance créée par un enseignant : il en reste le responsable par son auteur (le repli de
 *   {@see ResponsableDeSeance::idDe()}) ; la réécrire risquerait de la confier au formateur du couple ;
 * - un couple sans formateur, une séance sans classe ou sans matière ;
 * - une séance KLASSCI, ni les présences.
 *
 * Rejouable : la colonne n'est créée qu'une fois, et seules les séances SANS responsable sont lues.
 * `down()` retire la colonne : l'état d'avant, où l'auteur tenait lieu d'enseignant.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('seances', 'responsable_id')) {
            Schema::table('seances', static function (Blueprint $table): void {
                $table->foreignId('responsable_id')->nullable()->after('created_by')
                    ->constrained('users')->nullOnDelete();
            });
        }

        foreach ($this->aReprendre()->lazyById(500, 's.id', 'id') as $ligne) {
            DB::table('seances')->where('id', $ligne->id)->whereNull('responsable_id')
                ->update(['responsable_id' => $ligne->formateur]);
        }
    }

    public function down(): void
    {
        Schema::table('seances', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('responsable_id');
        });
    }

    /** Les séances locales créées par la gestion, sans responsable, et le formateur de leur couple. */
    private function aReprendre(): Builder
    {
        $enseignant = Role::Enseignant->aliases();

        return DB::table('seances as s')
            ->join('users as auteur', 'auteur.id', '=', 's.created_by')
            ->join('classe_matiere as cm', static fn (JoinClause $couple): JoinClause => $couple
                ->on('cm.classe_id', '=', 's.classe_id')
                ->on('cm.matiere_id', '=', 's.matiere_id'))
            ->join('users as formateur', 'formateur.id', '=', 'cm.enseignant_id')
            ->whereNull('s.responsable_id')
            ->whereNull('s.klassci_seance_id')
            ->whereNull('s.klassci_enseignant_id')
            ->whereNotIn('auteur.role', $enseignant)
            ->whereIn('formateur.role', $enseignant)
            ->whereColumn('formateur.institution_id', 's.institution_id')
            ->select(['s.id as id', 'cm.enseignant_id as formateur']);
    }
};
