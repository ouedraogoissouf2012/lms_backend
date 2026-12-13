<?php

declare(strict_types=1);

namespace Tests\Feature\Import;

use App\Enums\InstitutionMode;
use App\Enums\RaisonDuLien;
use App\Jobs\EnvoyerLeLienDActivation;
use App\Jobs\ProcessImportJob;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\User;
use App\Services\Import\ImportApplyService;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BrancheLeCanalDeCourriel;
use Tests\TestCase;

/**
 * #1883 — l'import ne fixe AUCUN mot de passe : chaque compte CRÉÉ naît en attente et, s'il a une adresse, reçoit son
 * lien d'activation par la file (une tâche par compte, jamais en rafale synchrone). Le rapport compte les liens mis
 * en file. Un compte déjà là n'est pas touché (#118) ; un compte sans adresse attend « Renvoyer le lien ».
 */
final class ImportRemetUnLienDActivationTest extends TestCase
{
    use ActsAsTenantUser;
    use BrancheLeCanalDeCourriel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        $this->brancherLeCanal();
    }

    public function test_chaque_compte_cree_avec_une_adresse_recoit_son_lien_et_le_rapport_les_compte(): void
    {
        $importateur = $this->importateur();
        Classe::factory()->create(['institution_id' => $importateur->institution_id, 'code' => 'B2']);
        $deja = User::factory()->create(['institution_id' => $importateur->institution_id, 'email' => 'deja@ecole.test', 'role' => 'etudiant']);
        $csv = "nom;prenom;email;telephone;code_classe\n"
            ."Doe;Jane;jane@ecole.test;;B2\n"
            ."Koné;Ali;;22670000999;B2\n"
            ."Déjà;Là;deja@ecole.test;;B2\n";
        $importId = $this->importer($importateur, $csv);

        Queue::fake();
        (new ProcessImportJob($importId, (int) $importateur->institution_id))->handle(app(TenantManager::class), app(ImportApplyService::class));

        $jane = User::query()->where('email', 'jane@ecole.test')->firstOrFail();
        $ali = User::query()->where('phone', '22670000999')->firstOrFail();
        self::assertTrue($jane->activation_en_attente);
        self::assertTrue($ali->activation_en_attente, 'Sans adresse : en attente, sans lien envoyé.');
        self::assertFalse($deja->fresh()?->activation_en_attente, 'Un compte déjà là n\'est pas touché.');

        Queue::assertPushed(EnvoyerLeLienDActivation::class, 1);
        Queue::assertPushed(EnvoyerLeLienDActivation::class, static fn (EnvoyerLeLienDActivation $envoi): bool => $envoi->titulaireId === $jane->id
            && $envoi->raison === RaisonDuLien::CompteCree);
        $this->asTenant($importateur)->getJson("/api/lms/imports/{$importId}")->assertOk()
            ->assertJsonPath('data.counts.liens', 1);
    }

    private function importateur(): User
    {
        $ecole = Institution::factory()->create(['mode' => InstitutionMode::Standalone]);
        app(TenantManager::class)->set($ecole);

        return User::factory()->teacher()->create(['institution_id' => $ecole->id]);
    }

    private function importer(User $importateur, string $csv): int
    {
        $importId = $this->asTenant($importateur)
            ->post('/api/lms/imports/preview', ['file' => UploadedFile::fake()->createWithContent('comptes.csv', $csv)])
            ->assertOk()
            ->json('data.import_id');
        $this->asTenant($importateur)->postJson("/api/lms/imports/{$importId}/confirm")->assertOk();

        return (int) $importId;
    }
}
