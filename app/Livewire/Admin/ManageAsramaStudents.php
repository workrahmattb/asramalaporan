<?php

namespace App\Livewire\Admin;

use App\Models\AcademicYear;
use App\Models\Asrama;
use App\Models\Santri;
use App\Services\AsramaStudentService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class ManageAsramaStudents extends Component
{
    use WithPagination;

    #[Locked]
    public int $asramaId;

    #[Url]
    public string $yearId = '';

    public string $sourceYearId = '';

    public bool $confirmingCopy = false;

    /** @var list<int|string> */
    public array $copyStudentIds = [];

    /** @var list<int> */
    #[Locked]
    public array $reviewedCopyStudentIds = [];

    public bool $showDropdown = false;

    public bool $confirmingRemoval = false;

    #[Locked]
    public ?int $removalId = null;

    public string $search = '';

    public string $candidateSearch = '';

    /** @var list<int> */
    public array $studentIds = [];

    public string $notice = '';

    public function mount(Asrama $asrama): void
    {
        $this->authorize('manage', Santri::class);
        $this->asramaId = $asrama->id;
        if ($this->yearId === '') {
            $this->yearId = (string) (AcademicYear::where('is_active', true)->orderByDesc('id')->value('id') ?? 'legacy');
        }
    }

    /** @return Builder<Santri> */
    private function availableStudents(Asrama $asrama): Builder
    {
        return Santri::where('is_active', true)->whereDoesntHave('placements', fn ($query) => $query->forYear($this->selectedYearId())->ongoing())
            ->when($asrama->gender, fn ($q) => $q->where(fn ($q) => $q->whereNull('gender')->orWhere('gender', $asrama->gender)));
    }

    private function selectedYearId(): ?int
    {
        abort_unless($this->yearId === 'legacy' || (ctype_digit($this->yearId) && AcademicYear::whereKey($this->yearId)->exists()), 404);

        return $this->yearId === 'legacy' ? null : (int) $this->yearId;
    }

    private function authorizeRosterWrite(): void
    {
        $this->authorize('manage', Santri::class);
        if ($this->selectedYearId() === null && AcademicYear::where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['yearId' => 'Data lama hanya untuk ditinjau. Pilih tahun ajaran tujuan untuk menyalin penempatan.']);
        }
    }

    public function updatedYearId(): void
    {
        $this->selectedYearId();
        $this->clearSelection();
        $this->cancelRemove();
        $this->reset('notice', 'sourceYearId', 'confirmingCopy', 'copyStudentIds', 'reviewedCopyStudentIds');
        $this->resetPage('copyPage');
        $this->resetPage();
    }

    public function updatedSourceYearId(): void
    {
        $this->reset('copyStudentIds', 'reviewedCopyStudentIds', 'confirmingCopy', 'notice');
        $this->resetValidation('copyStudentIds');
        $this->resetPage('copyPage');
    }

    /** @return Builder<Santri> */
    private function copySourceStudents(): Builder
    {
        return Santri::whereHas('placements', fn ($query) => $query->forYear($this->sourceYearId === 'legacy' ? null : (int) $this->sourceYearId)->ongoing()->where('asrama_id', $this->asramaId));
    }

    /** @return Builder<Santri> */
    private function eligibleCopyStudents(): Builder
    {
        $asrama = Asrama::findOrFail($this->asramaId);

        return $this->copySourceStudents()->where('is_active', true)
            ->when($asrama->gender, fn ($query) => $query->where(fn ($query) => $query->whereNull('gender')->orWhere('gender', $asrama->gender)))
            ->whereDoesntHave('placements', fn ($query) => $query->forYear($this->selectedYearId())->ongoing());
    }

    public function updatedCopyStudentIds(): void
    {
        $this->reset('confirmingCopy', 'reviewedCopyStudentIds', 'notice');
        $this->resetValidation('copyStudentIds');
    }

    public function toggleAllCopyStudents(): void
    {
        $this->authorizeRosterWrite();
        $this->validate(['sourceYearId' => $this->sourceYearId === 'legacy' ? 'in:legacy' : 'required|integer|exists:academic_years,id']);
        $ids = $this->eligibleCopyStudents()->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->copyStudentIds = $ids !== [] && count(array_diff($ids, array_map('strval', $this->copyStudentIds))) === 0 ? [] : array_values($ids);
        $this->updatedCopyStudentIds();
    }

    public function confirmCopy(): void
    {
        $this->authorizeRosterWrite();
        $this->validate(['sourceYearId' => $this->sourceYearId === 'legacy' ? 'in:legacy' : 'required|integer|exists:academic_years,id', 'copyStudentIds' => 'required|array|min:1', 'copyStudentIds.*' => 'required|integer|distinct']);
        $this->reviewedCopyStudentIds = array_map('intval', $this->copyStudentIds);
        $this->confirmingCopy = true;
    }

    public function copyStudents(): void
    {
        $this->authorizeRosterWrite();
        if (! $this->confirmingCopy || $this->selectedYearId() === null) {
            $this->addError('sourceYearId', 'Pilih sumber dan tinjau penyalinan terlebih dahulu.');

            return;
        }
        $this->validate(['sourceYearId' => $this->sourceYearId === 'legacy' ? 'in:legacy' : 'required|integer|exists:academic_years,id', 'copyStudentIds' => 'required|array|min:1', 'copyStudentIds.*' => 'required|integer|distinct']);
        if (array_map('intval', $this->copyStudentIds) !== $this->reviewedCopyStudentIds) {
            $this->updatedCopyStudentIds();
            $this->addError('copyStudentIds', 'Santri yang dipilih berubah. Tinjau kembali sebelum menyalin.');

            return;
        }
        $result = app(AsramaStudentService::class)->copyFromYear(auth()->user(), $this->asramaId, $this->sourceYearId === 'legacy' ? null : (int) $this->sourceYearId, $this->selectedYearId(), $this->copyStudentIds);
        $this->clearSelection();
        $this->reset('confirmingCopy', 'copyStudentIds', 'reviewedCopyStudentIds');
        $this->resetPage();
        $this->notice = $result['copied'].' santri berhasil disalin. '.$result['skipped'].' dilewati karena sudah ditempatkan, nonaktif, atau kategorinya berbeda. Nilai dan rapor tidak disalin.';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedCandidateSearch(): void
    {
        $this->showDropdown = true;
        $this->resetPage('candidatePage');
    }

    public function openCandidates(): void
    {
        $this->authorize('manage', Santri::class);
        $this->showDropdown = true;
    }

    public function selectStudent(int $id): void
    {
        $this->authorize('manage', Santri::class);
        if (in_array($id, $this->studentIds, true)) {
            $this->studentIds = array_values(array_diff($this->studentIds, [$id]));
        } else {
            $asrama = Asrama::findOrFail($this->asramaId);
            if (! $this->availableStudents($asrama)->whereKey($id)->exists()) {
                $this->addError('studentIds', 'Santri sudah ditempatkan, nonaktif, atau kategorinya tidak sesuai. Pilih santri lain.');

                return;
            }
            $this->studentIds[] = $id;
        }
        $this->showDropdown = true;
        $this->notice = '';
        $this->resetValidation();
    }

    public function clearSelection(): void
    {
        $this->reset('studentIds', 'candidateSearch', 'showDropdown');
        $this->resetPage('candidatePage');
        $this->resetValidation();
    }

    public function save(): void
    {
        $this->authorize('manage', Santri::class);
        $this->validate(['studentIds' => 'required|array|min:1', 'studentIds.*' => 'required|integer|distinct']);
        $this->authorizeRosterWrite();
        $count = app(AsramaStudentService::class)->assignMany(auth()->user(), $this->asramaId, $this->studentIds, $this->selectedYearId());
        $this->clearSelection();
        $this->resetPage();
        $this->notice = $count.' santri berhasil ditambahkan ke asrama.';
    }

    public function confirmRemove(int $id): void
    {
        $this->authorize('manage', Santri::class);
        if (! Santri::whereKey($id)->whereHas('placements', fn ($q) => $q->forYear($this->selectedYearId())->ongoing()->where('asrama_id', $this->asramaId))->exists()) {
            $this->addError('studentId', 'Penempatan santri sudah berubah. Muat ulang daftar asrama.');

            return;
        }
        $this->authorizeRosterWrite();
        $this->removalId = $id;
        $this->confirmingRemoval = true;
    }

    public function cancelRemove(): void
    {
        $this->reset('removalId', 'confirmingRemoval');
    }

    public function remove(): void
    {
        $this->authorize('manage', Santri::class);
        if (! $this->removalId) {
            $this->addError('studentId', 'Pilih santri yang akan dikeluarkan terlebih dahulu.');

            return;
        }
        $this->authorizeRosterWrite();
        app(AsramaStudentService::class)->remove(auth()->user(), $this->asramaId, $this->removalId, $this->selectedYearId());
        $this->cancelRemove();
        $this->resetPage();
        $this->notice = 'Santri dikeluarkan dari asrama. Identitas dan riwayatnya tetap tersimpan.';
    }

    public function render(): View
    {
        $this->authorize('manage', Santri::class);
        validator(['search' => $this->search, 'candidateSearch' => $this->candidateSearch, 'studentIds' => $this->studentIds], ['studentIds' => 'array', 'studentIds.*' => 'integer|distinct', 'search' => 'string|max:255', 'candidateSearch' => 'string|max:255'])->validate();
        $yearId = $this->selectedYearId();
        $asrama = Asrama::findOrFail($this->asramaId);
        $students = Santri::whereHas('placements', fn ($q) => $q->forYear($yearId)->ongoing()->where('asrama_id', $asrama->id))
            ->when($this->search, fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$this->search.'%')->orWhere('nisn', 'like', '%'.$this->search.'%')))
            ->orderBy('name')->orderBy('id')->paginate(10);
        $candidates = $this->availableStudents($asrama)
            ->when($this->candidateSearch, fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$this->candidateSearch.'%')->orWhere('nisn', 'like', '%'.$this->candidateSearch.'%')))
            ->orderBy('name')->orderBy('id');

        return view('livewire.admin.manage-asrama-students', [
            'eligibleCopyIds' => $this->sourceYearId !== '' ? $this->eligibleCopyStudents()->pluck('id')->map(fn ($id) => (string) $id)->all() : [],
            'copyCandidates' => $this->sourceYearId !== '' ? $this->copySourceStudents()->orderBy('name')->orderBy('id')->paginate(10, pageName: 'copyPage') : null,
            'years' => AcademicYear::orderByDesc('start_date')->orderByDesc('id')->get(),
            'selectedYear' => $yearId ? AcademicYear::findOrFail($yearId) : null,
            'canManageRoster' => $yearId !== null || ! AcademicYear::where('is_active', true)->exists(),
            'selectedStudents' => Santri::whereIn('id', $this->studentIds)->orderBy('name')->get(),
            'pendingRemoval' => $this->removalId ? Santri::find($this->removalId) : null,
            'asrama' => $asrama,
            'students' => $students,
            'candidates' => $this->showDropdown ? $candidates->paginate(10, pageName: 'candidatePage') : null,
        ])->layout('layouts.simus');
    }
}
