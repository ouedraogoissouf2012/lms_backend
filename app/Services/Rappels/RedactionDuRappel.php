<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Models\Classe;
use App\Models\EnvoiDeRappel;
use App\Models\Institution;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\User;
use App\Notifications\RappelDeSeanceParCourriel;
use App\Services\Ecole\FuseauDeLEcole;
use App\Services\Notification\Preferences\LienDeDesabonnement;
use App\Services\Rappels\Fiche\IdentifiantDeLaFiche;
use App\Services\Rappels\Fiche\IdentifiantDeLaFicheKlassci;
use App\Services\Rappels\Fiche\IdentifiantDeLaFicheLocale;
use App\Services\Roster\RosterAuthorityFactory;
use App\Services\Seances\ResponsableDeSeance;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;

/**
 * lms#1936 (R6) : le courriel d'UN rappel, rédigé par la tâche au moment d'envoyer, sur ce qu'elle vient de relire.
 *
 * - Les heures sont dans le fuseau de l'école (R3, décision P10).
 * - La matière et la classe sont celles que la séance DÉSIGNE (`matiere_id`, `classe_id`), lues dans son école ; à
 *   défaut, les noms qu'elle porte (miroir KLASSCI).
 * - Le bouton ouvre la fiche de séance du front, dans l'espace d'identifiants de l'école ({@see IdentifiantDeLaFiche}).
 * - Le désabonnement : la page du front dans le corps, l'API dans l'en-tête `List-Unsubscribe` ({@see LienDeDesabonnement}).
 */
final class RedactionDuRappel
{
    private const PARAMETRES_ENSEIGNANT = '/teacher/settings';

    private const PARAMETRES_APPRENANT = '/student/settings';

    public function __construct(
        private readonly RosterAuthorityFactory $volets,
        private readonly LienDeDesabonnement $liens,
        private readonly Repository $config,
    ) {}

    public function pour(EnvoiDeRappel $envoi, Seance $seance, User $compte, Institution $ecole): RappelDeSeanceParCourriel
    {
        $reglages = $ecole->settings;
        $fuseau = FuseauDeLEcole::depuis(is_array($reglages) ? ($reglages[FuseauDeLEcole::CLE] ?? null) : null)->zone;
        $front = rtrim(trim($this->texte('activation.url_front')), '/');
        $fiche = $this->volets->sourceForInstitution($ecole, IdentifiantDeLaFicheKlassci::class, IdentifiantDeLaFicheLocale::class);
        $enseignant = $compte->isTeacher();

        return new RappelDeSeanceParCourriel(new RappelARediger(
            pourLEnseignant: $enseignant,
            second: in_array($envoi->palier_minutes, ReglagesDesRappels::SECONDS, true),
            palierMinutes: $envoi->palier_minutes,
            nom: (string) $compte->name,
            matiere: $this->matiere($seance),
            classe: $this->classe($seance),
            titre: is_string($seance->titre) && trim($seance->titre) !== '' ? trim($seance->titre) : null,
            animateur: $enseignant ? null : $this->animateur($seance),
            ecole: (string) $ecole->name,
            debut: CarbonImmutable::instance($envoi->debut_vise)->setTimezone($fuseau->tz()),
            fin: $seance->fin_seance === null ? null : CarbonImmutable::instance($seance->fin_seance)->setTimezone($fuseau->tz()),
            envoyeLe: CarbonImmutable::now()->setTimezone($fuseau->tz()),
            fuseau: $fuseau,
            lienFiche: $front.self::fiche($fiche->de($seance)),
            lienParametres: $front.($enseignant ? self::PARAMETRES_ENSEIGNANT : self::PARAMETRES_APPRENANT),
            lienDesabonnement: $this->liens->pourLaPage($compte),
        ), $this->liens->pourLaMessagerie($compte));
    }

    private function matiere(Seance $seance): string
    {
        $libelle = $seance->matiere_id === null ? null : Matiere::query()->withoutGlobalScope('institution')
            ->where('institution_id', $seance->institution_id)->whereKey($seance->matiere_id)->value('libelle');

        return self::premierTexte([$libelle, $seance->matiere_nom, $seance->titre], 'votre séance');
    }

    private function classe(Seance $seance): string
    {
        $libelle = $seance->classe_id === null ? null : Classe::query()->withoutGlobalScope('institution')
            ->where('institution_id', $seance->institution_id)->whereKey($seance->classe_id)->value('libelle');

        return self::premierTexte([$libelle, $seance->classe_nom], 'votre classe');
    }

    /** L'enseignant que l'apprenant attend : son identité KLASSCI porte son nom ; sinon le responsable (#1908). */
    private function animateur(Seance $seance): ?string
    {
        $nom = $seance->klassci_enseignant_id === null ? ResponsableDeSeance::enseignantDe($seance)?->name : null;
        $texte = self::premierTexte([$nom, $seance->enseignant_nom], '');

        return $texte === '' ? null : $texte;
    }

    /**
     * Le lien profond de la fiche dans le FRONT, la forme de `NotificationPresenter` : jamais une adresse de l'API
     * KLASSCI, dont la route `seances/{id}` n'existe pas (`NoPhantomKlassciSeanceProbeTest`).
     */
    private static function fiche(int $id): string
    {
        return "/seances/{$id}";
    }

    /** @param  list<mixed>  $candidats */
    private static function premierTexte(array $candidats, string $defaut): string
    {
        foreach ($candidats as $candidat) {
            if (is_string($candidat) && trim($candidat) !== '') {
                return trim($candidat);
            }
        }

        return $defaut;
    }

    private function texte(string $cle): string
    {
        $valeur = $this->config->get($cle);

        return is_string($valeur) ? $valeur : '';
    }
}
