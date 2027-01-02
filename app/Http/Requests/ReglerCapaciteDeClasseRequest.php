<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Catalogue\CapaciteDeClasse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Régler la capacité d'une classe (#1358).
 *
 * `effectif` est EXIGÉ, nul compris : un corps vide ne dit pas si l'on veut retirer la
 * limite, et deviner serait l'effacer par erreur (même règle que la Période, #1208).
 * `null` ou 0 : sans limite.
 *
 * `authorize()` rend `true` : le rôle est vérifié par le groupe de la route, le droit
 * d'écrire par la porte du catalogue.
 */
final class ReglerCapaciteDeClasseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // #1967 (CL09) : `effectif` reste EXIGÉ (nul compris) sauf si « Sans limite » est choisi explicitement.
            'effectif' => ['present_unless:sans_limite,true,1', 'nullable', 'integer', 'min:0', 'max:'.CapaciteDeClasse::MAXIMUM],
            'sans_limite' => ['sometimes', 'boolean'],
        ];
    }

    /** #1967 (CL09) : un nombre de places ET « Sans limite » se contredisent. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($this->boolean('sans_limite') && $this->integer('effectif') > 0) {
                $v->errors()->add('sans_limite', 'Choisissez un nombre de places ou « Sans limite », pas les deux.');
            }
        });
    }

    public function capacite(): ?int
    {
        if ($this->boolean('sans_limite')) {
            return null;
        }

        return $this->filled('effectif') ? $this->integer('effectif') : null;
    }
}
