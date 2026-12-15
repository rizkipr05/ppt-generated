<x-layouts.app title="Riwayat SOAP Saya" subtitle="Daftar seluruh catatan SOAP dan Morning Report milik Anda">
    <x-card>
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 mb-5">
            <form method="GET" action="{{ route('doctor.soap.index') }}" class="flex flex-wrap items-center gap-2.5 flex-1">
                <input type="text" name="search" value="{{ $search }}" placeholder="Cari nama pasien, No. RM, kode..." class="saas-input max-w-xs">

                <select name="status" class="saas-input w-auto">
                    <option value="">Semua Status</option>
                    @foreach($statuses as $key => $label)
                        <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                    @endforeach
                </select>

                <input type="date" name="date_from" value="{{ $dateFrom }}" class="saas-input w-auto" title="Dari tanggal">
                <input type="date" name="date_to" value="{{ $dateTo }}" class="saas-input w-auto" title="Sampai tanggal">

                <button type="submit" class="btn-secondary">Filter</button>
                @if($search || $status || $dateFrom || $dateTo)
                    <a href="{{ route('doctor.soap.index') }}" class="text-xs text-slate-500 hover:text-slate-700 px-1">Reset</a>
                @endif
            </form>

            <a href="{{ route('doctor.soap.create') }}" class="btn-primary shrink-0">
                <i data-lucide="plus" class="w-4 h-4"></i> Buat SOAP Baru
            </a>
        </div>

        @if($soapRecords->isEmpty())
            <x-empty-state icon="clipboard-list" title="Tidak ada data SOAP" description="Belum ada catatan SOAP sesuai filter Anda." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="text-xs uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                        <tr>
                            <th class="px-4 py-3">No</th>
                            <th class="px-4 py-3">Nama Pasien</th>
                            <th class="px-4 py-3">No. Rekam Medis</th>
                            <th class="px-4 py-3">Tgl Pemeriksaan</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3">Tgl Dibuat</th>
                            <th class="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#E2E8F0]">
                        @foreach($soapRecords as $idx => $soap)
                            <tr class="hover:bg-slate-50/70">
                                <td class="px-4 py-3 text-slate-500">{{ $soapRecords->firstItem() + $idx }}</td>
                                <td class="px-4 py-3">
                                    <p class="font-semibold text-[#1E293B]">{{ $soap->patient?->full_name }}</p>
                                    <p class="text-xs text-slate-400 font-mono">{{ $soap->soap_code }}</p>
                                </td>
                                <td class="px-4 py-3 font-mono text-xs text-slate-700">{{ $soap->patient?->medical_record_number }}</td>
                                <td class="px-4 py-3 text-slate-600">{{ $soap->exam_date?->format('d/m/Y') }}</td>
                                <td class="px-4 py-3"><x-status-badge :status="$soap->status" /></td>
                                <td class="px-4 py-3 text-xs text-slate-500">{{ $soap->created_at->format('d/m/Y H:i') }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex flex-wrap items-center justify-end gap-1.5">
                                        <a href="{{ route('doctor.soap.show', $soap) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Detail</a>
                                        @if($soap->isEditableByDoctor())
                                            <a href="{{ route('doctor.soap.edit', $soap) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Edit</a>
                                        @endif
                                        <a href="{{ route('doctor.soap.review', $soap) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Hasil AI</a>
                                        @if($soap->latestPptExport)
                                            <a href="{{ route('files.ppt-exports.preview', $soap->latestPptExport) }}" class="btn-secondary py-1.5 px-2.5 text-xs">
                                                <i data-lucide="eye" class="w-3.5 h-3.5"></i> Preview
                                            </a>
                                            <a href="{{ route('files.ppt-exports.download', $soap->latestPptExport) }}" class="btn-primary py-1.5 px-2.5 text-xs">
                                                <i data-lucide="download" class="w-3.5 h-3.5"></i> PPT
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
                                        @if(in_array($soap->status, ['draft', 'failed'], true))
                                            <form method="POST" action="{{ route('doctor.soap.destroy', $soap) }}"
                                                  data-confirm-title="Hapus Draft SOAP?"
                                                  data-confirm-message="Draft SOAP {{ $soap->soap_code }} akan dihapus permanen."
                                                  data-confirm-button="Ya, Hapus"
                                                  data-confirm-variant="danger">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-icon-danger" title="Hapus">
                                                    <i data-lucide="trash-2" class="w-4 h-4"></i>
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
            <div class="mt-4">{{ $soapRecords->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
