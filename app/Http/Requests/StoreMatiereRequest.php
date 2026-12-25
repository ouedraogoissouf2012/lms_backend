<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\PorteLaStructureLocale;
use App\Http\Requests\Concerns\PorteUnePonderationFacultative;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Créer une matière locale (#797, #848).
 *
 * `authorize()` rend `true` : la route porte la garde de rôle et
 * `CatalogueAuthority` porte le DROIT d'écrire un catalogue local, consultée au
 * point d'écriture. Le dupliquer ici ferait deux sources de vérité.
 *
 * `coefficient` et `credit` sont facultatifs, et l'absence reste NULLE (#1909,
 * {@see PorteUnePonderationFacultative}) : une matière se crée souvent avant
 * d'être pondérée, et le 1 qu'on lui inventait se confondait avec un 1 choisi.
 */
final class StoreMatiereRequest extends FormRequest
{
    use PorteLaStructureLocale;
    use PorteUnePonderationFacultative;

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
            'libelle' => ['required', 'string', 'max:191'],
            'code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ...$this->reglesDeLaPonderation(),
            ...$this->reglesDeLaStructure(),
        ];
    }

    /**
     * @return array{libelle: string, code: string|null, description: string|null, coefficient?: int|null, credit?: int|null, filiere_id?: int|null, niveau_id?: int|null}
     */
    public function donnees(): array
    {
        return [
            'libelle' => (string) $this->string('libelle'),
            'code' => $this->has('code') ? (string) $this->string('code') : null,
            'description' => $this->has('description') ? (string) $this->string('description') : null,
            ...$this->ponderation(),
            ...$this->structure(),
        ];
    }
}
