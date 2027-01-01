<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Catalogue;

use App\Services\Catalogue\CodeDeMatiereGenere;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #1909 (M02) : le FORMAT du code généré, sans base. Les trois premières lettres du nom, sans
 * accent, en majuscules ; puis `-2`, `-3`… au rang suivant. Toute la règle vit dans
 * {@see CodeDeMatiereGenere} : un autre format ne changerait qu'elle, et ce test.
 */
final class LePrefixeDuCodeDeMatiereTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function noms(): iterable
    {
        yield 'trois premières lettres' => ['Traitement de texte', 'TRA'];
        yield 'sans accent' => ['Économie générale', 'ECO'];
        yield 'en majuscules' => ['anglais', 'ANG'];
        yield 'les lettres seulement' => ['3D : modélisation', 'DMO'];
        yield 'à travers les espaces' => ['  é  t é ', 'ETE'];
        yield 'un nom plus court' => ['Ex', 'EX'];
        yield 'aucune lettre' => ['2024 - 1', 'MAT'];
    }

    #[DataProvider('noms')]
    public function test_le_prefixe_est_fait_des_trois_premieres_lettres(string $nom, string $prefixe): void
    {
        self::assertSame($prefixe, CodeDeMatiereGenere::prefixe($nom));
    }

    public function test_le_premier_rang_est_le_prefixe_seul_puis_vient_un_numero(): void
    {
        self::assertSame(
            ['TAB', 'TAB-2', 'TAB-3', 'TAB-10'],
            [CodeDeMatiereGenere::candidat('TAB', 1), CodeDeMatiereGenere::candidat('TAB', 2), CodeDeMatiereGenere::candidat('TAB', 3), CodeDeMatiereGenere::candidat('TAB', 10)],
        );
    }
}
