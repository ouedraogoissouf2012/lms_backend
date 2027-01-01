<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * La forme de `GET /lms/seances/responsables-eligibles` (lms_backend#1941, point 3) : le couple
 * classe + matière du formulaire de séance. Les deux sont facultatifs : sans l'un ou l'autre, aucun
 * éligible. L'appartenance à l'établissement et le programme sont vérifiés par la source, comme à
 * la création.
 */
final class ResponsablesEligiblesRequest extends FormRequest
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
            'classe_id' => 'sometimes|nullable|integer|min:1',
            'matiere_id' => 'sometimes|nullable|integer|min:1',
        ];
    }

    public function classe(): ?int
    {
        return $this->filled('classe_id') ? $this->integer('classe_id') : null;
    }

    public function matiere(): ?int
    {
        return $this->filled('matiere_id') ? $this->integer('matiere_id') : null;
    }
}
