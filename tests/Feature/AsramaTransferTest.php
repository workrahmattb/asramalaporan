<?php

namespace Tests\Feature;

use App\Livewire\Admin\ManageAsramaStudents;
use App\Models\AcademicYear;
use App\Models\Asrama;
use App\Models\DailyReport;
use App\Models\Santri;
use App\Models\SantriPlacement;
use App\Models\User;
use App\Services\AsramaStudentService;
use App\Services\SantriAssessmentService;
use App\Services\SantriService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AsramaTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Asrama $source;

    private Asrama $target;

    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->year = AcademicYear::factory()->create();
        $this->source = Asrama::create(['name' => 'Asrama Asal', 'code' => 'ASAL', 'gender' => 'putra']);
        $this->target = Asrama::create(['name' => 'Asrama Tujuan', 'code' => 'TUJUAN', 'gender' => 'putra']);
    }

    private function student(string $name): Santri
    {
        return app(SantriService::class)->save($this->admin, ['name' => $name, 'asrama_id' => $this->source->id]);
    }

    public function test_admin_selects_across_pages_and_search_then_confirms_only_selected_transfers(): void
    {
        $ids = [];
        foreach (range(1, 11) as $i) {
            $ids[] = $this->student(sprintf('Anggota %02d', $i))->id;
        }
        $inactive = $this->student('Nonaktif');
        $inactive->update(['is_active' => false]);
        $page = Livewire::actingAs($this->admin)->test(ManageAsramaStudents::class, ['asrama' => $this->source])
            ->call('transferStudents')->assertHasErrors('transferStudentIds')
            ->call('toggleAllTransferStudents')->assertSet('transferStudentIds', array_map('strval', $ids))
            ->call('setPage', 2)->assertSet('transferStudentIds', array_map('strval', $ids))
            ->call('toggleAllTransferStudents')->assertSet('transferStudentIds', [])
            ->set('transferStudentIds', [(string) $ids[0], (string) $ids[10]])
            ->set('search', 'Anggota 11')->assertSet('transferStudentIds', [(string) $ids[0], (string) $ids[10]])
            ->set('targetAsramaId', (string) $this->target->id)->call('confirmTransfer')->assertHasNoErrors()->assertSet('confirmingTransfer', true)
            ->call('cancelTransfer')->assertSet('confirmingTransfer', false);
        $this->assertSame(12, $this->source->currentPlacements()->count());
        $page->call('confirmTransfer')->call('transferStudents')->assertHasNoErrors()->assertSet('transferStudentIds', [])->assertSet('confirmingTransfer', false);
        $this->assertSame($ids, SantriPlacement::forYear($this->year->id)->where('asrama_id', $this->source->id)->whereIn('santri_id', $ids)->orderBy('santri_id')->pluck('santri_id')->all());
        $this->assertSame([$ids[0], $ids[10]], $this->target->currentPlacements()->orderBy('santri_id')->pluck('santri_id')->all());
        $this->assertSame(10, $this->source->currentPlacements()->count());
    }

    public function test_transfer_preserves_reports_grades_notes_daily_reports_and_other_year_placements(): void
    {
        $student = $this->student('Ahmad');
        $pembina = User::factory()->create(['role' => 'musyrif']);
        $pembina->asramas()->attach($this->source, ['assignment_role' => 'musyrif', 'start_date' => today()->toDateString()]);
        $period = $this->year->semesters()->create(['name' => 'Ganjil', 'semester' => 'Ganjil', 'start_date' => today(), 'end_date' => today()->addMonth(), 'is_active' => true, 'rating_labels' => ['A', 'B']]);
        $aspect = $period->aspects()->create(['title' => 'Adab', 'sort_order' => 1]);
        $report = app(SantriAssessmentService::class)->save($pembina, $student, $period, ['status' => 'draft', 'ratings' => [$aspect->id => 'A'], 'development' => 'Catatan rapor lama']);
        app(SantriService::class)->addNote($pembina, $student->fresh(), ['note_date' => today()->toDateString(), 'category' => 'positive', 'content' => 'Catatan lama']);
        DailyReport::create(['user_id' => $pembina->id, 'asrama_id' => $this->source->id, 'report_date' => today(), 'notes' => 'Laporan lama']);
        $future = AcademicYear::factory()->create(['is_active' => false]);
        app(AsramaStudentService::class)->assignMany($this->admin, $this->source->id, [$student->id], $future->id);
        $futureBefore = $student->placements()->forYear($future->id)->first()->getRawOriginal();
        $before = [];
        foreach (['santris', 'santri_assessments', 'santri_assessment_items', 'assessment_audits', 'guidance_notes', 'daily_reports'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        app(AsramaStudentService::class)->transferMany($this->admin, $this->source->id, $this->target->id, $this->year->id, [$student->id]);
        $this->assertSame($this->target->id, $student->fresh()->currentPlacement->asrama_id);
        $this->assertSame($futureBefore, $student->placements()->forYear($future->id)->first()->getRawOriginal());
        foreach ($before as $table => $rows) {
            $this->assertSame($rows, DB::table($table)->orderBy('id')->get()->toJson(), $table.' must remain unchanged');
        }
        $this->assertSame($this->source->id, $report->fresh()->asrama_id);
        $this->assertTrue($this->admin->can('print', $report->fresh()));
        $this->assertDatabaseHas('santri_placements', ['santri_id' => $student->id, 'asrama_id' => $this->source->id, 'academic_year_id' => $this->year->id, 'end_date' => today()->subDay()->toDateString()]);
    }

    public function test_invalid_destinations_and_forged_selection_never_partially_move_students(): void
    {
        $member = $this->student('Anggota');
        $outside = app(SantriService::class)->save($this->admin, ['name' => 'Bukan anggota']);
        $wrong = Asrama::create(['name' => 'Putri', 'code' => 'PI', 'gender' => 'putri']);
        $inactive = Asrama::create(['name' => 'Nonaktif', 'code' => 'OFF', 'gender' => 'putra', 'is_active' => false]);
        foreach ([[$this->source->id, [$member->id]], [$wrong->id, [$member->id]], [$inactive->id, [$member->id]], [999999, [$member->id]], [$this->target->id, [$member->id, $outside->id]], [$this->target->id, [$member->id, $member->id]]] as [$target, $ids]) {
            try {
                app(AsramaStudentService::class)->transferMany($this->admin, $this->source->id, $target, $this->year->id, $ids);
                $this->fail('Invalid transfer must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
            $this->assertSame($this->source->id, $member->fresh()->currentPlacement->asrama_id);
            $this->assertDatabaseCount('santri_placements', 1);
        }
    }

    public function test_changed_membership_after_confirmation_rejects_entire_transfer_and_context_changes_clear_selection(): void
    {
        $first = $this->student('Pertama');
        $second = $this->student('Kedua');
        $page = Livewire::actingAs($this->admin)->test(ManageAsramaStudents::class, ['asrama' => $this->source])
            ->set('transferStudentIds', [(string) $first->id, (string) $second->id])->set('targetAsramaId', (string) $this->target->id)
            ->call('confirmTransfer')->assertSet('confirmingTransfer', true);
        app(AsramaStudentService::class)->transferMany($this->admin, $this->source->id, $this->target->id, $this->year->id, [$second->id]);
        $page->call('transferStudents')->assertHasErrors('transferStudentIds');
        $this->assertSame($this->source->id, $first->fresh()->currentPlacement->asrama_id);
        $page->set('transferStudentIds', [(string) $first->id])->assertSet('confirmingTransfer', false)
            ->call('confirmTransfer')->assertSet('confirmingTransfer', true)
            ->set('targetAsramaId', '')->assertSet('confirmingTransfer', false)
            ->set('yearId', 'legacy')->assertSet('transferStudentIds', [])->assertSet('targetAsramaId', '');
    }

    public function test_student_deactivated_after_review_cancels_entire_batch_without_closing_placements(): void
    {
        $first = $this->student('Pertama');
        $second = $this->student('Kedua');
        $page = Livewire::actingAs($this->admin)->test(ManageAsramaStudents::class, ['asrama' => $this->source])
            ->set('transferStudentIds', [(string) $first->id, (string) $second->id])->set('targetAsramaId', (string) $this->target->id)
            ->call('confirmTransfer')->assertSet('confirmingTransfer', true);
        $second->update(['is_active' => false]);
        $page->call('transferStudents')->assertHasErrors('transferStudentIds');
        $this->assertSame($this->source->id, $first->fresh()->currentPlacement->asrama_id);
        $this->assertSame($this->source->id, $second->fresh()->currentPlacement->asrama_id);
        $this->assertSame(0, $this->target->currentPlacements()->count());
        $this->assertDatabaseCount('santri_placements', 2);
    }

    public function test_only_active_admin_can_transfer(): void
    {
        $student = $this->student('Ahmad');
        foreach ([['role' => 'musyrif'], ['role' => 'musyrifah'], ['role' => 'koordinator'], ['role' => 'admin', 'is_active' => false]] as $attributes) {
            $user = User::factory()->create($attributes);
            Livewire::actingAs($user)->test(ManageAsramaStudents::class, ['asrama' => $this->source])->assertForbidden();
            try {
                app(AsramaStudentService::class)->transferMany($user, $this->source->id, $this->target->id, $this->year->id, [$student->id]);
                $this->fail('Unauthorized transfer must be rejected.');
            } catch (AuthorizationException) {
                $this->assertSame($this->source->id, $student->fresh()->currentPlacement->asrama_id);
            }
        }
    }
}
