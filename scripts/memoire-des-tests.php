<?php

declare(strict_types=1);

/**
 * La mémoire de la suite PHPUnit, classe par classe (#1876).
 *
 * Lit le journal d'événements de PHPUnit (`--log-events-verbose-text`), où chaque événement porte
 * `memory_get_usage()`. Pour chaque classe de tests : la mémoire au démarrage de sa suite et à sa fin, donc ce
 * qu'elle laisse derrière elle. Une fuite se voit comme une classe dont la retenue ne redescend pas ; une
 * croissance diffuse, comme une somme de petites retenues.
 *
 * Usage : php scripts/memoire-des-tests.php <journal> [nombre de classes à montrer, 20 par défaut]
 * N'échoue jamais : c'est une mesure, pas une garde.
 */
$journal = $argv[1] ?? '';
$montrer = (int) ($argv[2] ?? 20);
if ($journal === '' || ! is_readable($journal)) {
    fwrite(STDERR, "Journal d'événements illisible : « {$journal} ».\n");
    exit(0);
}

$suite = '/^\[[^\]]+\] \[(\d+) bytes\] Test Suite (Started|Finished) \(([^,()]+?)(?:, \d+ tests?)?\)\s*$/';
$test = '/^\[[^\]]+\] \[(\d+) bytes\] Test Finished/';
$debut = [];
$retenues = [];
$apresChaqueTest = [];

$flux = fopen($journal, 'rb');
while ($flux !== false && ($ligne = fgets($flux)) !== false) {
    if (preg_match($test, $ligne, $m) === 1) {
        $apresChaqueTest[] = (int) $m[1];

        continue;
    }
    if (preg_match($suite, $ligne, $m) !== 1 || ! str_contains($m[3], '\\') || str_contains($m[3], '::')) {
        continue; // seules les suites de CLASSE
    }
    if ($m[2] === 'Started') {
        $debut[$m[3]] = (int) $m[1];
    } elseif (isset($debut[$m[3]])) {
        $retenues[$m[3]] = (int) $m[1] - $debut[$m[3]];
        unset($debut[$m[3]]);
    }
}

$mo = static fn (int $octets): string => number_format($octets / 1048576, 1, ',', ' ').' Mo';
$n = count($apresChaqueTest);
if ($n === 0) {
    echo "Aucun test dans le journal.\n";
    exit(0);
}
arsort($retenues);
$somme = array_sum($retenues);
$tete = array_slice($retenues, 0, $montrer, true);

echo "== Mémoire de la suite (#1876) ==\n";
printf("tests : %d ; après le premier : %s ; après le dernier : %s ; maximum relevé : %s\n",
    $n, $mo($apresChaqueTest[0]), $mo($apresChaqueTest[$n - 1]), $mo(max($apresChaqueTest)));
printf("classes : %d ; somme des retenues : %s ; part des %d premières : %d %%\n",
    count($retenues), $mo($somme), count($tete), $somme > 0 ? (int) round(array_sum($tete) / $somme * 100) : 0);
echo 'progression (après le test, par dixième de la suite) : ';
echo implode(' ', array_map(static fn (int $i): string => (string) (int) round($apresChaqueTest[min($n - 1, intdiv($i * $n, 10))] / 1048576), range(0, 10))), " Mo\n";
echo "les classes qui retiennent le plus :\n";
foreach ($tete as $classe => $octets) {
    printf("  %12s  %s\n", $mo($octets), $classe);
}
