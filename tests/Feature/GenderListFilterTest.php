<?php

namespace Tests\Feature;

use App\Livewire\Admin\ManageAsrama;
use App\Livewire\Santri\SantriIndex;
use App\Models\Asrama;
use App\Models\User;
use App\Services\SantriService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class GenderListFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_asrama_category_filter_resets_page_combines_with_search_and_survives_editor(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (range(1, 11) as $i) {
            Asrama::create(['name' => sprintf('Putra %02d', $i), 'code' => 'PA'.$i, 'gender' => 'putra']);
        }
        $putri = Asrama::create(['name' => 'Asrama Putri', 'code' => 'PI', 'gender' => 'putri']);
        Asrama::create(['name' => 'Belum dikategorikan', 'code' => 'X']);
        $page = Livewire::actingAs($admin)->test(ManageAsrama::class)
            ->assertViewHas('records', fn ($records) => $records->total() === 13)
            ->call('setPage', 2)->set('filterGender', 'putri')->assertSet('paginators.page', 1)
            ->assertViewHas('records', fn ($records) => $records->total() === 1 && $records->first()->id === $putri->id)
            ->call('edit', $putri->id)->assertSet('filterGender', 'putri')->assertSet('gender', 'putri')
            ->call('cancel')->assertSet('filterGender', 'putri')
            ->set('filterGender', 'putra')->assertViewHas('records', fn ($records) => $records->total() === 11)
            ->set('search', 'Putra 11')->assertViewHas('records', fn ($records) => $records->total() === 1)
            ->set('filterGender', 'putri')->assertViewHas('records', fn ($records) => $records->total() === 0)
            ->set('search', '')->set('filterGender', '')->assertViewHas('records', fn ($records) => $records->total() === 13);
        $page->set('filterGender', 'invalid')->assertStatus(404);
    }

    public function test_santri_category_filter_preserves_admin_pagination_and_editor_values(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (range(1, 11) as $i) {
            app(SantriService::class)->save($admin, ['name' => sprintf('Putra %02d', $i), 'gender' => 'putra']);
        }
        $putri = app(SantriService::class)->save($admin, ['name' => 'Santri Putri', 'gender' => 'putri']);
        app(SantriService::class)->save($admin, ['name' => 'Belum dikategorikan']);
        $page = Livewire::actingAs($admin)->test(SantriIndex::class)
            ->assertViewHas('santris', fn ($students) => $students->total() === 13)
            ->call('setPage', 2)->set('filterGender', 'putri')->assertSet('paginators.page', 1)
            ->assertViewHas('santris', fn ($students) => $students->total() === 1 && $students->first()->id === $putri->id)
            ->call('edit', $putri->id)->assertSet('filterGender', 'putri')->assertSet('gender', 'putri')
            ->call('cancel')->assertSet('filterGender', 'putri')
            ->set('filterGender', 'putra')->assertViewHas('santris', fn ($students) => $students->total() === 11)
            ->set('search', 'Putra 11')->assertViewHas('santris', fn ($students) => $students->total() === 1)
            ->set('filterGender', 'putri')->assertViewHas('santris', fn ($students) => $students->total() === 0)
            ->set('search', '')->set('filterGender', '')->assertViewHas('santris', fn ($students) => $students->total() === 13);
        $page->set('filterGender', 'invalid')->assertStatus(404);
    }

    public function test_category_filter_never_expands_pembina_scope_or_reintroduces_pagination(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['musyrif' => 'putra', 'musyrifah' => 'putri'] as $role => $gender) {
            $user = User::factory()->create(['role' => $role]);
            $asrama = Asrama::create(['name' => 'Asrama '.$role, 'code' => $role, 'gender' => $gender]);
            $user->asramas()->attach($asrama, ['assignment_role' => $role, 'start_date' => today()->toDateString()]);
            app(SantriService::class)->save($admin, ['name' => 'Santri '.$role, 'asrama_id' => $asrama->id]);
            Livewire::actingAs($user)->test(SantriIndex::class)->set('filterGender', $gender)
                ->assertViewHas('isPaginated', false)->assertViewHas('santris', fn ($students) => $students->count() === 1)
                ->set('filterGender', $gender === 'putra' ? 'putri' : 'putra')->assertViewHas('santris', fn ($students) => $students->isEmpty())
                ->set('filterGender', '')->assertViewHas('santris', fn ($students) => $students->count() === 1);
        }
    }
}
