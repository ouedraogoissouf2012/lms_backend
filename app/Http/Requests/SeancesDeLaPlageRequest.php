<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\LitLeTypeDeSeance;
use App\Services\Seances\PlageDeSeances;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use LogicException;

/**
 * `GET /lms/seances` (#1941) : la plage `du` / `au` (jours `AAAA-MM-JJ`, obligatoires, `au` ≥ `du`,
 * {@see self::JOURS_AU_PLUS} jours d'écart au plus), et les filtres d'`upcoming` : `teacher_id`,
 * `classe_id`, `type`. Chaque refus est un 422 sur son champ.
 *
 * Aucune règle `exists` : elle validerait l'existence GLOBALE ; un id d'une autre école ne trouve
 * simplement aucune séance. Le rôle et l'établissement sont vérifiés par la route et par la source.
 */
final class SeancesDeLaPlageRequest extends FormRequest
{
    use LitLeTypeDeSeance;

    /**
     * Un trimestre : chaque séance de la plage est lue et projetée, et, dans une école KLASSCI,
     * l'emploi du temps de la plage est demandé d'un coup.
     */
    public const JOURS_AU_PLUS = 92;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'du' => ['required', 'date_format:Y-m-d'],
            'au' => ['required', 'date_format:Y-m-d', 'after_or_equal:du', 'before_or_equal:'.$this->plafond()],
            'teacher_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'classe_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'type' => self::regleDuType(),
        ];
    }

    public function plage(): PlageDeSeances
    {
        return PlageDeSeances::entre($this->jour('du'), $this->jour('au'));
    }

    public function teacherId(): ?int
    {
        return $this->filled('teacher_id') ? $this->integer('teacher_id') : null;
    }

    public function classeId(): ?int
    {
        return $this->filled('classe_id') ? $this->integer('classe_id') : null;
    }

    private function jour(string $champ): CarbonImmutable
    {
        $jour = CarbonImmutable::createFromFormat('!Y-m-d', $this->string($champ)->toString());
        if (! $jour instanceof CarbonImmutable) {
            throw new LogicException("`{$champ}` se lit une fois validé.");
        }

        return $jour;
    }

    /**
     * Le dernier `au` admis. Calculé seulement sur un `du` qui est un vrai jour : `2026-13-45` est
     * refusé par sa propre règle, il ne doit pas faire tomber celle-ci.
     */
    private function plafond(): string
    {
        $du = $this->string('du')->toString();
        $jour = DateTimeImmutable::createFromFormat('!Y-m-d', $du);

        return $jour !== false && $jour->format('Y-m-d') === $du
            ? $jour->modify('+'.self::JOURS_AU_PLUS.' days')->format('Y-m-d')
            : '9999-12-31';
    }
}
