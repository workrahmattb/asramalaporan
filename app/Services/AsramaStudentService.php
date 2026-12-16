<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Asrama;
use App\Models\Santri;
use App\Models\SantriPlacement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AsramaStudentService
{
    public function assign(User $user, int $asramaId, int $studentId): void
    {
        $this->assignMany($user, $asramaId, [$studentId]);
    }

    /** @param list<int> $studentIds */
    public function assignMany(User $user, int $asramaId, array $studentIds, ?int $yearId = null): int
    {
        Gate::forUser($user)->authorize('manage', Santri::class);
        Validator::make(['studentIds' => $studentIds], ['studentIds' => 'required|array|min:1', 'studentIds.*' => 'required|integer|distinct'])->validate();
        $yearId ??= AcademicYear::where('is_active', true)->orderByDesc('id')->value('id');

        return DB::transaction(function () use ($asramaId, $studentIds, $yearId): int {
            if ($yearId !== null) {
                AcademicYear::whereKey($yearId)->lockForUpdate()->firstOrFail();
            }
            $asrama = Asrama::whereKey($asramaId)->lockForUpdate()->firstOrFail();
            if (! $asrama->is_active) {
                throw ValidationException::withMessages(['asrama_id' => 'Aktifkan asrama sebelum menambahkan santri.']);
            }
            $students = Santri::whereIn('id', $studentIds)->orderBy('id')->lockForUpdate()->get();
            if ($students->count() !== count($studentIds)) {
                throw ValidationException::withMessages(['studentIds' => 'Sebagian santri tidak ditemukan. Periksa pilihan santri.']);
            }
            foreach ($students as $student) {
                if (! $student->is_active || $student->placements()->forYear($yearId)->ongoing()->exists()) {
                    throw ValidationException::withMessages(['studentIds' => $student->name.' sudah ditempatkan pada tahun ini atau nonaktif. Batalkan pilihannya dan coba lagi.']);
                }
                if ($asrama->gender && $student->gender && $asrama->gender !== $student->gender) {
                    throw ValidationException::withMessages(['asrama_id' => 'Kategori '.$student->name.' tidak sesuai dengan asrama tujuan.']);
                }
            }
            foreach ($students as $student) {
                $student->placements()->create(['academic_year_id' => $yearId, 'asrama_id' => $asrama->id, 'start_date' => today()->toDateString()]);
                if (! $student->gender && $asrama->gender) {
                    $student->update(['gender' => $asrama->gender]);
                }
            }

            return $students->count();
        }, 3);
    }

    public function remove(User $user, int $asramaId, int $studentId, ?int $yearId = null): void
    {
        Gate::forUser($user)->authorize('manage', Santri::class);
        $yearId ??= AcademicYear::where('is_active', true)->orderByDesc('id')->value('id');
        DB::transaction(function () use ($asramaId, $studentId, $yearId): void {
            if ($yearId !== null) {
                AcademicYear::whereKey($yearId)->lockForUpdate()->firstOrFail();
            }
            Asrama::whereKey($asramaId)->lockForUpdate()->firstOrFail();
            $student = Santri::whereKey($studentId)->lockForUpdate()->firstOrFail();
            $placement = $student->placements()->forYear($yearId)->ongoing()->where('asrama_id', $asramaId)->lockForUpdate()->first();
            if (! $placement) {
                throw ValidationException::withMessages(['studentId' => 'Penempatan santri sudah berubah. Muat ulang daftar asrama.']);
            }
            $student->placements()->whereKey($placement->id)->update(['end_date' => today()->subDay()->toDateString()]);
        }, 3);
    }

    /** @param list<int|string> $studentIds */
    public function transferMany(User $user, int $sourceAsramaId, int $targetAsramaId, ?int $yearId, array $studentIds): int
    {
        Gate::forUser($user)->authorize('manage', Santri::class);
        Validator::make(['transferStudentIds' => $studentIds, 'targetAsramaId' => $targetAsramaId], [
            'transferStudentIds' => 'required|array|min:1',
            'transferStudentIds.*' => 'required|integer|distinct',
            'targetAsramaId' => 'required|integer',
        ])->validate();
        if ($sourceAsramaId === $targetAsramaId) {
            throw ValidationException::withMessages(['targetAsramaId' => 'Pilih asrama tujuan yang berbeda dari asrama asal.']);
        }
        $ids = array_map('intval', $studentIds);
        sort($ids);

        return DB::transaction(function () use ($user, $sourceAsramaId, $targetAsramaId, $yearId, $ids): int {
            if ($yearId !== null) {
                AcademicYear::whereKey($yearId)->lockForUpdate()->firstOrFail();
            } elseif (AcademicYear::where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['yearId' => 'Pilih tahun ajaran sebelum memindahkan data lama.']);
            }
            $asramas = Asrama::whereIn('id', [$sourceAsramaId, $targetAsramaId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $asramas->get($sourceAsramaId);
            $target = $asramas->get($targetAsramaId);
            if (! $source || ! $target || ! $target->is_active || ($source->gender && $target->gender && $source->gender !== $target->gender)) {
                throw ValidationException::withMessages(['targetAsramaId' => 'Pilih asrama tujuan aktif dengan kategori yang sesuai.']);
            }
            $students = Santri::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $placements = SantriPlacement::forYear($yearId)->ongoing()->whereIn('santri_id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($students->count() !== count($ids) || $placements->count() !== count($ids)
                || $placements->where('asrama_id', $sourceAsramaId)->pluck('santri_id')->unique()->count() !== count($ids)) {
                throw ValidationException::withMessages(['transferStudentIds' => 'Penempatan sebagian santri sudah berubah atau tidak sesuai asrama asal. Muat ulang dan pilih kembali.']);
            }
            foreach ($students as $student) {
                if (! $student->is_active || ($target->gender && $student->gender && $target->gender !== $student->gender)) {
                    throw ValidationException::withMessages(['transferStudentIds' => 'Hanya santri aktif dengan kategori sesuai asrama tujuan yang dapat dipindahkan. Tidak ada santri yang dipindahkan.']);
                }
            }
            SantriPlacement::whereIn('id', $placements->modelKeys())->update(['end_date' => today()->subDay()->toDateString()]);
            $this->assignMany($user, $targetAsramaId, $ids, $yearId);

            return count($ids);
        }, 3);
    }

    /**
     * @param  list<int|string>  $studentIds
     * @return array{copied:int,skipped:int}
     */
    public function copyFromYear(User $user, int $asramaId, ?int $sourceYearId, int $targetYearId, array $studentIds): array
    {
        Gate::forUser($user)->authorize('manage', Santri::class);

        Validator::make(['copyStudentIds' => $studentIds], ['copyStudentIds' => 'required|array|min:1', 'copyStudentIds.*' => 'required|integer|distinct'])->validate();
        $studentIds = array_map('intval', $studentIds);

        return DB::transaction(function () use ($user, $asramaId, $sourceYearId, $targetYearId, $studentIds): array {
            $years = AcademicYear::whereIn('id', array_filter([$sourceYearId, $targetYearId]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $target = $years->get($targetYearId);
            $source = $sourceYearId ? $years->get($sourceYearId) : null;
            if (! $target || ($sourceYearId !== null && (! $source || $source->id === $target->id || ($source->start_date && $target->start_date ? $source->start_date->gte($target->start_date) : $source->id >= $target->id)))) {
                throw ValidationException::withMessages(['sourceYearId' => 'Pilih tahun sumber sebelum tahun tujuan.']);
            }
            $asrama = Asrama::whereKey($asramaId)->lockForUpdate()->firstOrFail();
            if (! $asrama->is_active) {
                throw ValidationException::withMessages(['asrama_id' => 'Aktifkan asrama sebelum menyalin penempatan.']);
            }
            $ids = SantriPlacement::forYear($sourceYearId)->ongoing()->where('asrama_id', $asramaId)->whereIn('santri_id', $studentIds)->pluck('santri_id')->unique();
            if ($ids->count() !== count($studentIds)) {
                throw ValidationException::withMessages(['copyStudentIds' => 'Pilihan santri tidak sesuai anggota sumber. Muat ulang dan pilih kembali.']);
            }
            $students = Santri::with(['placements' => fn ($query) => $query->forYear($targetYearId)->ongoing()])->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $sourceMembers = SantriPlacement::forYear($sourceYearId)->ongoing()->where('asrama_id', $asramaId)->whereIn('santri_id', $ids)->lockForUpdate()->pluck('santri_id');
            if ($sourceMembers->count() !== count($studentIds) || $students->count() !== count($studentIds)) {
                throw ValidationException::withMessages(['copyStudentIds' => 'Anggota sumber berubah. Muat ulang dan pilih kembali.']);
            }
            $eligible = $students->filter(fn (Santri $student) => $sourceMembers->contains($student->id) && $student->is_active
                && (! $asrama->gender || ! $student->gender || $asrama->gender === $student->gender)
                && $student->placements->isEmpty())->values()->map(fn (Santri $student): int => $student->id)->all();
            if ($eligible !== []) {
                $this->assignMany($user, $asramaId, array_values($eligible), $targetYearId);
            }

            return ['copied' => count($eligible), 'skipped' => $students->count() - count($eligible)];
        }, 3);
    }
}
