<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToInstitution;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La préférence de notification d'un compte (front#914, lms#1936). Une ligne au plus par compte ; sans ligne, les
 * rappels de séance sont actifs. Lue et écrite par `PreferencesDeRappel`, et par lui seul.
 *
 * @property int $id
 * @property int $institution_id
 * @property int $user_id
 * @property bool $rappels_de_seance
 */
final class PreferenceDeNotification extends Model
{
    use BelongsToInstitution;

    protected $table = 'preferences_de_notification';

    protected $fillable = [
        'institution_id',
        'user_id',
        'rappels_de_seance',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'institution_id' => 'integer',
            'user_id' => 'integer',
            'rappels_de_seance' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
