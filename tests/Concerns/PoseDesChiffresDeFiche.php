<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Chapter;
use App\Models\Seance;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * frontend_lms#913 (F4a) : les faits que lisent les chiffres de la fiche, écrits comme le produit les écrit : une ligne
 * de présence (`esbtp_attendance`), une première ouverture de chapitre (`chapter_progress`), un rappel de séance
 * (`envois_de_rappel`) et une préférence de rappel coupée (`preferences_de_notification`).
 */
trait PoseDesChiffresDeFiche
{
    protected function presence(Seance $seance, User $compte, ?string $marque, ?string $statut): void
    {
        DB::table('esbtp_attendance')->insert([
            'seance_id' => $seance->id, 'user_id' => $compte->id, 'institution_id' => $seance->institution_id,
            'mark' => $marque, 'status' => $statut, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function ouverture(Chapter $chapitre, User $compte, string $le): void
    {
        DB::table('chapter_progress')->insert([
            'user_id' => $compte->id, 'chapter_id' => $chapitre->id, 'institution_id' => $chapitre->institution_id,
            'time_spent_seconds' => 0, 'created_at' => Carbon::parse($le, 'UTC'), 'updated_at' => Carbon::parse($le, 'UTC'),
        ]);
    }

    protected function rappel(Seance $seance, User $compte, int $palier, string $etat, string $le, ?int $ecole = null): void
    {
        DB::table('envois_de_rappel')->insert([
            'institution_id' => $ecole ?? $seance->institution_id, 'seance_id' => $seance->id, 'user_id' => $compte->id,
            'palier_minutes' => $palier, 'debut_vise' => $seance->date_seance, 'etat' => $etat,
            'motif' => null, 'created_at' => Carbon::parse($le, 'UTC')->subMinute(), 'updated_at' => Carbon::parse($le, 'UTC'),
        ]);
    }

    protected function rappelsCoupes(User $compte): void
    {
        DB::table('preferences_de_notification')->insert([
            'institution_id' => $compte->institution_id, 'user_id' => $compte->id, 'rappels_de_seance' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function nomme(User $compte, string $nom): User
    {
        $compte->forceFill(['name' => $nom])->save();

        return $compte;
    }
}
