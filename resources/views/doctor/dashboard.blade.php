<x-layouts.app title="Dashboard Dokter" subtitle="Ringkasan SOAP dan Morning Report pribadi Anda">
    {{-- Greeting & Primary CTA --}}
    <div class="saas-card p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <p class="text-xs font-semibold text-[#2563EB] uppercase tracking-wide">{{ $doctor->department }} • {{ $doctor->specialization }}</p>
            <h2 class="mt-1 text-xl font-bold text-[#1E293B]">Selamat datang, {{ $doctor->full_name_with_title }}</h2>
            <p class="mt-1 text-sm text-slate-500">Kelola formulir SOAP, validasi narasi AI, dan siapkan presentasi Morning Report rumah sakit.</p>
        </div>
        <div class="flex flex-wrap gap-2.5 shrink-0">
            <a href="{{ route('doctor.soap.create', ['method' => 'notes']) }}" class="btn-secondary">
                <i data-lucide="clipboard-paste" class="w-4 h-4"></i> Tempel Catatan HP
            </a>
            <a href="{{ route('doctor.soap.create') }}" class="btn-primary">
                <i data-lucide="plus" class="w-4 h-4"></i> Buat SOAP Baru
            </a>
        </div>
    </div>

    {{-- Doctor Stats --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
        <x-stat-card label="Total SOAP Dibuat" :value="$stats['total_soaps']" icon="file-text" accent="blue" />
        <x-stat-card label="PPT Berhasil Dibuat" :value="$stats['total_ppts']" icon="presentation" accent="emerald" />
        <x-stat-card label="Dalam Proses" :value="$stats['in_process']" icon="loader" accent="indigo" />
        <x-stat-card label="Menunggu Review" :value="$stats['waiting_review']" icon="clock" accent="amber" />
        <x-stat-card label="SOAP Selesai" :value="$stats['completed']" icon="check-circle-2" accent="emerald" />
    </div>

    {{-- Recent SOAP Table --}}
    <x-card title="Riwayat SOAP Terbaru" subtitle="Catatan klinis yang Anda buat">
        <x-slot:actions>
            <a href="{{ route('doctor.soap.index') }}" class="btn-secondary py-1.5 px-3 text-xs">Lihat Semua</a>
        </x-slot:actions>

        @if($recentSoaps->isEmpty())
            <x-empty-state icon="clipboard-list" title="Belum ada SOAP dibuat" description="Mulai buat formulir SOAP pertama Anda secara manual atau dengan menempel catatan HP." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="text-xs uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                        <tr>
                            <th class="px-4 py-3">Kode SOAP</th>
                            <th class="px-4 py-3">Pasien & No. RM</th>
                            <th class="px-4 py-3">Tgl Pemeriksaan</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#E2E8F0]">
                        @foreach($recentSoaps as $soap)
                            <tr class="hover:bg-slate-50/70">
                                <td class="px-4 py-3 font-mono text-xs font-semibold text-[#2563EB]">{{ $soap->soap_code }}</td>
                                <td class="px-4 py-3">
                                    <p class="font-medium text-[#1E293B]">{{ $soap->patient?->full_name }}</p>
                                    <p class="text-xs text-slate-500">{{ $soap->patient?->medical_record_number }}</p>
                                </td>
                                <td class="px-4 py-3 text-slate-600">{{ $soap->exam_date?->format('d/m/Y') }}</td>
                                <td class="px-4 py-3"><x-status-badge :status="$soap->status" /></td>
                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1.5">
                                        @if($soap->isEditableByDoctor())
                                            <a href="{{ route('doctor.soap.edit', $soap) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Edit</a>
                                        @endif
                                        <a href="{{ route('doctor.soap.review', $soap) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Review AI</a>
                                        @if($soap->latestPptExport)
                                            <a href="{{ route('files.ppt-exports.preview', $soap->latestPptExport) }}" class="btn-secondary py-1.5 px-2.5 text-xs">
                                                <i data-lucide="eye" class="w-3.5 h-3.5"></i> Preview
                                            </a>
                                            <a href="{{ route('files.ppt-exports.download', $soap->latestPptExport) }}" class="btn-primary py-1.5 px-2.5 text-xs">
                                                <i data-lucide="download" class="w-3.5 h-3.5"></i> PPTX
                                            </a>
                                            <form method="POST" action="{{ route('files.ppt-exports.destroy', $soap->latestPptExport) }}"
                                                  data-confirm-title="Hapus File PPT?"
                                                  data-confirm-message="File presentasi {{ $soap->latestPptExport->file_name }} akan dihapus permanen."
                                                  data-confirm-button="Ya, Hapus"
                                                  data-confirm-variant="danger">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-danger-soft py-1.5 px-2.5 text-xs">
                                                    <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Hapus PPT
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>
</x-layouts.app>
