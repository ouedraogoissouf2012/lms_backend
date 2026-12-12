<?php

declare(strict_types=1);

namespace App\Services\Ecole;

use App\Models\Institution;
use Illuminate\Database\ConnectionInterface;

/**
 * Une section des réglages d'une école, rangée sous `institutions.settings.{cle}` (#1704, #1885).
 *
 * - {@see stockes()} : la section telle qu'elle est stockée, ou `null`.
 * - {@see remplacer()} : remplace la section sous verrou de la ligne de l'école, sans toucher aux autres réglages,
 *   et rend la section d'avant (pour le journal de l'appelant).
 */
final class ReglagesDeLEcole
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public static function stockes(?int $institutionId, string $cle): mixed
    {
        // Par le modèle : `value()` rendrait le JSON brut de la colonne, sans le cast `array`.
        $reglages = $institutionId === null ? null : Institution::query()->find($institutionId, ['id', 'settings'])?->settings;

        return is_array($reglages) ? ($reglages[$cle] ?? null) : null;
    }

    /** @param  array<string, mixed>  $section */
    public function remplacer(Institution $ecole, string $cle, array $section): mixed
    {
        return $this->db->transaction(static function () use ($ecole, $cle, $section): mixed {
            $verrouillee = Institution::query()->whereKey($ecole->id)->lockForUpdate()->firstOrFail();
            $reglages = is_array($verrouillee->settings) ? $verrouillee->settings : [];
            $avant = $reglages[$cle] ?? null;
            $reglages[$cle] = $section;
            $verrouillee->forceFill(['settings' => $reglages])->save();

            return $avant;
        });
    }
}
