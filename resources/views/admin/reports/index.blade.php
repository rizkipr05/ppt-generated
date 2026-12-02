<x-layouts.app title="Laporan & Analitik" subtitle="Rekapitulasi produktivitas SOAP, AI, dan ekspor Morning Report">
    <x-card>
        <form method="GET" action="{{ route('admin.reports.index') }}" class="flex flex-wrap items-end justify-between gap-4">
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <label class="saas-label">Dari Tanggal</label>
                    <input type="date" name="date_from" value="{{ $dateFrom }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Sampai Tanggal</label>
                    <input type="date" name="date_to" value="{{ $dateTo }}" class="saas-input">
                </div>
                <button type="submit" class="btn-primary">Terapkan Periode</button>
            </div>

            <a href="{{ route('admin.reports.export-csv', ['date_from' => $dateFrom, 'date_to' => $dateTo]) }}" class="btn-secondary">
                <i data-lucide="download" class="w-4 h-4"></i> Ekspor CSV
            </a>
        </form>
    </x-card>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <x-stat-card label="Total SOAP Periode Ini" :value="$summary['total_soap']" icon="file-text" accent="blue" />
        <x-stat-card label="Disetujui / PPTX" :value="$summary['approved_or_ppt']" icon="check-circle-2" accent="emerald" />
        <x-stat-card label="Total PPTX Dihasilkan" :value="$summary['total_ppt']" icon="presentation" accent="indigo" />
        <x-stat-card label="Pemrosesan AI (Sukses / Fallback)" :value="$summary['ai_success'] . ' / ' . $summary['ai_fallback']" icon="cpu" accent="amber" />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <x-card title="Distribusi SOAP per Departemen">
            @if($byDepartment->isEmpty())
                <x-empty-state icon="building-2" title="Belum ada data pada periode ini" description="Ubah rentang tanggal untuk melihat distribusi departemen." />
            @else
                <table class="w-full text-sm text-left">
                    <thead class="text-xs uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                        <tr>
                            <th class="px-4 py-2.5">Departemen / Unit</th>
                            <th class="px-4 py-2.5 text-right">Jumlah SOAP</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#E2E8F0]">
                        @foreach($byDepartment as $row)
                            <tr>
                                <td class="px-4 py-2.5 font-medium">{{ $row->department }}</td>
                                <td class="px-4 py-2.5 text-right font-bold text-[#2563EB]">{{ $row->total }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </x-card>

        <x-card title="Produktivitas Dokter">
            <table class="w-full text-sm text-left">
                <thead class="text-xs uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                    <tr>
                        <th class="px-4 py-2.5">Dokter</th>
                        <th class="px-4 py-2.5">Departemen</th>
                        <th class="px-4 py-2.5 text-right">SOAP</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#E2E8F0]">
                    @foreach($doctorStats as $doc)
                        <tr>
                            <td class="px-4 py-2.5 font-medium">{{ $doc->full_name_with_title }}</td>
                            <td class="px-4 py-2.5 text-slate-500">{{ $doc->department }}</td>
                            <td class="px-4 py-2.5 text-right font-bold text-[#2563EB]">{{ $doc->period_soap_count }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-card>
    </div>
</x-layouts.app>
