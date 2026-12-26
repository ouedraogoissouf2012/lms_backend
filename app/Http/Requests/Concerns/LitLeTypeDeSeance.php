<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Enums\TypeDeSeance;
use Illuminate\Validation\Rule;

/**
 * Le filtre `type` d'une liste de séances (#1668), dans la liste fermée : `upcoming` et la plage (#1941).
 */
trait LitLeTypeDeSeance
{
    /** @return list<mixed> */
    private static function regleDuType(): array
    {
        return ['sometimes', 'nullable', Rule::enum(TypeDeSeance::class)];
    }

    public function typeDeSeance(): ?TypeDeSeance
    {
        $type = $this->validated('type');

        return is_string($type) ? TypeDeSeance::from($type) : null;
    }
}
