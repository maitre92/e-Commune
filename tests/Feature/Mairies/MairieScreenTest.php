<?php

namespace Tests\Feature\Mairies;

use App\Models\ActeMariage;
use App\Models\ActeNaissance;
use App\Models\ActivityLog;
use App\Models\Mairie;
use App\Models\User;
use App\Services\Caisse\CaisseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsFoundation;
use Tests\TestCase;

/**
 * Écran Mairies : liste, création et modification en modale,
 * suppression définitive par le superadmin (tout ce qui est lié à la mairie), douce sinon. Désactiver une mairie coupe immédiatement l'accès de ses utilisateurs.
 */
class MairieScreenTest extends TestCase
{
    use BuildsFoundation, RefreshDatabase;

    private User $superadmin;

    private User $adminNational;

    protected function setUp(): void
    {
        parent::setUp();
        $this->syncPermissions();
        $this->superadmin = $this->superadmin();
        $this->adminNational = User::factory()->adminNational()->create();
    }

    public function test_the_screen_requires_the_view_permission(): void
    {
        $this->get('/mairies')->assertRedirect('/login');

        $this->actingAs(User::factory()->mairie()->create())->get('/mairies')->assertForbidden();
        $this->actingAs($this->adminNational)->get('/mairies')->assertOk()->assertSee('MAIRIES');
        $this->actingAs($this->superadmin)->get('/mairies')->assertOk();
    }

    public function test_it_follows_the_theme_template(): void
    {
        $this->actingAs($this->adminNational)->get('/mairies')
            ->assertSee('card-header card-header-brand', false)
            ->assertSee('modal fade', false);
    }

    public function test_admin_national_creates_a_mairie(): void
    {
        $this->actingAs($this->adminNational)
            ->post('/mairies', ['name' => 'Mairie de la Commune III', 'code' => 'CIII'])
            ->assertRedirect('/mairies')
            ->assertSessionHas('status');

        $mairie = Mairie::where('name', 'Mairie de la Commune III')->firstOrFail();
        $this->assertSame('CIII', $mairie->code);
        $this->assertTrue($mairie->is_active);
        $this->assertSame(1, ActivityLog::where('action', 'mairies.created')->count());
    }

    public function test_creation_is_forbidden_without_the_permission(): void
    {
        $agent = User::factory()->mairie()->create();

        $this->actingAs($agent)->post('/mairies', ['name' => 'Mairie interdite'])->assertForbidden();
        $this->assertFalse(Mairie::where('name', 'Mairie interdite')->exists());
    }

    public function test_duplicate_name_or_code_is_refused_with_a_message(): void
    {
        Mairie::factory()->create(['name' => 'Mairie de Kati', 'code' => 'KATI']);

        $this->actingAs($this->adminNational)->from('/mairies')
            ->post('/mairies', ['name' => 'Mairie de Kati'])
            ->assertRedirect('/mairies')
            ->assertSessionHasErrors('name');

        $this->actingAs($this->adminNational)->from('/mairies')
            ->post('/mairies', ['name' => 'Un autre nom', 'code' => 'KATI'])
            ->assertSessionHasErrors('code');
    }

    public function test_admin_national_updates_a_mairie(): void
    {
        $mairie = Mairie::factory()->create(['name' => 'Ancien nom']);

        $this->actingAs($this->adminNational)
            ->put("/mairies/{$mairie->id}", ['name' => 'Nouveau nom', 'code' => null, 'is_active' => '1'])
            ->assertRedirect('/mairies');

        $mairie->refresh();
        $this->assertSame('Nouveau nom', $mairie->name);
        $this->assertSame(1, ActivityLog::where('action', 'mairies.updated')->count());
    }

