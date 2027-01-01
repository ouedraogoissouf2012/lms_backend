<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EtatDuRappel;
use App\Enums\MotifDuRappel;
use App\Models\Traits\BelongsToInstitution;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un rappel de séance par courriel (lms#1936, R6) : un destinataire, un palier, un début visé. La ligne est PRISE par
 * `PriseDesEnvois` (clé unique), puis son état est posé par la tâche `EnvoyerLeRappelDeSeance`, et par elle seule.
 *
 * @property int $id
 * @property int $institution_id
 * @property int $seance_id
 * @property int $user_id
 * @property int $palier_minutes
 * @property Carbon $debut_vise
 * @property EtatDuRappel $etat
 * @property MotifDuRappel|null $motif
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 */
final class EnvoiDeRappel extends Model
{
    use BelongsToInstitution;

    protected $table = 'envois_de_rappel';

    protected $fillable = [
        'etat',
        'motif',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'institution_id' => 'integer',
            'seance_id' => 'integer',
            'user_id' => 'integer',
            'palier_minutes' => 'integer',
            'debut_vise' => 'datetime',
            'etat' => EtatDuRappel::class,
            'motif' => MotifDuRappel::class,
        ];
    }

    /** L'état final d'un rappel en file ; une ligne déjà tranchée ne change plus. */
    public function trancher(EtatDuRappel $etat, ?MotifDuRappel $motif = null): void
    {
        self::query()->withoutGlobalScopes()->whereKey($this->id)->where('etat', EtatDuRappel::EnFile->value)
            ->update(['etat' => $etat->value, 'motif' => $motif?->value, 'updated_at' => Carbon::now()]);
    }
}
