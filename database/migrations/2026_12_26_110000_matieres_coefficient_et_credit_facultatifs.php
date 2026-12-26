<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #1909 (recette du 22/12, M01) — `matieres.coefficient` et `matieres.credit` deviennent FACULTATIFS.
 *
 * Ils étaient `integer NOT NULL DEFAULT 1` (`2025_10_14_160400_create_klassci_sync_tables`) : une matière
 * ne naissait pas sans pondération, et l'absence devenait un 1 que rien ne distinguait d'un 1 choisi. Une
 * école qui ne pondère rien saisissait des 1/1 fictifs.
 *
 * ## Un relâchement, pas un ajout
 *
 * Migration NON additive, accordée par la superviseure (#1909) : elle relâche une contrainte. Aucune
 * colonne n'est ajoutée, aucune ligne n'est réécrite — les matières existantes gardent leurs valeurs, le
 * LMS ne sachant pas distinguer un 1 choisi d'un 1 imposé. Le code d'avant reste valide : il écrit
 * toujours une valeur.
 *
 * ## Le défaut 1 tombe
 *
 * Il est précisément la valeur fabriquée. Le POIDS d'une matière sans coefficient reste le neutre, que
 * `CoefficientsDesMatieres` (#1676) applique déjà aux nuls : aucun calcul ne change. Le seul écrivain qui
 * s'en remettait au défaut, le miroir né du RÉSUMÉ KLASSCI (`ClasseMatieresSynchronizer`), dit désormais
 * « non renseigné » jusqu'à la synchronisation complète (`MatiereSyncService`).
 *
 * ## La définition d'origine, redéclarée
 *
 * Laravel 12 PERD, au `change()`, tout attribut non redéclaré : chaque colonne reste un `integer` signé,
 * sans commentaire ; seuls le nul admis et le défaut retiré changent.
 *
 * ## SQLite : la colonne virtuelle `code_local` est reposée
 *
 * MySQL modifie la colonne en place. SQLite, lui, RECONSTRUIT la table, et Laravel n'y relit pas
 * l'expression d'une colonne générée (`generation.expression` nul) : mesuré le 25/12, `code_local`
 * ressortait en simple `varchar`, toujours nul, et l'unique `(institution_id, code_local)` de #1653 ne
 * refusait plus aucun doublon. Sur SQLite seulement, la colonne et son unique sont donc retirés avant le
 * changement puis reposés à l'identique — même expression que `2026_11_27_100000_code_de_matiere_unique_par_ecole`,
 * recopiée : une migration ne dépend pas d'une autre. Le DDL de SQLite est transactionnel : tout ou rien.
 * Le schéma et l'unicité sont lus sur les trois jambes de la CI (`CoefficientEtCreditFacultatifsEnBaseTest`).
 *
 * ## Le retour arrière ne fabrique rien
 *
 * Il refuse tant qu'une matière n'a pas de coefficient ou de crédit, au lieu d'y inscrire un 1 que
 * personne n'a choisi (modèle : `2026_09_18_200000_make_matieres_klassci_id_nullable`). Le refus précède
 * tout DDL.
 */
return new class extends Migration
{
    private const UNIQUE = 'matieres_ecole_code_local_unique';

    private const CODE_LOCAL = "CASE WHEN klassci_id IS NULL THEN UPPER(NULLIF(TRIM(code), '')) END";

    public function up(): void
    {
        $this->changer(static function (Blueprint $table): void {
            $table->integer('coefficient')->nullable()->change();
            $table->integer('credit')->nullable()->change();
        });
    }

    public function down(): void
    {
        $sansValeur = DB::table('matieres')->whereNull('coefficient')->orWhereNull('credit')->count();

        if ($sansValeur > 0) {
            throw new RuntimeException(
                "Retour arrière impossible : {$sansValeur} matière(s) sans coefficient ou sans crédit ; "
                .'le schéma d\'avant leur inscrirait un 1 que personne n\'a choisi (#1909).'
            );
        }

        $this->changer(static function (Blueprint $table): void {
            $table->integer('coefficient')->default(1)->change();
            $table->integer('credit')->default(1)->change();
        });
    }

    /** @param  Closure(Blueprint): void  $changement */
    private function changer(Closure $changement): void
    {
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        if ($sqlite) {
            Schema::table('matieres', static fn (Blueprint $table) => $table->dropUnique(self::UNIQUE));
            Schema::table('matieres', static fn (Blueprint $table) => $table->dropColumn('code_local'));
        }

        Schema::table('matieres', $changement);

        if ($sqlite) {
            Schema::table('matieres', static fn (Blueprint $table) => $table->string('code_local')->nullable()->virtualAs(self::CODE_LOCAL));
            Schema::table('matieres', static fn (Blueprint $table) => $table->unique(['institution_id', 'code_local'], self::UNIQUE));
        }
    }
};
