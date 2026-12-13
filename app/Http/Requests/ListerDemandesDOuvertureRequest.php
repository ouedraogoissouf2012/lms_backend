<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\SchoolRequestStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates `GET /api/admin/school-requests` (#803, #1882).
 *
 * `authorize()` rend `true` : la route impose déjà le supradmin de plateforme (`platform.supradmin`) et la
 * permission `plateforme.demandes_ecole`.
 *
 * - `statut` (#1882) : `en_attente` par défaut, donc l'appel sans paramètre rend la même file qu'avant ; un
 *   statut inconnu est refusé en 422.
 * - `per_page` garde le comportement d'avant #1882 : ramené entre 1 et 100, jamais refusé. Le passer au 422
 *   (`ListePagineeRequest`) changerait le contrat de cette route, hors du périmètre de #1882.
 */
final class ListerDemandesDOuvertureRequest extends FormRequest
{
    private const PAR_PAGE_DEFAUT = 25;

    private const PAR_PAGE_MAX = 100;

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
            'statut' => ['sometimes', Rule::enum(SchoolRequestStatus::class)],
        ];
    }

    public function statut(): SchoolRequestStatus
    {
        return $this->enum('statut', SchoolRequestStatus::class) ?? SchoolRequestStatus::EnAttente;
    }

    public function parPage(): int
    {
        return min(max($this->integer('per_page', self::PAR_PAGE_DEFAUT), 1), self::PAR_PAGE_MAX);
    }
}
