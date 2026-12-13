<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\ImportRowStatus;
use App\Enums\RaisonDuLien;
use App\Enums\Role;
use App\Exceptions\BusinessException;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\User;
use App\Services\Activation\RemiseDuLienDActivation;
use App\Services\Enrollment\StudentEnrolmentService;
use App\Services\Import\Fields\RoleField;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * Exécution d'un import confirmé (#718).
 *
 * ## Ce que le fichier décide, et ce qu'il ne décide pas
 *
 * Trois colonnes sont désormais honorées — `role`, `statut`, `date_inscription`
 * — après avoir été offertes à l'écran pendant que le serveur les jetait en
 * silence. Deux garde-fous encadrent la première :
 *
 *   - le rôle ne s'applique qu'à la CRÉATION. Un compte qui existe déjà garde
 *     le sien : c'est la règle posée en CRITICAL-05 (#118) pour la
 *     synchronisation KLASSCI, et un import ne doit pas devenir le chemin
 *     détourné qui promeut un compte existant ;
 *   - le plafond est relu ICI, à l'exécution, et non repris du rapport. Entre
 *     l'analyse et la confirmation, l'importateur a pu être rétrogradé ; rejouer
 *     le rôle stocké sans le revérifier rouvrirait par le différé exactement ce
 *     que le plafond ferme à l'analyse.
 *
 * ## L'inscription n'est plus écrite ici (#846)
 *
 * Elle passe par `Enrollment\StudentEnrolmentService`, le service unique
 * qu'ADR-803-03 impose aux trois portes — saisie unitaire, import, code
 * d'inscription. Ce service reste l'un de ses appelants ; il ne décide plus
 * seul de ce qu'est un doublon ou une classe inconnue.
 *
 * Effet immédiat : un code de classe inconnu était jusqu'ici avalé en silence,
 * la ligne comptée réussie et l'étudiant rattaché à rien. C'est désormais un
 * rejet de ligne motivé.
 *
 * @see docs/adr/2026-09-16-718-02-colonnes-role-statut-date.md
 * @see docs/adr/2026-09-15-803-03-trois-portes-un-service.md
 */
final class ImportApplyService
{
    /** #1883 : les liens d'activation mis en file pendant l'import en cours ; remis à zéro par {@see self::apply()}. */
    private int $liensEnFile = 0;

    public function __construct(
        private readonly RoleField $roles,
        private readonly StudentEnrolmentService $enrolments,
        private readonly RemiseDuLienDActivation $remise,
        private readonly LoggerInterface $logger,
    ) {}

    public function apply(Import $import): void
    {
        $import->update(['status' => Import::STATUS_RUNNING]);

        $ceiling = $import->user?->asRoleEnum() ?? Role::Etudiant;
        $refused = 0;
        $this->liensEnFile = 0;

        foreach ($import->rows()->where('status', ImportRowStatus::Ok->value)->get() as $row) {
            if (! $this->upsertStudent($import, $row, $ceiling)) {
                $refused++;
            }
        }

        // Les compteurs du rapport dateraient sinon de l'analyse : l'utilisateur
        // lirait « 12 acceptées » pendant que trois lignes ont été refusées à
        // l'exécution. Un compte faux est pire qu'un compte absent.
        $import->update([
            'status' => Import::STATUS_DONE,
            'ok_count' => max(0, (int) $import->ok_count - $refused),
            'error_count' => (int) $import->error_count + $refused,
            'liens_count' => $this->liensEnFile,
        ]);
    }

