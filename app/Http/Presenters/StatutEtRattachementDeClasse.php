<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Models\Classe;

/**
 * Le statut et le rattachement d'une classe LOCALE, écrits UNE fois pour toutes ses vues : la ligne de la liste des
 * classes de l'établissement (`GET /proxy/classes`, `LocalInstitutionClassesReader`) et l'en-tête de sa fiche
 * (`GET /lms/classes/{id}`, `LocalClasseDetailsReader`). Deux copies finissent par diverger : la fiche codait
 * `filiere` et `niveau` à `null` et taisait le statut que la liste rendait (#1957, suite de #1911).
 *
 * - `filiere`, `niveau` : le rattachement LOCAL (#1648 B, `filiere_locale_id`, `niveau_locale_id`), dans la forme
 *   du volet KLASSCI, `{id, nom, code}`, ou `null` sans rattachement. {@see self::rattachement()} sert aussi les vues
 *   qui ne disent pas le statut : le bloc `classe` du tableau de bord de l'apprenant et les classes d'un enseignant
 *   dans l'annuaire détaillé, qui codaient `null` eux aussi (#1969).
 * - `is_active` : la classe n'est pas archivée (`archivee_le` nul), avec ou sans Période (#1911, recette du 22/12).
 */
final class StatutEtRattachementDeClasse
{
    /** @return array{filiere: array{id: int, nom: string, code: string|null}|null, niveau: array{id: int, nom: string, code: string|null}|null, is_active: bool} */
    public static function de(Classe $classe): array
    {
        return self::rattachement($classe) + ['is_active' => $classe->archivee_le === null];
    }

    /**
     * La filière et le niveau LOCAUX de la classe. Charger `filiereLocale` et `niveauLocale` en lot avant de lire
     * plusieurs classes : chaque relation absente coûte sinon une requête par classe.
     *
     * @return array{filiere: array{id: int, nom: string, code: string|null}|null, niveau: array{id: int, nom: string, code: string|null}|null}
     */
    public static function rattachement(Classe $classe): array
    {
        return [
            'filiere' => ElementDeStructureEnVue::resume($classe->filiereLocale),
            'niveau' => ElementDeStructureEnVue::resume($classe->niveauLocale),
        ];
    }
}
