<x-layouts.app title="Detail SOAP {{ $soapRecord->soap_code }}" subtitle="Audit data klinis, hasil AI, dan riwayat ekspor PPTX">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <x-status-badge :status="$soapRecord->status" />
            <span class="text-xs text-slate-500">Metode Input: <strong>{{ strtoupper($soapRecord->input_method) }}</strong></span>
        </div>
        <div class="flex items-center gap-2">
            @if($soapRecord->latestPptExport)
                <a href="{{ route('files.ppt-exports.preview', $soapRecord->latestPptExport) }}" class="btn-secondary text-xs">
                    <i data-lucide="eye" class="w-4 h-4"></i> Preview PPTX
                </a>
                <a href="{{ route('files.ppt-exports.download', $soapRecord->latestPptExport) }}" class="btn-primary text-xs">
                    <i data-lucide="download" class="w-4 h-4"></i> Unduh PPTX Terbaru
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
            <a href="{{ route('admin.soap-records.index') }}" class="btn-secondary text-xs">Kembali</a>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <x-card title="Identitas Pasien & Dokter">
            <dl class="space-y-2.5 text-sm">
                <div><dt class="text-xs text-slate-500">Pasien</dt><dd class="font-semibold">{{ $soapRecord->patient?->full_name }} ({{ $soapRecord->patient?->medical_record_number }})</dd></div>
                <div><dt class="text-xs text-slate-500">Jenis Kelamin / Umur</dt><dd>{{ $soapRecord->patient?->gender_label }} • {{ $soapRecord->patient?->computed_age ?? '-' }} thn</dd></div>
                <div><dt class="text-xs text-slate-500">Unit / Departemen</dt><dd>{{ $soapRecord->department }}</dd></div>
                <div><dt class="text-xs text-slate-500">Tanggal Pemeriksaan</dt><dd>{{ $soapRecord->exam_date?->translatedFormat('d F Y') }}</dd></div>
                <div><dt class="text-xs text-slate-500">Dokter Penanggung Jawab</dt><dd class="font-medium">{{ $soapRecord->doctor?->full_name_with_title }}</dd></div>
                <div><dt class="text-xs text-slate-500">Disetujui Pada</dt><dd>{{ $soapRecord->approved_at?->translatedFormat('d M Y H:i') ?? 'Belum disetujui' }}</dd></div>
            </dl>
        </x-card>

        <x-card title="Narasi Morning Report (AI / Approved)" class="lg:col-span-2">
            <div class="whitespace-pre-line text-sm text-slate-700 leading-relaxed bg-[#F8FAFC] p-4 rounded-[10px] border border-[#E2E8F0]">
                {{ $soapRecord->approved_narrative ?: ($soapRecord->ai_generated_narrative ?: 'Belum diproses oleh AI.') }}
            </div>
        </x-card>
    </div>

    @if($soapRecord->detail)
        <x-card title="Data Klinis Asli Dokter (Terpisah dari Hasil AI)">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-5 text-sm">
                <div class="space-y-2">
                    <h3 class="font-bold text-[#2563EB] text-xs uppercase">Subjective (S)</h3>
                    <p><strong>Keluhan Utama:</strong> {{ $soapRecord->detail->chief_complaint ?: '-' }}</p>
                    <p><strong>RPS:</strong> {{ $soapRecord->detail->history_of_present_illness ?: '-' }}</p>
                    <p><strong>RPD:</strong> {{ $soapRecord->detail->past_medical_history ?: '-' }}</p>
                    <p><strong>Alergi:</strong> {{ $soapRecord->detail->allergy_history ?: '-' }}</p>
                </div>
                <div class="space-y-2">
                    <h3 class="font-bold text-[#2563EB] text-xs uppercase">Objective (O)</h3>
                    <p><strong>Tanda Vital:</strong> {{ $soapRecord->detail->vitalSignsSummary() }}</p>
                    <p><strong>Pemeriksaan Fisik:</strong> {{ $soapRecord->detail->physical_examination ?: '-' }}</p>
                    <p><strong>Penunjang:</strong> {{ $soapRecord->detail->supporting_examination ?: '-' }}</p>
                </div>
                <div class="space-y-2">
                    <h3 class="font-bold text-[#2563EB] text-xs uppercase">Assessment (A)</h3>
                    <p><strong>Diagnosis:</strong> {{ $soapRecord->detail->diagnosis ?: '-' }}</p>
                    <p><strong>Diagnosis Banding:</strong> {{ $soapRecord->detail->differential_diagnosis ?: '-' }}</p>
                    <p><strong>Masalah Medis:</strong> {{ $soapRecord->detail->medical_problems ?: '-' }}</p>
                </div>
                <div class="space-y-2">
                    <h3 class="font-bold text-[#2563EB] text-xs uppercase">Planning (P)</h3>
                    <p><strong>Terapi:</strong> {{ $soapRecord->detail->therapy ?: '-' }}</p>
                    <p><strong>Pengobatan:</strong> {{ $soapRecord->detail->medication_plan ?: '-' }}</p>
                    <p><strong>Edukasi:</strong> {{ $soapRecord->detail->education ?: '-' }}</p>
                    <p><strong>Tindak Lanjut:</strong> {{ $soapRecord->detail->follow_up_plan ?: '-' }}</p>
                </div>
            </div>
        </x-card>
    @endif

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

    <x-card title="Riwayat Revisi & Audit Perubahan">
        @if($soapRecord->revisions->isEmpty())
            <p class="text-xs text-slate-500">Belum ada riwayat revisi.</p>
        @else
            <div class="divide-y divide-[#E2E8F0] text-sm">
                @foreach($soapRecord->revisions as $rev)
                    <div class="py-2.5 flex items-center justify-between gap-4">
                        <div>
                            <span class="font-semibold">v{{ $rev->version_number }} • {{ $rev->action }}</span>
                            <p class="text-xs text-slate-500">{{ $rev->notes }}</p>
                        </div>
                        <span class="text-xs text-slate-400">{{ $rev->user?->name ?? 'Sistem' }} • {{ $rev->created_at->format('d/m/Y H:i') }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </x-card>
</x-layouts.app>
