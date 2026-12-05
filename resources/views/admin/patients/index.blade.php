<x-layouts.app title="Data Pasien" subtitle="Master data pasien rumah sakit">
    <x-card>
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 mb-5">
            <form method="GET" action="{{ route('admin.patients.index') }}" class="flex flex-wrap items-center gap-2.5 flex-1">
                <input type="text" name="search" value="{{ $search }}" placeholder="Cari nama pasien atau No. RM..." class="saas-input max-w-xs">
                <select name="gender" class="saas-input w-auto">
                    <option value="">Semua Jenis Kelamin</option>
                    <option value="L" @selected($gender === 'L')>Laki-laki</option>
                    <option value="P" @selected($gender === 'P')>Perempuan</option>
                </select>
                <button type="submit" class="btn-secondary">
                    <i data-lucide="search" class="w-4 h-4"></i> Filter
                </button>
            </form>

            <a href="{{ route('admin.patients.create') }}" class="btn-primary shrink-0">
                <i data-lucide="plus" class="w-4 h-4"></i> Tambah Pasien
            </a>
        </div>

        @if($patients->isEmpty())
            <x-empty-state icon="heart-pulse" title="Data pasien belum tersedia" description="Tambahkan data pasien baru atau buat melalui formulir SOAP." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="text-xs uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                        <tr>
                            <th class="px-4 py-3">No. Rekam Medis</th>
                            <th class="px-4 py-3">Nama Pasien</th>
                            <th class="px-4 py-3">Jenis Kelamin & Umur</th>
                            <th class="px-4 py-3">Gol. Darah</th>
                            <th class="px-4 py-3">Jumlah SOAP</th>
                            <th class="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#E2E8F0]">
                        @foreach($patients as $patient)
                            <tr class="hover:bg-slate-50/70">
                                <td class="px-4 py-3 font-mono text-xs font-semibold text-[#2563EB]">{{ $patient->medical_record_number }}</td>
                                <td class="px-4 py-3 font-medium text-[#1E293B]">{{ $patient->full_name }}</td>
                                <td class="px-4 py-3 text-slate-600">
                                    {{ $patient->gender_label }} • {{ $patient->computed_age !== null ? $patient->computed_age . ' thn' : '-' }}
                                </td>
                                <td class="px-4 py-3 text-slate-600">{{ $patient->blood_type ?: '-' }}</td>
                                <td class="px-4 py-3 font-semibold text-slate-700">{{ $patient->soap_records_count }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1.5">
                                        <a href="{{ route('admin.patients.show', $patient) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Detail</a>
                                        <a href="{{ route('admin.patients.edit', $patient) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Edit</a>
                                        <form method="POST" action="{{ route('admin.patients.destroy', $patient) }}"
                                              data-confirm-title="Hapus Data Pasien?"
                                              data-confirm-message="{{ $patient->soap_records_count > 0 ? "Data pasien {$patient->full_name} beserta {$patient->soap_records_count} catatan SOAP terkait akan ikut dihapus." : "Data pasien {$patient->full_name} akan dihapus dari daftar." }}"
                                              data-confirm-button="Ya, Hapus"
                                              data-confirm-variant="danger">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn-icon-danger" title="Hapus">
                                                <i data-lucide="trash-2" class="w-4 h-4"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $patients->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
