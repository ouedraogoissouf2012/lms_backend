<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * #1883 — l'aperçu de la page d'activation : à quelle école et sous quel rôle ce lien ouvre un compte.
 *
 * Le jeton voyage dans le CORPS d'un POST, jamais dans un chemin ni une chaîne de requête : une URL finit dans les
 * journaux d'accès du serveur et du proxy, et le lien doit en rester absent (#1882). Comme pour l'activation, le jeton
 * est vérifié par le service et non ici : une règle qui interrogerait la table distinguerait un jeton inconnu d'un
 * jeton déjà servi.
 */
final class ApercuDActivationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Le CORPS seul : `input()` fusionnerait la chaîne de requête, et un jeton passé dans l'URL serait accepté. Ainsi
     * refusé (422), un client ne prend jamais l'habitude de l'y mettre.
     *
     * @return array<mixed>
     */
    public function validationData(): array
    {
        return $this->post();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:128'],
        ];
    }

    public function jeton(): string
    {
        $jeton = $this->post('token');

        return is_string($jeton) ? $jeton : '';
    }
}
