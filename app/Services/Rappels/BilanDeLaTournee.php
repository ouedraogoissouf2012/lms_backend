<?php

declare(strict_types=1);

namespace App\Services\Rappels;

/** lms#1936 (R6) : ce qu'un passage de `seances:rappeler` a fait. */
final readonly class BilanDeLaTournee
{
    public function __construct(
        public bool $canal,
        public int $pris,
        public bool $plafondAtteint,
    ) {}
}
