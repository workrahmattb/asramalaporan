<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SantriPlacement extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date'];
    }

    /** @param Builder<SantriPlacement> $query
     * @return Builder<SantriPlacement>
     */
    public function scopeForYear(Builder $query, ?int $yearId): Builder
    {
        return $yearId === null ? $query->whereNull('academic_year_id') : $query->where('academic_year_id', $yearId);
    }

    /** @param Builder<SantriPlacement> $query
     * @return Builder<SantriPlacement>
     */
    public function scopeCurrentYear(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('academic_year_id', AcademicYear::select('id')->where('is_active', true)->orderByDesc('id')->limit(1))
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('academic_year_id')->whereNotExists(
                    AcademicYear::selectRaw('1')->where('is_active', true)
                ));
        });
    }

    /** @param Builder<SantriPlacement> $query
     * @return Builder<SantriPlacement>
     */
    public function scopeOngoing(Builder $query): Builder
    {
        return $query->whereDate('start_date', '<=', today())->where(fn (Builder $query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', today()));
    }

    /** @return BelongsTo<AcademicYear,$this> */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /** @return BelongsTo<Santri,$this> */
    public function santri(): BelongsTo
    {
        return $this->belongsTo(Santri::class);
    }

    /** @return BelongsTo<Asrama,$this> */
    public function asrama(): BelongsTo
    {
        return $this->belongsTo(Asrama::class);
    }
}
