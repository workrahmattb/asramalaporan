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

    /** @var list<int|string> */
    public array $transferStudentIds = [];

    public string $targetAsramaId = '';

    public bool $confirmingTransfer = false;

    /** @var list<int> */
    #[Locked]
    public array $reviewedTransferStudentIds = [];

    #[Locked]
    public ?int $reviewedTargetAsramaId = null;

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
        $this->clearTransferSelection();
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

    /** @return Builder<Santri> */
    private function memberStudents(): Builder
    {
        return Santri::whereHas('placements', fn ($query) => $query->forYear($this->selectedYearId())->ongoing()->where('asrama_id', $this->asramaId))
            ->when($this->search, fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$this->search.'%')->orWhere('nisn', 'like', '%'.$this->search.'%')));
    }

    public function updatedTransferStudentIds(): void
    {
        $this->cancelTransfer();
        $this->resetValidation('transferStudentIds');
    }

    public function updatedTargetAsramaId(): void
    {
        $this->cancelTransfer();
        $this->resetValidation('targetAsramaId');
    }

    public function toggleAllTransferStudents(): void
    {
        $this->authorizeRosterWrite();
        $ids = $this->memberStudents()->where('is_active', true)->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $selected = array_map('strval', $this->transferStudentIds);
        $this->transferStudentIds = array_values($ids !== [] && array_diff($ids, $selected) === []
            ? array_diff($selected, $ids) : array_unique(array_merge($selected, $ids)));
        $this->updatedTransferStudentIds();
    }

    public function clearTransferSelection(): void
    {
        $this->reset('transferStudentIds', 'targetAsramaId');
        $this->cancelTransfer();
        $this->resetValidation(['transferStudentIds', 'targetAsramaId']);
    }

    public function cancelTransfer(): void
    {
        $this->reset('confirmingTransfer', 'reviewedTransferStudentIds', 'reviewedTargetAsramaId');
    }

    public function confirmTransfer(): void
    {
        $this->authorizeRosterWrite();
        $this->validate(['transferStudentIds' => 'required|array|min:1', 'transferStudentIds.*' => 'required|integer|distinct', 'targetAsramaId' => 'required|integer|exists:asramas,id']);
        if (Santri::whereHas('placements', fn ($query) => $query->forYear($this->selectedYearId())->ongoing()->where('asrama_id', $this->asramaId))->where('is_active', true)->whereIn('id', $this->transferStudentIds)->count() !== count($this->transferStudentIds)) {
            $this->addError('transferStudentIds', 'Pilih santri aktif yang masih menjadi anggota asrama ini.');

            return;
        }
        $target = Asrama::findOrFail($this->targetAsramaId);
        $source = Asrama::findOrFail($this->asramaId);
        if ($target->id === $source->id || ! $target->is_active || ($source->gender && $target->gender && $source->gender !== $target->gender)) {
            $this->addError('targetAsramaId', 'Pilih asrama tujuan aktif yang berbeda dengan kategori sesuai.');

            return;
        }
        $this->reviewedTransferStudentIds = array_map('intval', $this->transferStudentIds);
        $this->reviewedTargetAsramaId = $target->id;
        $this->confirmingTransfer = true;
    }

    public function transferStudents(): void
    {
        $this->authorizeRosterWrite();
        if (! $this->confirmingTransfer || $this->reviewedTransferStudentIds === []
            || $this->reviewedTransferStudentIds !== array_map('intval', $this->transferStudentIds)
            || $this->reviewedTargetAsramaId !== (int) $this->targetAsramaId) {
            $this->cancelTransfer();
            $this->addError('transferStudentIds', 'Tinjau dan konfirmasi pilihan santri serta asrama tujuan terlebih dahulu.');

            return;
        }
        $count = app(AsramaStudentService::class)->transferMany(auth()->user(), $this->asramaId, $this->reviewedTargetAsramaId, $this->selectedYearId(), $this->reviewedTransferStudentIds);
        $this->clearTransferSelection();
        $this->cancelRemove();
        $this->resetPage();
        $this->notice = $count.' santri berhasil dipindahkan. Riwayat penempatan, nilai, rapor, dan catatan lama tetap tersimpan.';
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
        $students = $this->memberStudents()->orderBy('name')->orderBy('id')->paginate(10);
        $candidates = $this->availableStudents($asrama)
            ->when($this->candidateSearch, fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$this->candidateSearch.'%')->orWhere('nisn', 'like', '%'.$this->candidateSearch.'%')))
            ->orderBy('name')->orderBy('id');

        return view('livewire.admin.manage-asrama-students', [
            'transferEligibleIds' => $this->memberStudents()->where('is_active', true)->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'targetAsramas' => Asrama::where('is_active', true)->where('id', '!=', $asrama->id)->when($asrama->gender, fn ($query) => $query->where(fn ($query) => $query->whereNull('gender')->orWhere('gender', $asrama->gender)))->orderBy('name')->get(),
            'transferTarget' => $this->reviewedTargetAsramaId ? Asrama::find($this->reviewedTargetAsramaId) : null,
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
