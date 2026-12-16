<div class="space-y-5">
    <a wire:navigate class="text-link" href="{{ route('admin.asramas', ['yearId' => $yearId]) }}">← Daftar asrama</a>
    <div class="page-heading"><div><p class="eyebrow">Kelola santri asrama</p><h1>{{ $asrama->name }}</h1><p>Tambahkan santri yang sudah terdaftar ke asrama ini.</p></div></div>
    @if(!$asrama->is_active)<p class="notice">Asrama nonaktif. Aktifkan asrama sebelum menambahkan santri.</p>@endif
    @if($notice)<p class="notice notice-success" role="status">{{ $notice }}</p>@endif
    @if($errors->any())<div class="notice notice-error" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <section class="panel space-y-4">
        <label for="asrama-academic-year">Tahun ajaran<select id="asrama-academic-year" name="yearId" wire:model.live="yearId"><option value="legacy">Data lama (belum terkait tahun)</option>@foreach($years as $year)<option value="{{ $year->id }}">{{ $year->name }}{{ $year->is_active ? ' · Aktif' : '' }}</option>@endforeach</select></label>
        <p class="caption">Daftar anggota untuk <strong>{{ $selectedYear?->name ?? 'data lama' }}</strong>. Mengganti pilihan ini tidak mengubah tahun aktif global.</p>
        @if(!$canManageRoster)<p class="notice">Data lama tetap tersimpan. Pilih tahun tujuan, lalu salin penempatan dari Data lama bila diperlukan.</p>@endif
    </section>
    @if($selectedYear)
    <section class="panel space-y-4">
        <h2>Pilih santri dari tahun sumber</h2>
        <p class="caption">Pilih tahun sumber lalu centang santri yang akan ditempatkan di {{ $selectedYear->name }}.</p>
        <label for="asrama-source-year">Tahun sumber<select id="asrama-source-year" name="sourceYearId" wire:model.live="sourceYearId"><option value="">Pilih tahun sumber</option><option value="legacy">Data lama (belum terkait tahun)</option>@foreach($years as $year)@if($year->id !== $selectedYear->id && ($year->start_date && $selectedYear->start_date ? $year->start_date->lt($selectedYear->start_date) : $year->id < $selectedYear->id))<option value="{{ $year->id }}">{{ $year->name }}</option>@endif @endforeach</select></label>
        @if($copyCandidates)
        <p class="caption" role="status">{{ $copyCandidates->total() }} anggota pada sumber · {{ count($copyStudentIds) }} santri dipilih. Santri nonaktif, kategori berbeda, atau yang sudah ditempatkan di tahun tujuan akan dilewati.</p>
        <label class="flex gap-3 items-center" x-data><input type="checkbox" wire:click="toggleAllCopyStudents" @checked(count($eligibleCopyIds) > 0 && count(array_diff($eligibleCopyIds, array_map('strval', $copyStudentIds))) === 0) @disabled(count($eligibleCopyIds) === 0 || !$asrama->is_active) wire:loading.attr="disabled" wire:target="toggleAllCopyStudents,copyStudents" x-bind:indeterminate="{{ count(array_intersect($eligibleCopyIds, array_map('strval', $copyStudentIds))) > 0 && count(array_diff($eligibleCopyIds, array_map('strval', $copyStudentIds))) > 0 ? 'true' : 'false' }}">Pilih semua santri yang bisa disalin ({{ count($eligibleCopyIds) }}, semua halaman)</label>
        <p class="caption">Centang nama yang akan disalin. Pilihan tetap tersimpan saat berpindah halaman.</p>
        <div class="table-wrap"><table><caption class="sr-only">Pratinjau anggota sumber penyalinan</caption><thead><tr><th scope="col">Pilih</th><th scope="col">No.</th><th scope="col">Nama santri</th><th scope="col">Status</th></tr></thead><tbody>
        @forelse($copyCandidates as $candidate)<tr wire:key="copy-{{ $yearId }}-{{ $sourceYearId }}-{{ $candidate->id }}"><td><input type="checkbox" wire:model.live="copyStudentIds" value="{{ $candidate->id }}" aria-label="Pilih {{ $candidate->name }} untuk disalin" @disabled(!in_array((string) $candidate->id, $eligibleCopyIds, true) || !$asrama->is_active) wire:loading.attr="disabled" wire:target="copyStudents,toggleAllCopyStudents"></td><td>{{ $copyCandidates->firstItem() + $loop->index }}</td><td>{{ $candidate->name }}</td><td>{{ in_array((string) $candidate->id, $eligibleCopyIds, true) ? 'Bisa dipilih' : 'Tidak tersedia · dilewati' }}</td></tr>@empty<tr><td colspan="4" class="table-empty">Tidak ada anggota pada sumber ini.</td></tr>@endforelse
        </tbody></table></div>{{ $copyCandidates->links(data: ['scrollTo' => false]) }}
        @endif
    </section>
    @if(count($copyStudentIds))
    <section class="panel space-y-4" aria-labelledby="copy-placement-heading">
        <h2 id="copy-placement-heading">Salin penempatan santri</h2>
        <p class="caption" role="status">{{ count($copyStudentIds) }} santri dipilih untuk disalin ke {{ $selectedYear->name }}. Tahun tujuan tetap terpisah dari sumber; nilai, catatan, dan rapor tidak disalin atau diubah.</p>
        @if($confirmingCopy)
        <div class="notice" role="status">Salin <strong>{{ count($reviewedCopyStudentIds) }} santri yang dipilih</strong> ke <strong>{{ $selectedYear->name }}</strong>? Penempatan yang sudah ada tidak akan ditimpa.</div>
        <div class="flex flex-wrap gap-3"><button type="button" wire:click="copyStudents" wire:loading.attr="disabled" wire:target="copyStudents"><span wire:loading.remove wire:target="copyStudents">Ya, salin penempatan</span><span wire:loading wire:target="copyStudents">Menyalin…</span></button><button type="button" class="button-secondary" wire:click="$set('confirmingCopy', false)">Batal</button></div>
        @else
        <button type="button" class="button-secondary" wire:click="confirmCopy" wire:loading.attr="disabled" @disabled(!$sourceYearId || !count($copyStudentIds) || !$asrama->is_active)>Tinjau penyalinan</button>
        @endif
    </section>
    @endif
    @endif
    @if($canManageRoster)
    <section class="panel space-y-4">
        <h2>Tambah Santri ke Asrama</h2>
        <form wire:submit="save" class="space-y-4">
            <div class="asrama-student-picker" @click.outside="$wire.set('showDropdown', false)" @keydown.escape.window="$wire.set('showDropdown', false)">
                @if(count($studentIds))
                    <div class="panel-heading"><p class="caption" role="status">{{ count($studentIds) }} santri dipilih</p><button type="button" class="button-quiet" wire:click="clearSelection">Batalkan semua</button></div>
                    <div class="space-y-2 max-h-64 overflow-y-auto mb-4" aria-label="Santri dipilih">@foreach($selectedStudents as $selectedStudent)
                    <div class="asrama-selected-student" wire:key="selected-{{ $selectedStudent->id }}"><div><strong>{{ $selectedStudent->name }}</strong><small class="block muted">NISN {{ $selectedStudent->nisn ?: 'belum diisi' }}</small></div><button type="button" class="button-secondary" wire:click="selectStudent({{ $selectedStudent->id }})" aria-label="Batal memilih {{ $selectedStudent->name }}">Batal pilih</button></div>
                    @endforeach</div>
                @endif
                <label for="asrama-student-search">Pilih santri<input id="asrama-student-search" type="search" wire:model.live.debounce.300ms="candidateSearch" wire:focus="openCandidates" wire:click="openCandidates" placeholder="Cari nama/NISN, lalu centang satu atau beberapa santri…" autocomplete="off" aria-expanded="{{ $showDropdown ? 'true' : 'false' }}" aria-controls="asrama-student-options"></label>
                <p class="caption mt-2">Pilihan tetap tersimpan saat mencari nama lain atau berpindah halaman.</p>
                @if($showDropdown)
                    <div id="asrama-student-options" class="asrama-student-options" aria-label="Santri belum ditempatkan">
                        <label class="sr-only" for="asrama-student-options-search">Cari santri belum ditempatkan</label><input id="asrama-student-options-search" type="search" wire:model.live.debounce.300ms="candidateSearch" placeholder="Cari nama atau NISN" autocomplete="off">
                        @forelse($candidates ?? [] as $candidate)
                        <label class="asrama-student-option" wire:key="candidate-{{ $candidate->id }}"><span><strong>{{ $candidate->name }}</strong><small class="block muted">NISN {{ $candidate->nisn ?: 'belum diisi' }}</small></span><input type="checkbox" wire:click="selectStudent({{ $candidate->id }})" @checked(in_array($candidate->id, $studentIds, true)) aria-label="Pilih {{ $candidate->name }}" wire:loading.attr="disabled" wire:target="selectStudent"></label>
                        @empty<p class="caption p-4">Tidak ada santri tersedia. Santri harus aktif, belum ditempatkan pada tahun yang dipilih, dan sesuai kategori asrama.</p>@endforelse
                        @if($candidates && $candidates->hasPages())<div class="mt-3">{{ $candidates->links(data: ['scrollTo' => false]) }}</div>@endif
                    </div>
                @endif
            </div>
            <button type="submit" wire:loading.attr="disabled" @disabled(!count($studentIds) || !$asrama->is_active)><x-simus-icon name="plus"/><span wire:loading.remove wire:target="save">Tambah Santri{{ count($studentIds) ? ' ('.count($studentIds).')' : '' }}</span><span wire:loading wire:target="save">Menambahkan…</span></button>
        </form>
        <p class="caption">Hanya santri yang belum ditempatkan pada tahun yang dipilih yang dapat dipilih. Data santri baru dikelola dari menu <a wire:navigate class="text-link" href="{{ route('santri.index') }}">Santri binaan</a>.</p>
    </section>
    @endif
    <section class="panel"><div class="panel-heading"><h2>Asrama {{ $asrama->name }}</h2><span class="caption">{{ $students->total() }} santri sesuai pencarian</span></div><label>Cari santri di asrama<input type="search" wire:model.live.debounce.300ms="search" placeholder="Nama atau NISN"></label>
    @if($canManageRoster)
    <label class="flex gap-3 items-center mt-4" x-data><input type="checkbox" wire:click="toggleAllTransferStudents" @checked(count($transferEligibleIds) > 0 && count(array_diff($transferEligibleIds, array_map('strval', $transferStudentIds))) === 0) @disabled(count($transferEligibleIds) === 0) wire:loading.attr="disabled" wire:target="toggleAllTransferStudents,transferStudents" x-bind:indeterminate="{{ count(array_intersect($transferEligibleIds, array_map('strval', $transferStudentIds))) > 0 && count(array_diff($transferEligibleIds, array_map('strval', $transferStudentIds))) > 0 ? 'true' : 'false' }}">Pilih semua santri aktif sesuai pencarian ({{ count($transferEligibleIds) }}, semua halaman)</label>
    <p class="caption mt-2">Centang santri untuk dipindahkan. Pilihan tetap tersimpan saat mencari nama atau berpindah halaman.</p>
    @endif
    <div class="table-wrap mt-4"><table><caption class="sr-only">Daftar santri {{ $asrama->name }}</caption><thead><tr>@if($canManageRoster)<th scope="col">Pilih</th>@endif<th scope="col">No.</th><th>NISN</th><th>Nama santri</th><th>Kategori</th><th>Aksi</th></tr></thead><tbody>
    @forelse($students as $student)<tr wire:key="member-{{ $student->id }}">@if($canManageRoster)<td><input type="checkbox" wire:model.live="transferStudentIds" value="{{ $student->id }}" aria-label="Pilih {{ $student->name }} untuk dipindahkan" @disabled(!$student->is_active) wire:loading.attr="disabled" wire:target="transferStudents,toggleAllTransferStudents"></td>@endif<td>{{ $students->firstItem() + $loop->index }}</td><td>{{ $student->nisn ?: '—' }}</td><td>{{ $student->name }}</td><td>{{ $student->gender ? ucfirst($student->gender) : '—' }}</td><td><div class="flex flex-wrap gap-2"><a wire:navigate class="text-link" href="{{ route('santri.show', $student) }}">Lihat</a>@if($canManageRoster)<button class="button-secondary" wire:click="confirmRemove({{ $student->id }})">Keluarkan</button>@endif</div></td></tr>
    @empty<tr><td colspan="{{ $canManageRoster ? 6 : 5 }}" class="table-empty">Belum ada santri sesuai pencarian. Tambahkan santri menggunakan form di atas.</td></tr>@endforelse
    </tbody></table></div>
    {{ $students->links() }}
    @if($canManageRoster && count($transferStudentIds))
    <div class="space-y-4 mt-5">
        <div class="panel-heading"><h2>Pindahkan santri ke asrama lain</h2><button type="button" class="button-quiet" wire:click="clearTransferSelection">Batalkan pilihan</button></div>
        <p class="caption" role="status">{{ count($transferStudentIds) }} santri dipilih · {{ $selectedYear?->name ?? 'Data lama' }}</p>
        <label for="transfer-target-asrama">Asrama tujuan<select id="transfer-target-asrama" wire:model.live="targetAsramaId"><option value="">Pilih asrama tujuan</option>@foreach($targetAsramas as $target)<option value="{{ $target->id }}">{{ $target->name }}{{ $target->gender ? ' · '.ucfirst($target->gender) : '' }}</option>@endforeach</select></label>
        <button type="button" wire:click="confirmTransfer" wire:loading.attr="disabled" wire:target="confirmTransfer,transferStudents">Tinjau pemindahan</button>
    </div>
    @endif
    </section>
    <flux:modal name="asrama-student-transfer" wire:model="confirmingTransfer" wire:close="cancelTransfer" class="admin-editor santri-delete-dialog" :dismissible="false" :closable="false">
        <div class="santri-delete-body">
            <span class="santri-delete-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16m-4-4 4 4-4 4M20 17H4m4-4-4 4 4 4"/></svg></span>
            <h2>Pindahkan santri yang dipilih?</h2>
            <p class="santri-delete-description"><strong>{{ count($reviewedTransferStudentIds) }} santri</strong> akan dipindahkan pada <strong>{{ $selectedYear?->name ?? 'Data lama' }}</strong>.</p>
            <div class="santri-delete-person"><span class="caption">Asrama asal</span><strong>{{ $asrama->name }}</strong><span class="caption">Asrama tujuan</span><strong>{{ $transferTarget?->name }}</strong></div>
            <p class="santri-delete-hint">Riwayat penempatan, catatan, nilai, dan rapor lama tetap tersimpan. Rapor yang sudah dibuat tetap terkait asrama asal; koreksi rapor pada periode yang sama perlu ditangani admin.</p>
            @error('transferStudentIds')<p class="notice notice-error" role="alert">{{ $message }}</p>@enderror
            @error('targetAsramaId')<p class="notice notice-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="santri-delete-footer"><button type="button" class="button-secondary" wire:click="cancelTransfer" autofocus>Batal</button><button type="button" wire:click="transferStudents" wire:loading.attr="disabled" wire:target="transferStudents"><span wire:loading.remove wire:target="transferStudents">Ya, pindahkan santri</span><span wire:loading wire:target="transferStudents">Memindahkan…</span></button></div>
    </flux:modal>
    <flux:modal name="asrama-student-removal" wire:model="confirmingRemoval" wire:close="cancelRemove" class="admin-editor santri-delete-dialog" :dismissible="false" :closable="false">
        <div class="santri-delete-body">
            <span class="santri-delete-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M14 8l4 4-4 4M18 12H8M10 4H4v16h6"/></svg></span>
            <h2>Keluarkan santri dari asrama?</h2>
            <p class="santri-delete-description">Penempatan santri di asrama <strong>{{ $asrama->name }}</strong> pada {{ $selectedYear?->name ?? 'data lama' }} akan diakhiri.</p>
            <div class="santri-delete-person"><span class="caption">Santri yang akan dikeluarkan</span><strong>{{ $pendingRemoval?->name }}</strong><span class="caption">NISN {{ $pendingRemoval?->nisn ?: 'belum diisi' }}</span></div>
            <p class="santri-delete-hint">Identitas, catatan, nilai, dan rapor tetap tersimpan. Santri dapat ditempatkan kembali melalui Kelola Santri.</p>
        </div>
        <div class="santri-delete-footer"><button type="button" class="button-secondary" wire:click="cancelRemove" autofocus>Batal</button><button type="button" class="santri-delete-confirm" wire:click="remove" wire:loading.attr="disabled" wire:target="remove"><span wire:loading.remove wire:target="remove">Keluarkan dari asrama</span><span wire:loading wire:target="remove">Memproses…</span></button></div>
    </flux:modal>
</div>
