<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Models\Seance;

/**
 * Les identifiants qu'une séance porte dans la forme du calendrier, et le seul
 * point où les deux types d'école diffèrent ({@see SeanceCalendarProjection}).
 *
 * - École créée depuis KLASSCI : les ids KLASSCI du miroir, ceux que ses écrans
 *   et ses filtres emploient.
 * - École créée depuis le LMS : les ids LOCAUX, ceux de `/lms/seances/{id}`,
 *   de `/proxy/classes` et du compte auteur. Une séance locale n'a qu'un nom
 *   de matière, et son auteur tient lieu d'enseignant (D119).
 */
final readonly class SeanceIdentite
{
    private const SANS_ENSEIGNANT = 'Non assigné';

    private const SANS_VALEUR = 'N/A';

    private function __construct(
        public int $id,
        public ?int $classeId,
        public ?int $matiereId,
        public string $matiereNom,
        public ?int $enseignantId,
        public string $enseignantNom,
        // #1941 : le compte du responsable attend-il son activation ? `null` : non lu (voir locale()).
        public ?bool $enseignantActivationEnAttente,
        public string $classeNom,
        public int $classeEffectif,
        // #913 : la séance est-elle facultative ? Jamais dans une école KLASSCI (voir klassci()).
        public bool $facultative,
    ) {}

    public static function klassci(Seance $seance): self
    {
        return new self(
            $seance->klassci_seance_id ?? $seance->id,
            $seance->klassci_classe_id,
            $seance->klassci_matiere_id,
            $seance->matiere_nom ?? self::SANS_VALEUR,
            $seance->klassci_enseignant_id,
            $seance->enseignant_nom ?? self::SANS_ENSEIGNANT,
            // École KLASSCI : l'invitation se gère dans KLASSCI, le LMS ne la lit pas.
            null,
            $seance->classe_nom ?? self::SANS_VALEUR,
            $seance->classe_effectif ?? 0,
            // KLASSCI ne connaît pas la séance facultative, et le LMS n'y écrit aucune séance :
            // jamais vraie, même sur la ligne d'une école basculée de l'autonomie vers KLASSCI.
            (bool) $seance->facultative,
        );
    }

    /**
     * La classe est celle que désigne `classe_id`, lue dans l'établissement :
     * son libellé et ses inscriptions actives, jamais le `classe_nom` libre de
     * la séance. L'enseignant est son responsable, à défaut son auteur
     * ({@see ResponsableDeSeance}, #1908) ; sans l'un ni l'autre (séance miroir
     * d'une école basculée, sans auteur local), le nom que la séance porte.
     *
     * La matière, de même, est celle que désigne `matiere_id` : son libellé
     * actuel ; à défaut, le nom libre que la séance porte.
     *
     * `$invitation` (#1941) : l'état du compte du responsable, tel que le lecteur le lit ; qui le lit
     * est décidé par {@see SeancesLocalesVisibles::projeter()}.
     *
     * @param  array{nom: string, effectif: int}|null  $classe
     */
    public static function locale(Seance $seance, ?string $auteur, ?bool $invitation, ?array $classe, ?string $matiere): self
    {
        return new self(
            $seance->id,
            $seance->classe_id,
            $seance->matiere_id,
            $matiere ?? $seance->matiere_nom ?? self::SANS_VALEUR,
            ResponsableDeSeance::idDe($seance),
            $auteur ?? $seance->enseignant_nom ?? self::SANS_ENSEIGNANT,
            $invitation,
            $classe['nom'] ?? $seance->classe_nom ?? self::SANS_VALEUR,
            $classe['effectif'] ?? 0,
            (bool) $seance->facultative,
        );
    }
}
