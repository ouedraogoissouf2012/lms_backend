<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * front#914, lms#1936 : un compte règle SES rappels de séance. Aucun identifiant de compte n'est reçu : la route
 * n'agit que sur l'appelant. L'autorisation est celle de la route (`auth:sanctum`, compte d'une école).
 */
final class ReglerMesPreferencesDeNotificationRequest extends FormRequest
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
            'rappels_de_seance' => ['required', 'boolean'],
        ];
    }

    public function rappelsDeSeance(): bool
    {
        return $this->boolean('rappels_de_seance');
    }
}
