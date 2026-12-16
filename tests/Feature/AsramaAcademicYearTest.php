<?php

namespace Tests\Feature;

use App\Livewire\Admin\ManageAsrama;
use App\Livewire\Admin\ManageAsramaStudents;
use App\Livewire\Assessments\AspectGradeForm;
use App\Models\AcademicYear;
use App\Models\Asrama;
use App\Models\DailyReport;
use App\Models\DailyTask;
use App\Models\Santri;
use App\Models\SantriPlacement;
use App\Models\User;
use App\Services\AcademicPeriodService;
use App\Services\AcademicYearService;
use App\Services\AsramaStudentService;
use App\Services\SantriAssessmentService;
use App\Services\SantriService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AsramaAcademicYearTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Asrama $asrama;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 15)->startOfDay());
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->asrama = Asrama::create(['name' => 'Asrama A', 'code' => 'AA', 'gender' => 'putra']);
    }

    private function year(string $name, string $start, bool $active = false): AcademicYear
    {
        return AcademicYear::factory()->create(['name' => $name, 'start_date' => $start, 'end_date' => date('Y-m-d', strtotime($start.' +1 year -1 day')), 'is_active' => $active]);
    }

    private function student(string $name): Santri
    {
        return app(SantriService::class)->save($this->admin, ['name' => $name, 'gender' => 'putra']);
    }

    public function test_year_switch_changes_current_roster_and_admin_can_inspect_history_without_changing_global_year(): void
    {
        $old = $this->year('2026/2027', '2026-07-01', true);
        $new = $this->year('2027/2028', '2027-07-01');
        $first = $this->student('Anggota lama');
        $second = $this->student('Anggota baru');
        $service = app(AsramaStudentService::class);
        $service->assignMany($this->admin, $this->asrama->id, [$first->id], $old->id);
        $service->assignMany($this->admin, $this->asrama->id, [$second->id], $new->id);
        $this->assertNotNull($first->fresh()->currentPlacement);
        $this->assertNull($second->fresh()->currentPlacement);
        app(AcademicYearService::class)->toggleYear($this->admin, $new->id);
        $this->assertNull($first->fresh()->currentPlacement);
        $this->assertSame($new->id, $second->fresh()->currentPlacement->academic_year_id);
        Livewire::actingAs($this->admin)->test(ManageAsramaStudents::class, ['asrama' => $this->asrama])
            ->assertSet('yearId', (string) $new->id)->assertSee('Anggota baru')->assertDontSee('Anggota lama')
            ->set('yearId', (string) $old->id)->assertSee('Anggota lama')->assertDontSee('Anggota baru');
        $this->assertTrue($new->fresh()->is_active);
        $this->actingAs($this->admin)->get(route('admin.asrama-students', ['asrama' => $this->asrama, 'yearId' => $old->id]))
            ->assertOk()->assertSee('Anggota lama')->assertDontSee('Anggota baru');
        Livewire::actingAs($this->admin)->test(ManageAsrama::class)->assertSet('yearId', (string) $new->id)
            ->assertViewHas('records', fn ($records) => $records->first()->current_placements_count === 1)
            ->set('yearId', (string) $old->id)->assertViewHas('records', fn ($records) => $records->first()->current_placements_count === 1);
    }

    public function test_copy_is_explicit_idempotent_and_preserves_all_preexisting_reports_grades_notes_and_files(): void
    {
        $old = $this->year('2026/2027', '2026-07-01', true);
        $new = $this->year('2027/2028', '2027-07-01');
        $student = $this->student('Ahmad');
        app(AsramaStudentService::class)->assign($this->admin, $this->asrama->id, $student->id);
        $pembina = User::factory()->create(['role' => 'musyrif']);
        $pembina->asramas()->attach($this->asrama, ['assignment_role' => 'musyrif', 'start_date' => today()->toDateString()]);
        $period = $old->semesters()->create(['name' => 'Ganjil', 'semester' => 'Ganjil', 'start_date' => today(), 'end_date' => today()->addMonth(), 'is_active' => true, 'rating_labels' => ['A', 'B']]);
        $aspect = $period->aspects()->create(['title' => 'Adab', 'sort_order' => 1]);
        $report = app(SantriAssessmentService::class)->save($pembina, $student->fresh(), $period, ['status' => 'draft', 'ratings' => [$aspect->id => 'A'], 'development' => 'Catatan lama', 'next_focus' => 'Fokus lama']);
        app(SantriService::class)->addNote($pembina, $student->fresh(), ['note_date' => today()->toDateString(), 'category' => 'positive', 'content' => 'Catatan pembina']);
        $daily = DailyReport::create(['user_id' => $pembina->id, 'asrama_id' => $this->asrama->id, 'report_date' => today(), 'status' => 'submitted', 'notes' => 'Kegiatan lama']);
        $task = DailyTask::create(['title' => 'Kegiatan', 'sort_order' => 1]);
        $daily->items()->create(['daily_task_id' => $task->id, 'task_title' => 'Snapshot kegiatan', 'sort_order' => 1, 'is_completed' => true]);
        $daily->photos()->create(['file_path' => 'private/existing.jpg', 'original_name' => 'existing.jpg', 'mime_type' => 'image/jpeg', 'file_size' => 123]);
        $tables = ['santri_assessments', 'santri_assessment_items', 'assessment_audits', 'guidance_notes', 'daily_reports', 'daily_report_items', 'daily_report_photos', 'santri_placements'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $component = Livewire::actingAs($this->admin)->test(ManageAsramaStudents::class, ['asrama' => $this->asrama])
            ->set('yearId', (string) $new->id)->set('sourceYearId', (string) $old->id)
            ->assertSee('Ahmad')->call('copyStudents')->assertHasErrors('sourceYearId');
        $this->assertDatabaseCount('santri_placements', 1);
        $component->set('copyStudentIds', [(string) $student->id])->call('confirmCopy')->assertSet('confirmingCopy', true)->call('copyStudents')->assertHasNoErrors()->assertSee('1 santri berhasil disalin');
        $this->assertDatabaseCount('santri_placements', 2);
        foreach ($tables as $table) {
            $actual = DB::table($table)->when($table === 'santri_placements', fn ($q) => $q->where('academic_year_id', $old->id))->orderBy('id')->get()->toJson();
            $this->assertSame($before[$table], $actual, $table.' must not be rewritten');
        }
        $component->call('confirmCopy')->assertHasErrors('copyStudentIds');
        $this->assertSame(['copied' => 0, 'skipped' => 1], app(AsramaStudentService::class)->copyFromYear($this->admin, $this->asrama->id, $old->id, $new->id, [$student->id]));
        app(AcademicYearService::class)->toggleYear($this->admin, $new->id);
        $this->assertSame($new->id, $student->fresh()->currentPlacement->academic_year_id);
        $this->assertSame($old->id, $report->fresh()->period->academic_year_id);
        $this->assertTrue($pembina->can('print', $report->fresh()));
        $newPeriod = $new->semesters()->create(['name' => 'Ganjil Baru', 'semester' => 'Ganjil', 'start_date' => today(), 'end_date' => today()->addMonth(), 'rating_labels' => ['A', 'B']]);
        $newAspect = $newPeriod->aspects()->create(['title' => 'Adab Baru', 'sort_order' => 1]);
        app(AcademicPeriodService::class)->activate($this->admin, $new->id, $newPeriod->id);
        app(SantriAssessmentService::class)->save($pembina, $student->fresh(), $newPeriod, ['status' => 'draft', 'ratings' => [$newAspect->id => 'B']]);
        $this->assertSame('A', $report->fresh()->items->first()->rating);
        $this->assertSame('Catatan lama', $report->fresh()->development);
        $this->assertDatabaseCount('santri_assessments', 2);
        Livewire::actingAs($pembina)->test(AspectGradeForm::class, ['asrama' => $this->asrama, 'aspect' => $aspect])->assertForbidden();
    }

    public function test_existing_target_placement_is_never_overwritten_and_inactive_or_wrong_category_students_are_skipped(): void
    {
        $old = $this->year('2026/2027', '2026-07-01', true);
        $new = $this->year('2027/2028', '2027-07-01');
        $service = app(AsramaStudentService::class);
        $placed = $this->student('Sudah ditempatkan');
        $inactive = $this->student('Nonaktif');
        $wrong = $this->student('Kategori berubah');
        $service->assignMany($this->admin, $this->asrama->id, [$placed->id, $inactive->id, $wrong->id], $old->id);
        $other = Asrama::create(['name' => 'Asrama B', 'code' => 'BB', 'gender' => 'putra']);
        $service->assignMany($this->admin, $other->id, [$placed->id], $new->id);
        $inactive->update(['is_active' => false]);
        $wrong->update(['gender' => 'putri']);
        $result = $service->copyFromYear($this->admin, $this->asrama->id, $old->id, $new->id, [$placed->id, $inactive->id, $wrong->id]);
        $this->assertSame(['copied' => 0, 'skipped' => 3], $result);
        $this->assertDatabaseHas('santri_placements', ['santri_id' => $placed->id, 'academic_year_id' => $new->id, 'asrama_id' => $other->id]);
        $this->assertDatabaseCount('santri_placements', 4);
    }

    public function test_removal_and_identity_edit_only_affect_active_or_selected_year_and_year_with_placements_cannot_be_deleted(): void
    {
        $old = $this->year('2026/2027', '2026-07-01', true);
        $new = $this->year('2027/2028', '2027-07-01');
        $student = $this->student('Ahmad');
        $service = app(AsramaStudentService::class);
        $service->assignMany($this->admin, $this->asrama->id, [$student->id], $old->id);
        $service->assignMany($this->admin, $this->asrama->id, [$student->id], $new->id);
        Livewire::actingAs($this->admin)->test(ManageAsramaStudents::class, ['asrama' => $this->asrama])
            ->set('yearId', (string) $new->id)->call('confirmRemove', $student->id)->call('remove')->assertHasNoErrors();
        $this->assertNotNull($student->fresh()->currentPlacement);
        $this->assertNull($student->placements()->forYear($old->id)->first()->end_date);
        try {
            app(AcademicYearService::class)->delete($this->admin, $old->id);
            $this->fail('Year with placements must remain available.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('year', $exception->errors());
        }
        $other = Asrama::create(['name' => 'Asrama B', 'code' => 'BB', 'gender' => 'putra']);
        app(SantriService::class)->save($this->admin, ['name' => 'Ahmad', 'asrama_id' => $other->id], $student->id);
        $this->assertSame($other->id, $student->fresh()->currentPlacement->asrama_id);
        $this->assertSame(1, $student->placements()->forYear($new->id)->count());
    }

    public function test_year_and_source_changes_clear_selection_confirmation_and_pagination_and_invalid_context_is_rejected(): void
    {
        $old = $this->year('2026/2027', '2026-07-01', true);
        $new = $this->year('2027/2028', '2027-07-01');
        $student = $this->student('Ahmad');
        $component = Livewire::actingAs($this->admin)->test(ManageAsramaStudents::class, ['asrama' => $this->asrama])
            ->call('selectStudent', $student->id)->set('sourceYearId', 'legacy')->set('copyStudentIds', [(string) $student->id])->call('confirmCopy')
            ->call('setPage', 2)->set('yearId', (string) $new->id)
            ->assertSet('studentIds', [])->assertSet('sourceYearId', '')->assertSet('confirmingCopy', false)->assertSet('paginators.page', 1)
            ->set('sourceYearId', (string) $new->id)->set('copyStudentIds', [(string) $student->id])->call('confirmCopy')->call('copyStudents')->assertHasErrors('sourceYearId');
        $component->set('yearId', 'legacy')->set('studentIds', [$student->id])->call('save')->assertHasErrors('yearId');
        $this->assertDatabaseCount('santri_placements', 0);
        $this->actingAs($this->admin)->get(route('admin.asramas', ['yearId' => 999999]))->assertNotFound();
        Livewire::actingAs(User::factory()->create(['role' => 'musyrif']))->test(ManageAsramaStudents::class, ['asrama' => $this->asrama])->assertForbidden();
    }

    public function test_upgrade_preserves_legacy_rows_and_only_attributes_current_roster_when_active_year_is_unambiguous(): void
    {
        $year = $this->year('2026/2027', '2026-07-01', true);
        $student = $this->student('Ahmad');
        $migration = require database_path('migrations/2026_12_15_115923_add_academic_year_to_santri_placements.php');
        $migration->down();
        $current = DB::table('santri_placements')->insertGetId(['santri_id' => $student->id, 'asrama_id' => $this->asrama->id, 'start_date' => '2026-07-01', 'end_date' => null]);
        $old = DB::table('santri_placements')->insertGetId(['santri_id' => $student->id, 'asrama_id' => $this->asrama->id, 'start_date' => '2025-07-01', 'end_date' => '2026-06-30']);
        $before = DB::table('santri_placements')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $migration->up();
        $after = DB::table('santri_placements')->orderBy('id')->get()->map(fn ($row) => collect((array) $row)->except('academic_year_id')->all())->all();
        $this->assertSame($before, $after);
        $this->assertDatabaseHas('santri_placements', ['id' => $current, 'academic_year_id' => $year->id]);
        $this->assertDatabaseHas('santri_placements', ['id' => $old, 'academic_year_id' => null]);
        $this->assertSame($current, $student->fresh()->currentPlacement->id);
    }

    public function test_upgrade_without_one_active_year_keeps_existing_memberships_as_legacy(): void
    {
        $student = $this->student('Data lama');
        foreach ([0, 2] as $activeCount) {
            if ($activeCount === 2) {
                $this->year('2026/2027', '2026-07-01', true);
                $this->year('2027/2028', '2027-07-01', true);
            }
            $migration = require database_path('migrations/2026_12_15_115923_add_academic_year_to_santri_placements.php');
            $migration->down();
            $id = DB::table('santri_placements')->insertGetId(['santri_id' => $student->id, 'asrama_id' => $this->asrama->id, 'start_date' => '2026-07-01', 'end_date' => null]);
            $migration->up();
            $this->assertDatabaseHas('santri_placements', ['id' => $id, 'academic_year_id' => null, 'asrama_id' => $this->asrama->id]);
        }
    }

    public function test_copy_checkboxes_select_all_across_pages_keep_individual_choices_and_only_copy_selected_students(): void
    {
        $old = $this->year('2026/2027', '2026-07-01', true);
        $new = $this->year('2027/2028', '2027-07-01');
        $ids = [];
        foreach (range(1, 11) as $i) {
            $student = $this->student(sprintf('Sumber %02d', $i));
            $ids[] = $student->id;
        }
        app(AsramaStudentService::class)->assignMany($this->admin, $this->asrama->id, $ids, $old->id);
        $inactive = $this->student('Nonaktif');
        app(AsramaStudentService::class)->assignMany($this->admin, $this->asrama->id, [$inactive->id], $old->id);
        $inactive->update(['is_active' => false]);
        $page = Livewire::actingAs($this->admin)->test(ManageAsramaStudents::class, ['asrama' => $this->asrama])
            ->set('yearId', (string) $new->id)->set('sourceYearId', (string) $old->id)
            ->assertDontSee('Salin penempatan santri')->assertDontSee('Tinjau penyalinan')
            ->call('confirmCopy')->assertHasErrors('copyStudentIds')
            ->call('toggleAllCopyStudents')->assertSet('copyStudentIds', array_map('strval', $ids))->assertSee('Salin penempatan santri')->assertSee('Tinjau penyalinan')
            ->call('setPage', 2, 'copyPage')->assertSet('copyStudentIds', array_map('strval', $ids))
            ->call('toggleAllCopyStudents')->assertSet('copyStudentIds', [])->assertDontSee('Salin penempatan santri')->assertDontSee('Tinjau penyalinan')
            ->set('copyStudentIds', [(string) $ids[0], (string) $ids[10]])
            ->call('confirmCopy')->assertSet('confirmingCopy', true);
        $page->set('copyStudentIds', [(string) $ids[10]])->assertSet('confirmingCopy', false)
            ->call('copyStudents')->assertHasErrors('sourceYearId');
        $page->call('confirmCopy')->call('copyStudents')->assertHasNoErrors()->assertSet('copyStudentIds', []);
        $this->assertSame([$ids[10]], SantriPlacement::forYear($new->id)->pluck('santri_id')->all());
        $this->assertSame(12, SantriPlacement::forYear($old->id)->count());
        $page->call('toggleAllCopyStudents')->assertSet('copyStudentIds', array_map('strval', array_slice($ids, 0, 10)))
            ->set('sourceYearId', 'legacy')->assertSet('copyStudentIds', [])->assertSet('confirmingCopy', false);
    }

    public function test_copy_rejects_forged_source_members_and_duplicate_ids_without_partial_writes(): void
    {
        $old = $this->year('2026/2027', '2026-07-01', true);
        $new = $this->year('2027/2028', '2027-07-01');
        $member = $this->student('Anggota sumber');
        $outside = $this->student('Bukan anggota');
        $service = app(AsramaStudentService::class);
        $service->assignMany($this->admin, $this->asrama->id, [$member->id], $old->id);
        foreach ([[$member->id, $outside->id], [$member->id, $member->id]] as $ids) {
            try {
                $service->copyFromYear($this->admin, $this->asrama->id, $old->id, $new->id, $ids);
                $this->fail('Invalid source selection must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertTrue(collect(array_keys($exception->errors()))->contains(fn ($key) => str_starts_with($key, 'copyStudentIds')));
            }
            $this->assertSame(0, SantriPlacement::forYear($new->id)->count());
        }
    }
}