    public function test_deactivating_a_mairie_revokes_the_access_of_its_users(): void
    {
        $mairie = Mairie::factory()->create(['is_active' => true]);
        $agent = User::factory()->mairie($mairie)->create();

        DB::table('sessions')->insert(['id' => 'sess-mairie-1', 'user_id' => $agent->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => 'x', 'last_activity' => time()]);

        $this->actingAs($this->adminNational)
            ->put("/mairies/{$mairie->id}", ['name' => $mairie->name, 'is_active' => '0'])
            ->assertRedirect('/mairies');

        $this->assertFalse($mairie->fresh()->is_active);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $agent->id)->count());
        $this->assertFalse($agent->fresh()->canAuthenticate());
    }

    public function test_deletion_is_reserved_to_the_superadmin_by_default(): void
    {
        $mairie = Mairie::factory()->create();

        $this->actingAs($this->adminNational)->delete("/mairies/{$mairie->id}")->assertForbidden();
        $this->assertNotSoftDeleted($mairie);

        // Sans le nom retapé, rien n'est supprimé.
        $this->actingAs($this->superadmin)->delete("/mairies/{$mairie->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted($mairie);

        $this->actingAs($this->superadmin)->delete("/mairies/{$mairie->id}", ['confirm_name' => $mairie->name])->assertRedirect('/mairies');
        $this->assertNull(Mairie::withTrashed()->find($mairie->id));
        $this->assertSame(1, ActivityLog::where('action', 'mairies.purged')->count());
    }

    public function test_a_mairie_with_users_cannot_be_deleted_by_an_admin_national(): void
    {
        $mairie = Mairie::factory()->create();
        User::factory()->mairie($mairie)->create();
        $this->adminNational->givePermissionTo('mairies.delete');

        $this->actingAs($this->adminNational)->delete("/mairies/{$mairie->id}")->assertForbidden();
        $this->assertNotSoftDeleted($mairie);
    }

    public function test_the_superadmin_deletes_a_mairie_with_everything_linked_to_it(): void
    {
        [$gone, $kept] = Mairie::factory()->count(2)->create(['civil_extract_price' => 500, 'civil_centre_type' => 'principal', 'civil_centre_name' => 'X', 'civil_officer_name' => 'Y', 'civil_officer_title' => 'Z']);
        foreach ([$gone, $kept] as $i => $mairie) {
            $agent = User::factory()->mairie($mairie)->create();
            $this->actingAs($agent)->post('/demandes-vgt/guichet', ['chassis_number' => "CH{$i}", 'type_or_brand' => '51 à 125 cm³'])->assertSessionHasNoErrors();
            $acte = ActeNaissance::factory()->create(['mairie_id' => $mairie->id, 'user_id' => $agent->id]);
            $this->actingAs($agent)->post("/actes-naissance/{$acte->id}/extrait")->assertSessionHas('print_extrait');
            ActeMariage::factory()->create(['mairie_id' => $mairie->id, 'user_id' => $agent->id]);
            app(CaisseService::class)->recevoir($agent, $agent);
        }
        $this->actingAs($this->superadmin);
        User::factory()->mairie($gone)->create()->delete();

        $tables = ['recettes', 'versements', 'extraits_naissance', 'actes_naissance', 'actes_mariage', 'demandes_vgt', 'motos', 'vignette_years', 'activity_logs', 'users'];
        $count = fn (Mairie $mairie) => collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->where('mairie_id', $mairie->id)->count()])->all();
        $before = $count($kept);
        $this->assertNotContains(0, $count($gone), 'Chaque table a des données avant la suppression.');

        $this->actingAs($this->superadmin)->get('/mairies')->assertOk()->assertSee('Tout supprimer');
        $this->actingAs($this->superadmin)->delete("/mairies/{$gone->id}", ['confirm_name' => $gone->name])->assertSessionHas('status');

        $this->assertNull(Mairie::withTrashed()->find($gone->id));
        $this->assertSame([0], array_values(array_unique($count($gone))));
        $this->assertSame($before, $count($kept), 'L\'autre mairie ne perd rien.');
    }

    public function test_a_mairie_is_kept_when_one_of_its_agents_also_worked_elsewhere(): void
    {
        [$mairie, $other] = Mairie::factory()->count(2)->create();
        $agent = User::factory()->mairie($mairie)->create();
        ActeNaissance::factory()->create(['mairie_id' => $other->id, 'user_id' => $agent->id]);

        $this->actingAs($this->superadmin)->delete("/mairies/{$mairie->id}", ['confirm_name' => $mairie->name])->assertSessionHas('error');

        $this->assertNotNull($mairie->fresh());
        $this->assertNotNull($agent->fresh());
    }

    public function test_the_deactivated_institution_locks_its_users_out_immediately(): void
    {
        $mairie = Mairie::factory()->create();
        $agent = User::factory()->mairie($mairie)->create();

        $this->actingAs($agent)->get('/')->assertOk();

        $this->actingAs($this->adminNational)->put("/mairies/{$mairie->id}", ['name' => $mairie->name, 'is_active' => '0']);

        // Nouvelle instance : actingAs() réutilise l'objet PHP passé, dont la relation mairie resterait en
        // cache avec l'état actif d'avant la désactivation.
        $this->actingAs($agent->fresh())->get('/')->assertRedirect('/login');
    }

    public function test_the_list_offers_status_chips(): void
    {
        $this->actingAs($this->adminNational)->get('/mairies')->assertOk()
            ->assertSee('mairies-filter', false)
            ->assertSee('data-token="etat-inactif"', false);
    }
}
