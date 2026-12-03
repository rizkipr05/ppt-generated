<x-layouts.app title="Detail Pasien" subtitle="{{ $patient->medical_record_number }} — {{ $patient->full_name }}">
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <x-card title="Identitas Pasien">
            <dl class="space-y-3 text-sm">
                <div><dt class="text-xs text-slate-500">No. Rekam Medis</dt><dd class="font-mono font-semibold text-[#2563EB]">{{ $patient->medical_record_number }}</dd></div>
                <div><dt class="text-xs text-slate-500">Nama Pasien</dt><dd class="font-semibold">{{ $patient->full_name }}</dd></div>
                <div><dt class="text-xs text-slate-500">Jenis Kelamin / Umur</dt><dd>{{ $patient->gender_label }} • {{ $patient->computed_age !== null ? $patient->computed_age . ' tahun' : '-' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Golongan Darah</dt><dd>{{ $patient->blood_type ?: '-' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Catatan Alergi</dt><dd>{{ $patient->allergies_note ?: 'Tidak ada catatan' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Agama / Pendidikan</dt><dd>{{ $patient->religion ?: '-' }} • {{ $patient->education_level ?: '-' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Pekerjaan</dt><dd>{{ $patient->occupation ?: '-' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Alamat</dt><dd>{{ $patient->address ?: '-' }}</dd></div>
            </dl>
            <div class="mt-5 pt-4 border-t border-[#E2E8F0] flex gap-2">
                <a href="{{ route('admin.patients.edit', $patient) }}" class="btn-secondary text-xs">Edit Pasien</a>
                <a href="{{ route('admin.patients.index') }}" class="btn-secondary text-xs">Kembali</a>
            </div>
        </x-card>

        <x-card title="Riwayat SOAP Pasien" class="lg:col-span-2">
            @if($patient->soapRecords->isEmpty())
                <x-empty-state icon="file-text" title="Belum ada catatan SOAP" description="Pasien ini belum memiliki riwayat formulir SOAP." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-xs uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                            <tr>
                                <th class="px-3 py-2.5">Kode</th>
                                <th class="px-3 py-2.5">Tanggal</th>
                                <th class="px-3 py-2.5">Dokter</th>
                                <th class="px-3 py-2.5">Status</th>
                                <th class="px-3 py-2.5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#E2E8F0]">
                            @foreach($patient->soapRecords as $soap)
                                <tr>
                                    <td class="px-3 py-2.5 font-mono text-xs font-semibold">{{ $soap->soap_code }}</td>
                                    <td class="px-3 py-2.5 text-slate-600">{{ $soap->exam_date?->format('d/m/Y') }}</td>
                                    <td class="px-3 py-2.5">{{ $soap->doctor?->full_name_with_title }}</td>
                                    <td class="px-3 py-2.5"><x-status-badge :status="$soap->status" /></td>
                                    <td class="px-3 py-2.5 text-right">
                                        <a href="{{ route('admin.soap-records.show', $soap) }}" class="btn-secondary py-1 px-2.5 text-xs">Detail</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    </div>
</x-layouts.app>
