<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Traits\BelongsToInstitution;
use App\Services\Visio\ConnexionsVisio;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * #1885 — un intervalle de connexion d'un participant à la visio d'une séance : ouvert à l'entrée, fermé à la sortie
 * (`sortie_at` nulle tant qu'il est connecté). Écrit par {@see ConnexionsVisio} seulement.
 *
 * @property int $id
 * @property int $institution_id
 * @property int $seance_id
 * @property int $user_id
 * @property Carbon $entree_at
 * @property Carbon|null $sortie_at
 */
final class ConnexionVisio extends Model
{
    use BelongsToInstitution;

    protected $table = 'connexions_visio';

    public $timestamps = false;

    protected $fillable = ['institution_id', 'seance_id', 'user_id', 'entree_at', 'sortie_at'];

    protected $casts = [
        'entree_at' => 'datetime',
        'sortie_at' => 'datetime',
    ];
}