    /**
     * @return bool faux si la ligne a été refusée à l'exécution
     */
    private function upsertStudent(Import $import, ImportRow $row, Role $ceiling): bool
    {
        $payload = $row->payload ?? [];
        $email = $this->stringField($payload, 'email');
        $phone = $this->stringField($payload, 'telephone');
        $nom = $this->stringField($payload, 'nom');
        $prenom = $this->stringField($payload, 'prenom');
        $code = $this->stringField($payload, 'code_classe');

        // Un rapport produit AVANT #718 n'a pas ces trois clés : la chaîne vide
        // y vaut « rien dit » (étudiant ; statut et date par défaut à la seule
        // création de l'adhésion), sans qu'un import déjà analysé soit rejoué.
        $role = $this->roles->resolve($this->stringField($payload, 'role'), $ceiling);

        if ($role->isRejected()) {
            $row->update([
                'status' => ImportRowStatus::Error->value,
                'code' => $role->code,
                'message' => $role->message,
            ]);

            return false;
        }

        $inscription = $this->enrolments->inscrireParCodeDeClasse(
            $this->findOrCreate($import, $email, $phone, $prenom, $nom, $role->value),
            (int) $import->institution_id,
            $code,
            $this->pivot($payload),
        );

        // Avant #846, un code de classe inconnu sortait en SILENCE : la ligne
        // était comptée réussie et l'étudiant n'était dans aucune classe. Le
        // refus emprunte désormais le chemin déjà en place pour le rôle refusé,
        // et `apply()` recompte les totaux du rapport.
        if ($inscription->estRefusee()) {
            $row->update([
                'status' => ImportRowStatus::Error->value,
                'code' => $inscription->code,
                'message' => $inscription->message,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Métadonnées d'inscription portées par le pivot `classe_etudiant`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function pivot(array $payload): array
    {
        $date = $this->stringField($payload, 'date_inscription');
        $statut = $this->stringField($payload, 'statut');

        // Seulement ce que le fichier dit : sans date ni statut, une adhésion
        // existante garde les siens, et une nouvelle reçoit le jour même et
        // `actif`, décidés par `StudentEnrolmentService::inscrire()` (#895, #1237).
        return ($statut !== '' ? ['statut' => $statut] : [])
            + ($date !== '' ? ['date_inscription' => $date] : []);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function stringField(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    private function findOrCreate(Import $import, string $email, string $phone, string $prenom, string $nom, string $role): User
    {
        $query = User::query()->where('institution_id', $import->institution_id);
        $existing = $email !== ''
            ? (clone $query)->where('email', $email)->first()
            : ($phone !== '' ? (clone $query)->where('phone', $phone)->first() : null);

        // Le rôle d'un compte existant n'est PAS touché (#118) : sans cela, un
        // import deviendrait le chemin détourné qui promeut un compte déjà là.
        if ($existing instanceof User) {
            return $existing;
        }

        // #1883 : aucun mot de passe n'est fixé par l'import. Le compte naît EN ATTENTE, avec un secret que personne
        // ne connaît, et reçoit son lien d'activation s'il a une adresse.
        $compte = new User;
        $compte->forceFill([
            'institution_id' => $import->institution_id,
            'name' => trim($prenom.' '.$nom),
            'email' => $email !== '' ? $email : null,
            'phone' => $phone !== '' ? $phone : null,
            'password' => Str::password(32),
            'role' => $role,
            'activation_en_attente' => true,
        ])->save();

        $this->remettreLeLien($compte);

        return $compte;
    }

    /**
     * #1883 : le lien part par la file (`high`, une tâche par compte, réessayée et suivie, #1882), jamais en rafale
     * synchrone. Sans adresse ou sans canal, rien ne part : la gestion lui remettra un lien par « Renvoyer le lien ».
     *
     * Sans adresse du front (`ACTIVATION_URL_FRONT`), aucun lien n'est utilisable : le compte reste en attente et
     * l'import continue. Arrêter l'import ici laisserait des comptes créés et le reste du fichier non traité.
     */
    private function remettreLeLien(User $compte): void
    {
        try {
            $lien = $this->remise->preparer($compte);
        } catch (BusinessException) {
            $this->logger->warning('Import : lien d\'activation non émis, adresse du front absente', [
                'institution_id' => $compte->institution_id,
            ]);

            return;
        }

        if ($this->remise->annoncer($compte, $lien, RaisonDuLien::CompteCree) !== null) {
            $this->liensEnFile++;
        }
    }
}
