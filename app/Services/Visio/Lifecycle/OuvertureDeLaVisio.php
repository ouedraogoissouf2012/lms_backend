<?php

declare(strict_types=1);

namespace App\Services\Visio\Lifecycle;

use App\Models\Seance;
use App\Models\User;
use App\Services\Attendances\Consignation\LocalConsignationDesPresences;
use Illuminate\Database\DatabaseManager;

/**
 * #1888 — démarrer une visio, c'est ouvrir LA visio de la séance, une seule fois horodatée.
 *
 * - Premier démarrage : début maintenant, et qui démarre est retenu (#1682, les heures de l'enseignant).
 * - Redémarrage (fermée par l'enseignant ou par la fermeture automatique, ou second clic) : la MÊME visio se rouvre.
 *   Le premier début reste, la fin s'efface. La base « réelle » du calcul de présence couvre ainsi les deux
 *   sessions ; écraser le début effaçait la présence des élèves de la première.
 * - Présences déjà consignées (#1885, lot 2) : la visio ne se rouvre plus, et rien n'est écrit. La consignation est
 *   un acte unique qui n'écrase jamais une marque ; rouvrir après elle laisserait des « Absent » définitifs aux élèves
 *   de la seconde session.
 *
 * La lecture de la consignation et la réouverture se font sous le verrou de la ligne, celui que prend la
 * consignation ({@see LocalConsignationDesPresences}) : les deux ne se
 * croisent pas.
 *
 * Avant, `demarrer()` réécrivait le début sans effacer la fin : fin AVANT le début, statut « active » (séance 6 en
 * prod), et la finalisation prenait la visio rouverte pendant qu'elle tournait.
 */
final class OuvertureDeLaVisio
{
    public const REASON = 'visio_consignee';

    public const MESSAGE = 'Les présences de cette séance sont déjà arrêtées. Créez une nouvelle séance pour reprendre le cours.';

    public function __construct(private readonly DatabaseManager $db) {}

    /** Vrai si la visio est ouverte ; faux si ses présences sont consignées (rien n'est écrit). */
    public function ouvrir(Seance $visio, User $par): bool
    {
        $ouverte = false;
        $this->db->transaction(function () use ($visio, $par, &$ouverte): void {
            $consignee = Seance::query()->whereKey($visio->getKey())->lockForUpdate()->value('presences_consignees_at');
            if ($consignee !== null) {
                return;
            }

            $visio->update([
                'visio_status' => 'active',
                'visio_active' => true,
                'visio_started_at' => $visio->visio_started_at ?? now(),
                'visio_ended_at' => null,
                'visio_demarree_par_id' => $visio->visio_demarree_par_id ?? $par->id,
                'updated_by' => $par->id,
            ]);
            $ouverte = true;
        });

        return $ouverte;
    }

    /**
     * Les présences de cette visio sont-elles arrêtées ? C'est ce que {@see self::ouvrir()} refusera : les écrans le
     * lisent pour ne plus offrir « Démarrer » (front#814). Le SEUL calcul, réutilisé par toutes les projections.
     */
    public static function presencesArretees(?Seance $ligne): bool
    {
        return $ligne?->presences_consignees_at !== null;
    }

    /** @return array{status: int, payload: array{success: false, message: string, reason: string}} */
    public static function refus(): array
    {
        return ['status' => 409, 'payload' => ['success' => false, 'message' => self::MESSAGE, 'reason' => self::REASON]];
    }
}
