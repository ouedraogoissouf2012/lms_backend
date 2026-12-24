<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Visio\Recording\IntervenantsDeLEnregistrement;
use Illuminate\Foundation\Http\FormRequest;

/**
 * #1917, PR-3 — le modérateur rend la parole à un apprenant pendant l'enregistrement : l'apprenant
 * désigné par son compte. Qui peut la donner, et à qui, se décide dans
 * {@see IntervenantsDeLEnregistrement::donnerLaParole()}.
 */
final class DonnerLaParoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function apprenant(): int
    {
        return $this->integer('user_id');
    }
}
