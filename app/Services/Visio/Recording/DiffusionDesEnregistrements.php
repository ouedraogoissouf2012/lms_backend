<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Models\Chapter;
use App\Models\SeanceRecording;
use App\Models\User;
use App\Services\Enrollment\ArriveeDansLaClasse;
use Illuminate\Database\Eloquent\Collection;

/**
 * #1917 — les cases « Diffusion » et « Réutilisation » du lanceur décident qui revoit un enregistrement.
 *
 * ## La règle, une seule, pour tous les points où un élève atteint la vidéo
 *
 * Pour un chapitre d'enregistrement ({@see ReglesDesEnregistrements}) :
 * - la gestion de l'école ({@see User::isManager()}), responsable du traitement, et le lanceur le
 *   voient toujours. Le supradmin garde la vue qu'il a ailleurs (lms#1918 en décide) ;
 * - sans **Diffusion**, personne d'autre ;
 * - avec la Diffusion mais sans **Réutilisation**, seuls les comptes PRÉSENTS dans la classe le jour du
 *   cours ({@see ArriveeDansLaClasse}) ; un élève arrivé après, ou dont l'arrivée est inconnue, non ;
 * - avec les deux, tout lecteur de la leçon.
 *
 * Les consentements se jugent à la LECTURE : un retrait masque une vidéo déjà faite, un nouvel accord
 * la rend. Voir l'ADR-1917-01.
 *
 * ## La règle dépend du lecteur
 *
 * L'ordre de passage, la progression et le décrochage la lisent pour CHAQUE élève : deux élèves de la
 * même classe, l'un présent au cours, l'autre arrivé après, n'ont pas la même leçon.
 * {@see masquesParCompte()} la lit pour une classe entière, sans requête par élève.
 */
final class DiffusionDesEnregistrements
{
    public function __construct(
        private readonly ReglesDesEnregistrements $regles,
        private readonly ArriveeDansLaClasse $arrivees,
    ) {}

    /**
     * Les chapitres, parmi ceux donnés, que ce compte ne voit pas.
     *
     * @param  iterable<mixed>  $chapterIds
     * @return list<int>
     */
    public function masquesPour(User $user, iterable $chapterIds): array
    {
        return $this->masquesParCompte([$user], $chapterIds)[$user->id] ?? [];
    }

    /**
     * Les chapitres que chacun de ces comptes ne voit pas, lus en une passe.
     *
     * @param  iterable<User>  $comptes
     * @param  iterable<mixed>  $chapterIds
     * @return array<int, list<int>> par compte
     */
    public function masquesParCompte(iterable $comptes, iterable $chapterIds): array
    {
        $lecteurs = [];
        foreach ($comptes as $compte) {
            $lecteurs[$compte->id] = $compte;
        }
        $regles = $lecteurs === [] ? [] : $this->regles->des($chapterIds);
        $arrivees = $this->arriveesUtiles($lecteurs, $regles);

        $masques = [];
        foreach ($lecteurs as $id => $lecteur) {
            $masques[$id] = [];
            foreach ($regles as $chapterId => $regle) {
                if (! $this->voit($lecteur, $regle, $arrivees[$regle->classeId ?? 0][$id] ?? null)) {
                    $masques[$id][] = $chapterId;
                }
            }
        }

        return $masques;
    }

    public function masque(Chapter $chapter, User $user): bool
    {
        return $this->masquesPour($user, [$chapter->getKey()]) !== [];
    }

    /**
     * La liste d'une leçon, sans ce que ce compte ne voit pas.
     *
     * @param  Collection<int, Chapter>  $chapitres
     * @return Collection<int, Chapter>
     */
    public function visiblesPour(User $user, Collection $chapitres): Collection
    {
        $masques = $this->masquesPour($user, $chapitres->modelKeys());

        return $chapitres->reject(static fn (Chapter $chapitre): bool => in_array($chapitre->getKey(), $masques, true))->values();
    }

    /** L'adresse du fichier, que le statut de l'enregistrement donne : la même règle. */
    public function adresseServiePour(SeanceRecording $recording, User $user): bool
    {
        $regle = $this->regles->de($recording);
        $arrivee = $this->doitLireLArrivee($user, $regle) && $regle->classeId !== null
            ? $this->arrivees->des([$user->id], $regle->classeId)[$user->id] ?? null
            : null;

        return $this->voit($user, $regle, $arrivee);
    }

    private function voit(User $lecteur, RegleDEnregistrement $regle, ?string $arrivee): bool
    {
        if ($this->voitTout($lecteur) || $regle->lanceur === $lecteur->id) {
            return true;
        }

        return $regle->diffuse && (false && $regle->reutilisable || $regle->presentLeJourDuCours($arrivee));
    }

    private function voitTout(User $user): bool
    {
        return $user->isPlatformSupradmin() || $user->isManager();
    }

    /** Seuls la Diffusion sans Réutilisation, pour un lecteur ni gestion ni lanceur, demandent l'arrivée. */
    private function doitLireLArrivee(User $lecteur, RegleDEnregistrement $regle): bool
    {
        return $regle->diffuse && ! $regle->reutilisable
            && ! $this->voitTout($lecteur) && $regle->lanceur !== $lecteur->id;
    }

    /**
     * Le jour d'arrivée des lecteurs, pour les seules classes où la règle le demande.
     *
     * @param  array<int, User>  $lecteurs
     * @param  array<int, RegleDEnregistrement>  $regles
     * @return array<int, array<int, string|null>> par classe, puis par compte
     */
    private function arriveesUtiles(array $lecteurs, array $regles): array
    {
        $parClasse = [];
        foreach ($regles as $regle) {
            foreach ($lecteurs as $id => $lecteur) {
                if ($regle->classeId !== null && $this->doitLireLArrivee($lecteur, $regle)) {
                    $parClasse[$regle->classeId][$id] = $id;
                }
            }
        }

        $arrivees = [];
        foreach ($parClasse as $classeId => $comptes) {
            $arrivees[$classeId] = $this->arrivees->des(array_values($comptes), $classeId);
        }

        return $arrivees;
    }
}
