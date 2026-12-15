<x-layouts.app title="Riwayat SOAP Rumah Sakit" subtitle="Monitoring seluruh formulir SOAP dan hasil ekspor Morning Report">
    <x-card>
        <form method="GET" action="{{ route('admin.soap-records.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 mb-5">
            <input type="text" name="search" value="{{ $search }}" placeholder="Cari pasien, No. RM, kode..." class="saas-input lg:col-span-2">

            <select name="doctor_id" class="saas-input">
                <option value="">Semua Dokter</option>
                @foreach($doctors as $doc)
                    <option value="{{ $doc->id }}" @selected($doctorId == $doc->id)>{{ $doc->full_name_with_title }}</option>
                @endforeach
            </select>

            <select name="status" class="saas-input">
                <option value="">Semua Status</option>
                @foreach($statuses as $key => $label)
                    <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                @endforeach
            </select>

            <input type="date" name="date_from" value="{{ $dateFrom }}" class="saas-input" title="Dari tanggal">
            <div class="flex gap-2">
                <input type="date" name="date_to" value="{{ $dateTo }}" class="saas-input" title="Sampai tanggal">
                <button type="submit" class="btn-primary shrink-0">Filter</button>
            </div>
        </form>

        @if($soapRecords->isEmpty())
            <x-empty-state icon="file-text" title="Belum ada riwayat SOAP" description="Belum ada catatan SOAP yang cocok dengan filter pencarian." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="text-xs uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                        <tr>
                            <th class="px-4 py-3">No</th>
                            <th class="px-4 py-3">Pasien & No. RM</th>
                            <th class="px-4 py-3">Dokter</th>
                            <th class="px-4 py-3">Tgl Periksa</th>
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
                                    <p class="text-xs text-slate-500 font-mono">{{ $soap->patient?->medical_record_number }} • {{ $soap->soap_code }}</p>
                                </td>
                                <td class="px-4 py-3 text-slate-700">
                                    <p>{{ $soap->doctor?->full_name_with_title }}</p>
                                    <p class="text-xs text-slate-400">{{ $soap->department }}</p>
                                </td>
                                <td class="px-4 py-3 text-slate-600">{{ $soap->exam_date?->format('d/m/Y') }}</td>
                                <td class="px-4 py-3"><x-status-badge :status="$soap->status" /></td>
                                <td class="px-4 py-3 text-xs text-slate-500">{{ $soap->created_at->format('d/m/Y H:i') }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1.5">
                                        <a href="{{ route('admin.soap-records.show', $soap) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Detail</a>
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
                                        <form method="POST" action="{{ route('admin.soap-records.destroy', $soap) }}"
                                              data-confirm-title="Hapus Catatan SOAP?"
                                              data-confirm-message="Catatan SOAP {{ $soap->soap_code }} ({{ $soap->patient?->full_name }}) akan dihapus dari daftar."
                                              data-confirm-button="Ya, Hapus"
                                              data-confirm-variant="danger">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn-icon-danger" title="Hapus SOAP">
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
            <div class="mt-4">{{ $soapRecords->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
