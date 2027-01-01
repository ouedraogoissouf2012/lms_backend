<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Classe\Fiche\FenetreDuProgramme;
use Illuminate\Foundation\Http\FormRequest;

/**
 * frontend_lms#913 (F2) : la plage du programme d'une classe, `du` et `au` ensemble, dates du calendrier de l'école.
 * Au plus {@see FenetreDuProgramme::PLAFOND_SEMAINES} semaines entières. Sans plage, la fiche choisit la sienne.
 */
final class ProgrammeDeLaClasseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $du = $this->string('du')->toString();
        $plafond = preg_match('/^\d{4}-\d{2}-\d{2}$/', $du) === 1 && strtotime($du) !== false ? FenetreDuProgramme::auPlusTard($du) : '9999-12-31';

        return [
            'du' => ['nullable', 'required_with:au', 'date_format:Y-m-d'],
            'au' => ['nullable', 'required_with:du', 'date_format:Y-m-d', 'after_or_equal:du', 'before_or_equal:'.$plafond],
        ];
    }

    public function du(): ?string
    {
        return $this->filled('du') ? $this->string('du')->toString() : null;
    }

    public function au(): ?string
    {
        return $this->filled('au') ? $this->string('au')->toString() : null;
    }
}
