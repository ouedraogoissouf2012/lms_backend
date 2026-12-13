<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\EcritLeRoleCanonique;
use App\Models\User;
use App\Rules\AssignableRole;
use App\Rules\UniqueEmailInInstitution;
use Illuminate\Foundation\Http\FormRequest;

/**
 * CreateUserRequest — Admin user creation with institution validation
 *
 * Purpose: Validate new user creation by administrators
 * Authorization Model: Only coordinateur/superAdmin roles can create users
 * Consideration: Validates user must belong to the same institution as admin
 *
 * ## Sécurité — rôle assignable borné (audit 2026-07-02, OWASP A01)
 * `authorize()` décide QUI peut créer un utilisateur ; la règle {@see AssignableRole}
 * décide QUEL rôle il peut assigner (jamais égal ou supérieur au sien). Sans elle,
 * un coordinateur pouvait créer un `superAdmin` — escalade verticale.
 *
 * ## Aucun mot de passe (#1883)
 * `password` et `password_confirmation` sont REFUSÉS (422) : le compte naît en attente et la personne choisit son
 * mot de passe par son lien d'activation. Les accepter pour les ignorer laisserait croire à l'écran qu'il a fixé un
 * mot de passe.
 *
 * ## Rôle écrit sous sa valeur canonique (#1246)
 * Un alias reçu (`teacher`…) est remplacé par sa valeur canonique avant la validation :
 * {@see EcritLeRoleCanonique}.
 *
 * ## Unicité de l'email bornée au tenant (#580, P1 de #563)
 * `unique:users,email` interrogeait la table SANS scope tenant : la contrainte était
 * globale à la plateforme alors que l'index est `(email, institution_id)`. La règle
 * {@see UniqueEmailInInstitution} la borne à l'institution de l'acteur — celle-là même
 * que `BelongsToInstitution::creating` écrira dans la ligne créée.
 */
final class CreateUserRequest extends FormRequest
{
    use EcritLeRoleCanonique;

    public function authorize(): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->isCoordinator() || $user->isAdmin());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User|null $actor */
        $actor = $this->user();

        return [
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', UniqueEmailInInstitution::forCreationBy($actor)],
            // #1883 : l'école ne choisit JAMAIS le mot de passe d'autrui. Le compte s'active par un lien.
            'password' => 'prohibited',
            'password_confirmation' => 'prohibited',
            'role' => ['required', 'string', new AssignableRole($actor)],
            'klassci_id' => 'nullable|integer',
        ];
    }

    /**
     * Les données VALIDÉES du compte, typées (le rôle y est déjà canonique, #1246).
     *
     * @return array{name: string, email: string, role: string, klassci_id: int|null}
     */
    public function donneesDuCompte(): array
    {
        $texte = fn (string $cle): string => is_string($valeur = $this->validated($cle)) ? $valeur : '';
        $klassciId = $this->validated('klassci_id');

        return [
            'name' => $texte('name'),
            'email' => $texte('email'),
            'role' => $texte('role'),
            'klassci_id' => is_int($klassciId) || is_numeric($klassciId) ? (int) $klassciId : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Le nom est obligatoire.',
            'email.required' => 'L\'email est obligatoire.',
            // Pas de clé `email.unique` : le message vient désormais de la règle
            // UniqueEmailInInstitution, qui distingue compte actif et compte supprimé.
            'password.prohibited' => 'Le mot de passe n\'est pas choisi ici : la personne le choisit en activant son compte par le lien reçu.',
            'password_confirmation.prohibited' => 'Le mot de passe n\'est pas choisi ici : la personne le choisit en activant son compte par le lien reçu.',
            'role.in' => 'Le rôle sélectionné est invalide.',
        ];
    }
}
