<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('santri_placements', function (Blueprint $table): void {
            $table->foreignId('academic_year_id')->nullable()->constrained()->restrictOnDelete();
            $table->index(['academic_year_id', 'asrama_id', 'end_date'], 'placements_year_asrama_end');
        });

        // Only the unambiguous current roster is attributed; older history remains untouched.
        $years = DB::table('academic_years')->where('is_active', true)->pluck('id');
        if ($years->count() === 1) {
            DB::table('santri_placements')->whereNull('academic_year_id')
                ->whereDate('start_date', '<=', today()->toDateString())
                ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', today()->toDateString()))
                ->update(['academic_year_id' => $years->first()]);
        }
    }

    public function down(): void
    {
        Schema::table('santri_placements', function (Blueprint $table): void {
            $table->dropIndex('placements_year_asrama_end');
            $table->dropConstrainedForeignId('academic_year_id');
        });
    }
};
