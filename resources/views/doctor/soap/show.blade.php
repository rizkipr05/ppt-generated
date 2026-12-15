<x-layouts.app title="Detail SOAP {{ $soapRecord->soap_code }}" subtitle="Ringkasan data klinis dan ekspor presentasi">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-status-badge :status="$soapRecord->status" />
        <div class="flex flex-wrap items-center gap-2">
            @if($soapRecord->isEditableByDoctor())
                <a href="{{ route('doctor.soap.edit', $soapRecord) }}" class="btn-secondary text-xs">Edit SOAP</a>
            @endif
            <a href="{{ route('doctor.soap.review', $soapRecord) }}" class="btn-secondary text-xs">Halaman Review AI</a>
            @if($soapRecord->latestPptExport)
                <a href="{{ route('files.ppt-exports.preview', $soapRecord->latestPptExport) }}" class="btn-secondary text-xs">
                    <i data-lucide="eye" class="w-4 h-4"></i> Preview PPTX
                </a>
                <a href="{{ route('files.ppt-exports.download', $soapRecord->latestPptExport) }}" class="btn-primary text-xs">
                    <i data-lucide="download" class="w-4 h-4"></i> Unduh PPTX
                </a>
                <form method="POST" action="{{ route('files.ppt-exports.destroy', $soapRecord->latestPptExport) }}"
                      data-confirm-title="Hapus File PPT?"
                      data-confirm-message="File presentasi {{ $soapRecord->latestPptExport->file_name }} akan dihapus permanen."
                      data-confirm-button="Ya, Hapus"
                      data-confirm-variant="danger">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn-danger-soft text-xs">
                        <i data-lucide="trash-2" class="w-4 h-4"></i> Hapus PPT
                    </button>
                </form>
            @endif
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <x-card title="Identitas Pasien">
            <dl class="space-y-2.5 text-sm">
                <div><dt class="text-xs text-slate-500">Nama Pasien</dt><dd class="font-semibold">{{ $soapRecord->patient?->full_name }}</dd></div>
                <div><dt class="text-xs text-slate-500">No. Rekam Medis</dt><dd class="font-mono text-[#2563EB]">{{ $soapRecord->patient?->medical_record_number }}</dd></div>
                <div><dt class="text-xs text-slate-500">Jenis Kelamin / Umur</dt><dd>{{ $soapRecord->patient?->gender_label }} • {{ $soapRecord->patient?->computed_age ?? '-' }} thn</dd></div>
                <div><dt class="text-xs text-slate-500">Agama / Pendidikan</dt><dd>{{ $soapRecord->patient?->religion ?: '-' }} • {{ $soapRecord->patient?->education_level ?: '-' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Pekerjaan</dt><dd>{{ $soapRecord->patient?->occupation ?: '-' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Alamat</dt><dd>{{ $soapRecord->patient?->address ?: '-' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Tanggal Periksa</dt><dd>{{ $soapRecord->exam_date?->translatedFormat('d F Y') }}</dd></div>
                <div><dt class="text-xs text-slate-500">Ruangan / Unit</dt><dd>{{ $soapRecord->department }}</dd></div>
            </dl>
        </x-card>

        <x-card title="Narasi Morning Report" class="lg:col-span-2">
            <div class="whitespace-pre-line text-sm text-slate-700 leading-relaxed bg-[#F8FAFC] p-4 rounded-[10px] border border-[#E2E8F0]">
                {{ $soapRecord->approved_narrative ?: ($soapRecord->ai_generated_narrative ?: 'Belum diproses oleh AI.') }}
            </div>
        </x-card>
    </div>

    <x-card title="Riwayat File PPTX">
        @if($soapRecord->pptExports->isEmpty())
            <p class="text-xs text-slate-500">Belum ada file PPTX yang dihasilkan.</p>
        @else
            <div class="divide-y divide-[#E2E8F0]">
                @foreach($soapRecord->pptExports as $export)
                    <div class="py-3 flex flex-wrap items-center justify-between gap-3 text-sm">
                        <div class="min-w-0">
                            <p class="font-semibold text-[#1E293B] truncate">{{ $export->file_name }}</p>
                            <p class="text-xs text-slate-500">
                                {{ $export->slide_count }} slide • {{ $export->template?->name ?? 'Template Standar' }} • {{ number_format($export->file_size / 1024, 1) }} KB • {{ $export->created_at?->format('d/m/Y H:i') }}
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                            <a href="{{ route('files.ppt-exports.preview', $export) }}" class="btn-secondary py-1.5 px-2.5 text-xs">
                                <i data-lucide="eye" class="w-3.5 h-3.5"></i> Preview
                            </a>
                            <a href="{{ route('files.ppt-exports.download', $export) }}" class="btn-primary py-1.5 px-2.5 text-xs">
                                <i data-lucide="download" class="w-3.5 h-3.5"></i> Unduh
                            </a>
                            <form method="POST" action="{{ route('files.ppt-exports.destroy', $export) }}"
                                  data-confirm-title="Hapus File PPT?"
                                  data-confirm-message="File presentasi {{ $export->file_name }} akan dihapus permanen."
                                  data-confirm-button="Ya, Hapus"
                                  data-confirm-variant="danger">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn-danger-soft py-1.5 px-2.5 text-xs">
                                    <i data-lucide="trash-2" class="w-3.5 h-3.5"></i> Hapus
                                </button>
                            </form>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-card>

    @if($soapRecord->attachments->isNotEmpty())
        <x-card title="Lampiran Dokumen & Gambar Klinis">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                @foreach($soapRecord->attachments as $att)
                    <div class="p-3 rounded-[10px] border border-[#E2E8F0] flex items-center justify-between gap-3 text-xs">
                        <div class="min-w-0">
                            <p class="font-semibold truncate">{{ $att->original_name }}</p>
                            <p class="text-slate-400">{{ $att->attachment_type }} • {{ number_format($att->file_size / 1024, 1) }} KB</p>
                        </div>
                        <a href="{{ route('files.attachments.download', $att) }}" class="btn-secondary py-1 px-2.5 text-xs shrink-0">Unduh</a>
                    </div>
                @endforeach
            </div>
        </x-card>
    @endif
</x-layouts.app>
