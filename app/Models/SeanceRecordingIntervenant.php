<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToInstitution;
use App\Services\Visio\Recording\IntervenantsDeLEnregistrement;
use Illuminate\Database\Eloquent\Model;

/**
 * #1917, PR-3 — un apprenant ENTENDU dans un enregistrement : le modérateur lui a donné la parole
 * pendant qu'il tournait, après vérification de sa Captation et de sa Diffusion. Écrit par
 * {@see IntervenantsDeLEnregistrement} seulement.
 *
 * @property int $id
 * @property int $institution_id
 * @property int $seance_recording_id
 * @property int $user_id
 * @property int|null $granted_by_user_id
 */
final class SeanceRecordingIntervenant extends Model
{
    use BelongsToInstitution;

    protected $table = 'seance_recording_intervenants';

    protected $fillable = ['institution_id', 'seance_recording_id', 'user_id', 'granted_by_user_id'];

    protected $casts = [
        'seance_recording_id' => 'integer',
        'user_id' => 'integer',
        'granted_by_user_id' => 'integer',
    ];
}
