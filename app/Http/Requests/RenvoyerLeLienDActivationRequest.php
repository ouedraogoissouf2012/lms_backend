<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\User;
use App\Services\User\GestionDeCompte;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates `POST /api/users/{user}/activation-link` (#1883) : renvoyer le lien d'activation d'un compte en attente.
 *
 * Même règle que la modification d'un compte (`UpdateUserRequest`) : la gestion de l'école, sur un compte de SON
 * école et de rang strictement inférieur ({@see GestionDeCompte::admet()}). L'école est vérifiée explicitement : le
 * scope multi-tenant est fail-OPEN, il se tairait si aucun tenant n'était résolu.
 */
final class RenvoyerLeLienDActivationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $acteur = $this->user();
        $cible = $this->route('user');

        return $acteur instanceof User && $cible instanceof User
            && ($acteur->isCoordinator() || $acteur->isAdmin())
            && is_int($acteur->institution_id) && $acteur->institution_id === $cible->institution_id
            && GestionDeCompte::admet($acteur, $cible);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
