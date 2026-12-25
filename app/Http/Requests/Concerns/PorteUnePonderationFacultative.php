<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

/**
 * `coefficient` et `credit` d'une matière locale, partagés par sa création et sa modification (#1909).
 *
 * FACULTATIFS, nuls compris : absents ou effacés, ils restent NULS — jamais un 1 inventé, qui ne se
 * distinguait pas d'un 1 choisi. Un champ vidé à l'écran arrive en chaîne vide, que
 * `ConvertEmptyStringsToNull` change en null. Une valeur DONNÉE garde ses bornes.
 *
 * Le poids d'une matière sans coefficient dans une moyenne est le neutre, appliqué à la lecture
 * (`CoefficientsDesMatieres`, #1676) : rien n'est stocké pour lui.
 */
trait PorteUnePonderationFacultative
{
    /** @return array<string, list<string>> */
    protected function reglesDeLaPonderation(): array
    {
        return [
            'coefficient' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
            'credit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:60'],
        ];
    }

    /**
     * Les seuls champs ENVOYÉS ; null efface.
     *
     * @return array{coefficient?: int|null, credit?: int|null}
     */
    protected function ponderation(): array
    {
        $ponderation = [];
        foreach (['coefficient', 'credit'] as $champ) {
            if ($this->has($champ)) {
                $ponderation[$champ] = $this->input($champ) === null ? null : $this->integer($champ);
            }
        }

        return $ponderation;
    }
}
