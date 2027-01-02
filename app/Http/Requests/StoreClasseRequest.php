<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Requests\Concerns\PorteLaStructureLocale;
use App\Services\Catalogue\CapaciteDeClasse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Créer une classe locale (#848).
 *
 * `authorize()` rend `true` : l'accès est gardé par la route
 * (`role:coordinateur,admin,superAdmin`) et le DROIT d'écrire un catalogue local
 * l'est par `CatalogueAuthority`, consultée au point d'écriture. Le dupliquer ici
 * ferait deux sources de vérité pour une même décision.
 *
 * L'unicité du code n'est PAS validée ici mais par la contrainte de table : la
 * vérifier en amont ouvrirait une fenêtre entre le contrôle et l'écriture, que
 * deux requêtes concurrentes franchiraient toutes les deux.
 */
final class StoreClasseRequest extends FormRequest
{
    use PorteLaStructureLocale;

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
            // La CAPACITÉ de la classe (#1115, #1358) : facultative, et vide (`null` ou 0)
            // veut dire sans limite. `CapaciteDeClasse` garde les mêmes bornes.
            'effectif' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.CapaciteDeClasse::MAXIMUM],
            // #1967 (CL09) : « Sans limite », un choix EXPLICITE, qui contredit un nombre de places. Premier temps,
            // TOLÉRANT : l'ancien envoi (`effectif` nul ou absent) passe encore (le front en ligne ne l'envoie pas).
            'sans_limite' => ['sometimes', 'boolean'],
            // #1967 (CL10) : émettre le code d'inscription avec la classe, en un seul geste ({@see NouvelleClasse}).
            'emettre_code' => ['sometimes', 'boolean'],
            // L'existence et l'état de la Période sont vérifiés au point d'écriture,
            // dans l'établissement (#1208) : un `exists` ici ne lirait pas l'école.
            'training_session_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ...$this->reglesDeLaStructure(),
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

    /** #1967 (CL10) : le code d'inscription est émis avec la classe. */
    public function emettreCode(): bool
    {
        return $this->boolean('emettre_code');
    }

    /**
     * @return array{libelle: string, code: string|null, description: string|null, effectif: int, training_session_id: int|null, filiere_id?: int|null, niveau_id?: int|null}
     */
    public function donnees(): array
    {
        return [
            'libelle' => (string) $this->string('libelle'),
            'code' => $this->has('code') ? (string) $this->string('code') : null,
            'description' => $this->has('description') ? (string) $this->string('description') : null,
            // « Sans limite » est la capacité 0 ({@see CapaciteDeClasse}) : aucune migration.
            'effectif' => $this->boolean('sans_limite') ? 0 : $this->integer('effectif', 0),
            'training_session_id' => $this->filled('training_session_id') ? $this->integer('training_session_id') : null,
            ...$this->structure(),
        ];
    }
}
