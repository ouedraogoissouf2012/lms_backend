<?php

declare(strict_types=1);

namespace App\Services\Catalogue;

use App\Exceptions\CodeDeMatiereDejaEmploye;
use App\Models\Matiere;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Le code GÉNÉRÉ d'une matière locale créée sans code (#1909, recette du 22/12, M02).
 *
 * ## Le format, écrit ici et nulle part ailleurs
 *
 * Les trois premières LETTRES du nom, sans accent, en majuscules ({@see prefixe()}) ; s'il est
 * déjà pris dans l'école, `-2`, `-3`… ({@see candidat()}). « Traitement de texte » → `TRA`,
 * « Tableau de bord » après « Tableur » → `TAB-2`. Un nom sans lettre donne `MAT`. Un autre format
 * ne changerait que cette classe.
 *
 * ## Libre dans l'école, au sens de l'unique de #1653
 *
 * Un code est pris s'il l'est par une matière LOCALE de la même école, sans tenir compte de la casse
 * ni des blancs : c'est la colonne `code_local` et son unique `(institution_id, code_local)`. Le code
 * d'une autre école, ou d'un miroir de KLASSCI (`code_local` nul), ne compte pas. La lecture est
 * bornée EXPLICITEMENT à l'école, le scope tenant ôté : sans tenant, il s'effacerait.
 *
 * ## La base tranche
 *
 * Le code libre est LU, puis écrit : une création concurrente peut le prendre entre les deux. La base
 * refuse alors l'écriture, et le code est recalculé ({@see attribuer()}), au plus
 * {@see self::TENTATIVES} fois. Au-delà — des créations concurrentes du même préfixe à chaque essai,
 * jamais observées —, le refus de l'unique est rendu tel quel (422 `subject_code_already_used`).
 *
 * Jamais régénéré : seul le créateur l'appelle, à la création ; un code donné est gardé, un PATCH vide
 * l'efface (`LocalMatiereEditor`), et les matières existantes ne changent pas.
 */
final class CodeDeMatiereGenere
{
    public const TENTATIVES = 5;

    private const SANS_LETTRE = 'MAT';

    private const LONGUEUR = 3;

    /** Les trois premières lettres du nom, sans accent, en majuscules ; `MAT` sans aucune lettre. */
    public static function prefixe(string $libelle): string
    {
        $lettres = (string) preg_replace('/[^A-Z]/', '', strtoupper(Str::ascii($libelle)));

        return $lettres === '' ? self::SANS_LETTRE : substr($lettres, 0, self::LONGUEUR);
    }

    /** Le code au rang `$rang` : le préfixe seul au premier, puis `-2`, `-3`… */
    public static function candidat(string $prefixe, int $rang): string
    {
        return $rang <= 1 ? $prefixe : $prefixe.'-'.$rang;
    }

    /** Le premier code libre pour ce nom, dans cette école. */
    public function libre(int $institution, string $libelle): string
    {
        $prefixe = self::prefixe($libelle);
        $pris = array_flip(array_map(
            static fn (mixed $code): string => is_string($code) ? $code : '',
            Matiere::query()->withoutGlobalScope('institution')
                ->where('institution_id', $institution)
                ->where('code_local', 'like', $prefixe.'%')
                ->pluck('code_local')
                ->all(),
        ));

        $rang = 1;
        while (isset($pris[self::candidat($prefixe, $rang)])) {
            $rang++;
        }

        return self::candidat($prefixe, $rang);
    }

    /**
     * Écrit la matière avec le premier code libre ; recalcule si une écriture concurrente l'a pris.
     *
     * @param  Closure(string): Matiere  $ecriture  reçoit le code, écrit la matière
     *
     * @throws CodeDeMatiereDejaEmploye au-delà de {@see self::TENTATIVES} collisions
     */
    public function attribuer(int $institution, string $libelle, Closure $ecriture): Matiere
    {
        for ($essai = 1; $essai < self::TENTATIVES; $essai++) {
            try {
                return $ecriture($this->libre($institution, $libelle));
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        return CodeDeMatiere::ecrire(fn (): Matiere => $ecriture($this->libre($institution, $libelle)));
    }
}
