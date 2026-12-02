<?php

namespace Tests\Feature;

use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Models\Branch;
use App\Models\City;
use App\Models\Client;
use App\Models\Country;
use App\Models\State;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientResourceSearchTest extends TestCase
{
    use DatabaseTransactions;

    private Client $located;

    private Client $other;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = uniqid();
        $branch = Branch::create([
            'name' => 'Search Branch',
            'slug' => 'search-'.$suffix,
            'country' => 'Ghana',
            'state' => 'Ashanti',
            'address' => '1 Test Street',
            'email' => 'branch-'.$suffix.'@example.com',
            'phone' => '0200000000',
        ]);

        $countryId = Country::query()->insertGetId(['name' => 'Testlandia', 'iso2' => 'TL', 'iso3' => 'TLD', 'phone_code' => '999', 'region' => 'Test', 'subregion' => 'Test']);
        $stateId = State::query()->insertGetId(['country_id' => $countryId, 'name' => 'Northshire', 'country_code' => 'TL']);
        $cityId = City::query()->insertGetId(['state_id' => $stateId, 'country_id' => $countryId, 'country_code' => 'TL', 'name' => 'Quaysville']);

        $this->located = Client::create([
            'branch_id' => $branch->id,
            'name' => 'Kofi Asibu',
            'email' => 'kofi-'.$suffix.'@example.com',
            'phone' => '0244000001',
            'country' => $countryId,
            'state_region' => $stateId,
            'city' => $cityId,
        ]);
        $this->other = Client::create([
            'branch_id' => $branch->id,
            'name' => 'Ama Mensah',
            'email' => 'ama-'.$suffix.'@example.com',
            'phone' => '0244000002',
        ]);

        $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        foreach (['view_any', 'view', 'create', 'update', 'delete'] as $ability) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $ability.'_client', 'guard_name' => 'web']));
        }

        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);
        $user->branches()->attach($branch);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($branch);
    }

    public function test_clients_can_be_searched_by_name_and_by_location(): void
    {
        foreach (['Asibu', 'Testlandia', 'Northshire', 'Quaysville'] as $search) {
            Livewire::test(ListClients::class)
                ->searchTable($search)
                ->assertCanSeeTableRecords([$this->located])
                ->assertCanNotSeeTableRecords([$this->other]);
        }
    }

    public function test_a_search_without_a_match_shows_no_clients(): void
    {
        Livewire::test(ListClients::class)
            ->searchTable('no-such-client')
            ->assertCanNotSeeTableRecords([$this->located, $this->other]);
    }
}
