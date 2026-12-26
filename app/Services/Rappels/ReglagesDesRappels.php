<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Services\Ecole\ReglagesDeLEcole;
use App\Services\Ecole\SectionDeReglages;

/**
 * lms#1936 (R3, décisions P6, P7 et P3) : les réglages des rappels de séance d'une école, sous
 * `institutions.settings.rappels`. Les deux délais sont pris dans une liste FERMÉE, en minutes avant le début de la
 * séance (0 : aucun). Une valeur stockée hors liste, ou un oui/non qui n'est pas un booléen, retombe sur SON défaut,
 * seule : les autres réglages lus restent.
 *
 * Le défaut est celui de la maquette validée (25/12) : actifs, la veille et 15 min avant, aux apprenants et à
 * l'enseignant, séances facultatives comprises. Les envois (R6, `seances:rappeler`) le lisent.
 *
 * L'interrupteur de l'école s'écrit `actifs` (« rappels actifs »), jamais `actif` : ce littéral est réservé au statut
 * du pivot `classe_etudiant` (garde #896). Les oui/non se lisent par leur liste, jamais par un littéral de rôle passé
 * en argument (garde #1198 : `enseignant` est aussi un rôle).
 */
final readonly class ReglagesDesRappels implements SectionDeReglages
{
    public const CLE = 'rappels';

    /** Le premier rappel : 48 h, la veille (24 h), 12 h, ou aucun. */
    public const PREMIERS = [2880, 1440, 720, 0];

    /** Le second rappel : 1 h, 30 min, 15 min (l'ouverture de la salle), ou aucun. */
    public const SECONDS = [60, 30, 15, 0];

    /** Les oui/non, avec leur défaut. */
    private const OUI_NON = ['actifs' => true, 'apprenants' => true, 'enseignant' => true, 'facultatives' => true];

    /** Les délais : leur liste fermée et leur défaut. */
    private const DELAIS = [
        'premier_rappel_minutes' => ['liste' => self::PREMIERS, 'defaut' => 1440],
        'second_rappel_minutes' => ['liste' => self::SECONDS, 'defaut' => 15],
    ];

    private function __construct(
        public bool $actifs,
        public int $premierRappelMinutes,
        public int $secondRappelMinutes,
        public bool $apprenants,
        public bool $enseignant,
        public bool $facultatives,
    ) {}

    public static function cle(): string
    {
        return self::CLE;
    }

    public static function deLEcole(?int $institutionId): self
    {
        return self::depuis(ReglagesDeLEcole::stockes($institutionId, self::CLE));
    }

    public static function depuis(mixed $stockes): self
    {
        $lu = is_array($stockes) ? $stockes : [];
        $ouiNon = [];
        foreach (array_keys(self::OUI_NON) as $cle) {
            $ouiNon[$cle] = self::ouiNon($lu, $cle);
        }

        return new self(
            $ouiNon['actifs'],
            self::delai($lu, 'premier_rappel_minutes'),
            self::delai($lu, 'second_rappel_minutes'),
            $ouiNon['apprenants'],
            $ouiNon['enseignant'],
            $ouiNon['facultatives'],
        );
    }

    /**
     * Les deux délais, en minutes avant le début ; 0 : aucun (R6, `EcheancesDuRappel`).
     *
     * @return list<int>
     */
    public function paliers(): array
    {
        return [$this->premierRappelMinutes, $this->secondRappelMinutes];
    }

    /** @return array<string, list<string>> */
    public static function regles(): array
    {
        $regles = [];
        foreach (array_keys(self::OUI_NON) as $cle) {
            $regles[$cle] = ['required', 'boolean'];
        }
        foreach (self::DELAIS as $cle => $delai) {
            $regles[$cle] = ['required', 'integer', 'in:'.implode(',', $delai['liste'])];
        }

        return $regles;
    }

    /**
     * @param  array<string, mixed>  $saisie  la saisie VALIDÉE par {@see regles()}
     * @return array<string, bool|int>
     */
    public static function saisis(array $saisie): array
    {
        $saisis = [];
        foreach (array_keys(self::OUI_NON) as $cle) {
            $saisis[$cle] = filter_var($saisie[$cle] ?? null, FILTER_VALIDATE_BOOL);
        }
        foreach (array_keys(self::DELAIS) as $cle) {
            $saisis[$cle] = is_numeric($saisie[$cle] ?? null) ? (int) $saisie[$cle] : 0;
        }

        return $saisis;
    }

    /** @return array{actifs: bool, premier_rappel_minutes: int, second_rappel_minutes: int, apprenants: bool, enseignant: bool, facultatives: bool} */
    public function enTableau(): array
    {
        return [
            'actifs' => $this->actifs,
            'premier_rappel_minutes' => $this->premierRappelMinutes,
            'second_rappel_minutes' => $this->secondRappelMinutes,
            'apprenants' => $this->apprenants,
            'enseignant' => $this->enseignant,
            'facultatives' => $this->facultatives,
        ];
    }

    /** @param  array<mixed>  $lu */
    private static function ouiNon(array $lu, string $cle): bool
    {
        $valeur = $lu[$cle] ?? null;

        return is_bool($valeur) ? $valeur : self::OUI_NON[$cle];
    }

    /** @param  array<mixed>  $lu */
    private static function delai(array $lu, string $cle): int
    {
        $valeur = $lu[$cle] ?? null;

        return is_int($valeur) && in_array($valeur, self::DELAIS[$cle]['liste'], true) ? $valeur : self::DELAIS[$cle]['defaut'];
    }
}
