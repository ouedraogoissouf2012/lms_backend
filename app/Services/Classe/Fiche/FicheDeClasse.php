<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Models\Institution;
use App\Models\User;
use App\Services\Audience\ElevesDeLaClasse;
use App\Services\Ecole\FuseauDeLEcole;
use App\Services\Roster\RosterAuthorityFactory;
use Carbon\CarbonImmutable;

/**
 * frontend_lms#913 (F2) : la fiche d'une classe, vue de l'apprenant, servie aussi à l'enseignant de la classe et à
 * la gestion ({@see AccesALaFicheDeClasse}) : l'en-tête (enseignants, période, charge par semaine, effectif) et le
 * programme semaine par semaine (séances et évaluations).
 *
 * Pour le personnel, chaque séance et chaque évaluation qu'il peut chiffrer porte ses chiffres (F4a,
 * {@see ChiffresDesSeances}, {@see ChiffresDesEvaluations}) ; pour l'apprenant, `chiffres` vaut toujours `null`.
 *
 * Tout est lu sur le LMS et ses miroirs, sans appel KLASSCI. Le nombre de requêtes ne dépend ni du nombre de séances,
 * ni d'évaluations, ni d'enregistrements, ni d'élèves : chaque lecture est faite en lot.
 */
final class FicheDeClasse
{
    public function __construct(
        private readonly RosterAuthorityFactory $autorites,
        private readonly LignesDesSeances $lignes,
        private readonly EvaluationsPourLEleve $evaluations,
        private readonly ElevesDeLaClasse $eleves,
        private readonly ChiffresDesSeances $chiffresDesSeances,
        private readonly ChiffresDesEvaluations $chiffresDesEvaluations,
    ) {}

    /**
     * @param  int  $identifiant  celui de l'espace de l'école, par lequel la classe a été désignée
     * @return array<string, mixed>
     */
    public function pour(Classe $classe, int $identifiant, User $lecteur, LecteurDeLaFiche $role, ?string $du, ?string $au): array
    {
        $volet = VoletDeLaFiche::de(Institution::query()->find($classe->institution_id), $this->autorites);
        $fuseau = FuseauDeLEcole::deLEcole($classe->institution_id)->zone;
        $maintenant = CarbonImmutable::now();
        $periode = $volet->periode->de($classe, $maintenant->setTimezone($fuseau->tz()));
        $fenetre = FenetreDuProgramme::choisie($du, $au, $periode['sous_periode'] ?? null, $fuseau->tz(), $maintenant);
        $apprenant = $role === LecteurDeLaFiche::Apprenant ? $lecteur : null;

        $seances = $volet->seances->dans($classe, $fenetre->debutUtc(), $fenetre->finUtc());
        $evaluations = $this->evaluations->de($volet->evaluations, $classe, $apprenant, $fenetre->debutUtc(), $fenetre->finUtc(), $maintenant);
        $lignes = $this->lignes->de($seances, $lecteur, $apprenant === null ? null : $volet->presences, $maintenant);
        $eleves = $this->eleves->de($classe, $classe->institution_id);
        $ecole = $classe->institution_id;
        if ($apprenant === null && is_int($ecole)) {
            $lignes = $this->chiffresDesSeances->poser($lignes, $eleves, $ecole, $lecteur, $role, $volet->presences);
            $evaluations = $this->chiffresDesEvaluations->poser($evaluations, $eleves, $ecole, $lecteur, $role);
        }

        return [
            'classe' => [
                'id' => $identifiant,
                'libelle' => $classe->libelle,
                'effectif' => $eleves->count(),
            ],
            'lecteur' => $role->value,
            'fuseau' => $fuseau->value,
            'periode' => $periode,
            'fenetre' => $fenetre->enTableau(),
            'enseignants' => $volet->enseignants->de($classe),
            'charge' => ChargeDeLaClasse::de($fenetre, $seances, array_column($evaluations, 'quand')),
            'semaines' => SemainesDuProgramme::ranger($fenetre, $lignes, $evaluations),
        ];
    }
}
