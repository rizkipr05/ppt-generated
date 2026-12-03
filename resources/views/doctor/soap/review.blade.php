<x-layouts.app title="Review Hasil AI — {{ $soapRecord->soap_code }}" subtitle="Periksa, sunting, dan setujui narasi medis sebelum diekspor ke PowerPoint">
    <div x-data="{ previewOpen: false }" class="space-y-6">
        {{-- Status Header Bar --}}
        <div class="saas-card p-5 flex flex-wrap items-center justify-between gap-4">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2.5">
                    <x-status-badge :status="$soapRecord->status" />
                    <span class="font-mono text-xs font-semibold text-slate-600">{{ $soapRecord->soap_code }}</span>
                    <span class="text-xs text-slate-400">•</span>
                    <span class="text-xs text-slate-600">{{ $soapRecord->exam_date?->translatedFormat('d F Y') }}</span>
                </div>
                <p class="text-sm font-bold text-[#1E293B]">
                    {{ $soapRecord->patient?->full_name }}
                    <span class="font-normal text-slate-500">({{ $soapRecord->patient?->medical_record_number }} • {{ $soapRecord->patient?->gender_label }}, {{ $soapRecord->patient?->computed_age ?? '-' }} thn)</span>
                </p>
                <p class="text-xs text-slate-500">{{ $soapRecord->department }} • DPJP: {{ $soapRecord->doctor?->full_name_with_title }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if($soapRecord->isEditableByDoctor())
                    <a href="{{ route('doctor.soap.edit', $soapRecord) }}" class="btn-secondary text-xs">
                        <i data-lucide="pencil" class="w-3.5 h-3.5"></i> Edit Data Asli
                    </a>
                @endif

                <form method="POST" action="{{ route('doctor.soap.process-ai', $soapRecord) }}"
                      data-loading-title="{{ $soapRecord->ai_generated_narrative ? 'Sedang Regenerate Narasi AI...' : 'Sedang Menyusun Narasi AI...' }}"
                      data-loading-message="AI sedang membaca ulang fakta klinis dan menyusun narasi Morning Report untuk pasien {{ $soapRecord->patient?->full_name }}."
                      data-loading-steps="Membaca data klinis SOAP|Menyusun ulang narasi Morning Report dengan AI|Menyimpan versi narasi terbaru">
                    @csrf
                    <button type="submit" class="btn-secondary text-xs">
                        <i data-lucide="refresh-cw" class="w-3.5 h-3.5"></i>
                        {{ $soapRecord->ai_generated_narrative ? 'Regenerate Narasi AI' : 'Proses dengan AI' }}
                    </button>
                </form>

                <button type="button" @click="previewOpen = true" class="btn-secondary text-xs">
                    <i data-lucide="eye" class="w-3.5 h-3.5"></i> Preview Hasil Akhir
                </button>
            </div>
        </div>

        {{-- Error Banner if AI Failed --}}
        @if($soapRecord->status === 'failed')
            <x-alert type="error" :message="'Pemrosesan AI gagal: ' . ($soapRecord->failure_reason ?: 'Terjadi gangguan pada layanan AI.')">
                <form method="POST" action="{{ route('doctor.soap.process-ai', $soapRecord) }}" class="mt-2"
                      data-loading-title="Memproses Ulang Narasi AI..."
                      data-loading-message="AI sedang mencoba menyusun kembali narasi medis SOAP untuk pasien {{ $soapRecord->patient?->full_name }}."
                      data-loading-steps="Mengirim ulang data klinis|Menyusun narasi medis dengan AI|Menyiapkan halaman review">
                    @csrf
                    <button type="submit" class="btn-primary py-1.5 px-3 text-xs">
                        <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i> Coba Proses Ulang AI
                    </button>
                </form>
            </x-alert>
        @endif

        {{-- Missing Clinical Information Warning --}}
        @if(!empty($soapRecord->detail?->missing_info_notes))
            <x-alert type="warning" message="Catatan AI: Beberapa kolom klinis masih kosong atau perlu konfirmasi dokter:">
                <div class="mt-2 flex flex-wrap gap-1.5">
                    @foreach($soapRecord->detail->missing_info_notes as $missingItem)
                        <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 text-xs font-medium">{{ $missingItem }}</span>
                    @endforeach
                </div>
            </x-alert>
        @endif

        {{-- Side-by-side: Data Asli Dokter vs Hasil Narasi AI --}}
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
            {{-- Left Column: Original Clinician Data (Immutable reference here) --}}
            <div class="lg:col-span-5 space-y-4">
                <x-card title="Data Klinis Asli Dokter" subtitle="Fakta asli tidak dimodifikasi oleh AI">
                    @php $d = $soapRecord->detail; @endphp
                    <div class="space-y-4 text-xs leading-relaxed">
                        <div class="p-3 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0]">
                            <p class="font-bold text-[#2563EB] uppercase mb-1">Subjective (S)</p>
                            <p><strong>Keluhan Utama:</strong> {{ $d?->chief_complaint ?: '-' }}</p>
                            @if($d?->complaint_onset || $d?->complaint_chronology || $d?->aggravating_factors || $d?->relieving_factors || $d?->associated_symptoms)
                                <div class="my-1.5 pl-2.5 border-l-2 border-blue-200 space-y-0.5 text-[11px] text-slate-600">
                                    @if($d?->complaint_onset)<p><strong>Onset:</strong> {{ $d->complaint_onset }}</p>@endif
                                    @if($d?->complaint_location)<p><strong>Lokasi:</strong> {{ $d->complaint_location }}</p>@endif
                                    @if($d?->complaint_quality)<p><strong>Kualitas:</strong> {{ $d->complaint_quality }}</p>@endif
                                    @if($d?->complaint_quantity)<p><strong>Kuantitas:</strong> {{ $d->complaint_quantity }}</p>@endif
                                    @if($d?->complaint_chronology)<p><strong>Kronologi:</strong> {{ $d->complaint_chronology }}</p>@endif
                                    @if($d?->relieving_factors)<p><strong>Faktor (-):</strong> {{ $d->relieving_factors }}</p>@endif
                                    @if($d?->aggravating_factors)<p><strong>Faktor (+):</strong> {{ $d->aggravating_factors }}</p>@endif
                                    @if($d?->associated_symptoms)<p><strong>Gejala Lainnya:</strong> {{ $d->associated_symptoms }}</p>@endif
                                </div>
                            @endif
                            <p class="whitespace-pre-line"><strong>RPS:</strong> {{ $d?->history_of_present_illness ?: '-' }}</p>
                            <p><strong>RPD:</strong> {{ $d?->past_medical_history ?: '-' }}</p>
                            @if($d?->hospitalization_history)
                                <p><strong>Riwayat RMS/MRS:</strong> {{ $d->hospitalization_history }}</p>
                            @endif
                            @if($d?->family_history)
                                <p><strong>RPK:</strong> {{ $d->family_history }}</p>
                            @endif
                            <p><strong>Obat:</strong> {{ $d?->medication_history ?: '-' }}</p>
                            <p><strong>Alergi:</strong> {{ $d?->allergy_history ?: '-' }}</p>
                            @if($d?->social_history)
                                <p><strong>Sosial:</strong> {{ $d->social_history }}</p>
                            @endif
                        </div>

                        <div class="p-3 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0]">
                            <p class="font-bold text-[#2563EB] uppercase mb-1">Objective (O)</p>
                            <p><strong>Vital Sign:</strong> {{ $d?->vitalSignsSummary() }}</p>
                            <p class="mt-1"><strong>Pemeriksaan Fisik:</strong> {{ $d?->physical_examination ?: '-' }}</p>
                            <p class="mt-1"><strong>Penunjang:</strong> {{ $d?->supporting_examination ?: '-' }}</p>
                        </div>

                        <div class="p-3 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0]">
                            <p class="font-bold text-[#2563EB] uppercase mb-1">Assessment (A)</p>
                            <p><strong>Diagnosis:</strong> {{ $d?->diagnosis ?: '-' }}</p>
                            <p><strong>Diagnosis Banding:</strong> {{ $d?->differential_diagnosis ?: '-' }}</p>
                            <p><strong>Masalah Medis:</strong> {{ $d?->medical_problems ?: '-' }}</p>
                        </div>

                        <div class="p-3 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0]">
                            <p class="font-bold text-[#2563EB] uppercase mb-1">Planning (P)</p>
                            <p><strong>Rencana Pemeriksaan:</strong> {{ $d?->diagnostic_plan ?: '-' }}</p>
                            <p><strong>Terapi:</strong> {{ $d?->therapy ?: '-' }}</p>
                            <p><strong>Pengobatan:</strong> {{ $d?->medication_plan ?: '-' }}</p>
                            <p><strong>Edukasi:</strong> {{ $d?->education ?: '-' }}</p>
                            <p><strong>Tindak Lanjut:</strong> {{ $d?->follow_up_plan ?: '-' }}</p>
                        </div>
                    </div>
                </x-card>
            </div>

            {{-- Right Column: Editable AI Structured Output & Narrative --}}
            <div class="lg:col-span-7 space-y-6">
                <x-card title="Hasil Penyusunan AI & Narasi Morning Report" subtitle="Sunting narasi sebelum disetujui (Approve)">
                    <form method="POST" action="{{ route('doctor.soap.review.save-draft', $soapRecord) }}" id="reviewForm" class="space-y-4">
                        @csrf

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="saas-label">Subjective (Terstruktur AI)</label>
                                <textarea name="ai_subjective" rows="4" class="saas-input text-xs">{{ old('ai_subjective', $d?->ai_subjective) }}</textarea>
                            </div>
                            <div>
                                <label class="saas-label">Objective (Terstruktur AI)</label>
                                <textarea name="ai_objective" rows="4" class="saas-input text-xs">{{ old('ai_objective', $d?->ai_objective) }}</textarea>
                            </div>
                            <div>
                                <label class="saas-label">Assessment (Terstruktur AI)</label>
                                <textarea name="ai_assessment" rows="3" class="saas-input text-xs">{{ old('ai_assessment', $d?->ai_assessment) }}</textarea>
                            </div>
                            <div>
                                <label class="saas-label">Planning (Terstruktur AI)</label>
                                <textarea name="ai_planning" rows="3" class="saas-input text-xs">{{ old('ai_planning', $d?->ai_planning) }}</textarea>
                            </div>
                        </div>

                        <div>
                            <label class="saas-label">Narasi Medis Morning Report *</label>
                            <textarea name="ai_generated_narrative" rows="10" required class="saas-input text-sm leading-relaxed">{{ old('ai_generated_narrative', $soapRecord->approved_narrative ?: $soapRecord->ai_generated_narrative) }}</textarea>
                        </div>

                        <div>
                            <label class="saas-label">Catatan Revisi (Opsional)</label>
                            <input type="text" name="notes" class="saas-input text-xs" placeholder="Mis. Penyesuaian kalimat anamnesis dan terapi...">
                        </div>

                        <div class="pt-3 border-t border-[#E2E8F0] flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap gap-2">
                                <button type="submit" class="btn-secondary text-xs">
                                    <i data-lucide="save" class="w-4 h-4"></i> Simpan sebagai Draft
                                </button>
                                <button type="submit" formaction="{{ route('doctor.soap.review.approve', $soapRecord) }}" class="btn-primary text-xs">
                                    <i data-lucide="check-circle-2" class="w-4 h-4"></i> Setujui Hasil (Approve)
                                </button>
                            </div>

                            @if($soapRecord->status !== 'ppt_generated')
                                <button type="submit"
                                        formaction="{{ route('doctor.soap.review.cancel', $soapRecord) }}"
                                        formnovalidate
                                        data-confirm-title="Batalkan Proses AI?"
                                        data-confirm-message="Status SOAP akan dikembalikan ke Draft sehingga Anda dapat mengedit ulang data klinis."
                                        data-confirm-button="Ya, Kembalikan ke Draft"
                                        data-confirm-variant="danger"
                                        class="btn-danger-soft text-xs">
                                    Batalkan Proses
                                </button>
                            @endif
                        </div>
                    </form>
                </x-card>

                {{-- PowerPoint Export Card --}}
                <x-card title="Generate & Unduh PowerPoint (.pptx)" subtitle="Pilih Template 1 (15 Slide Lengkap) atau Template 2 (12 Slide Standar) di bawah ini">
                    @php
                        $chosenReviewTplId = $soapRecord->preferred_ppt_template_id ?? $templates->firstWhere('is_active', true)?->id ?? $templates->first()?->id;
                    @endphp
                    @if(in_array($soapRecord->status, ['approved', 'ppt_generated'], true))
                        <form method="POST" action="{{ route('doctor.soap.generate-ppt', $soapRecord) }}" class="space-y-4"
                              data-loading-title="Sedang Membuat Presentasi PPTX..."
                              data-loading-message="Sistem sedang mengisi template Morning Report dengan narasi medis yang sudah disetujui."
                              data-loading-steps="Menyiapkan template PPTX rumah sakit|Mengisi data SOAP dan narasi medis|Menyimpan file PowerPoint (.pptx)">
                            @csrf
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                @foreach($templates as $tpl)
                                    <label class="relative flex items-start gap-3 p-3.5 rounded-[10px] border cursor-pointer transition-colors hover:border-[#2563EB] {{ (int) $chosenReviewTplId === (int) $tpl->id ? 'border-[#2563EB] bg-blue-50/40' : 'border-[#E2E8F0] bg-white' }}">
                                        <input type="radio" name="ppt_template_id" value="{{ $tpl->id }}" @checked((int) $chosenReviewTplId === (int) $tpl->id) class="mt-1 text-[#2563EB] focus:ring-[#2563EB]">
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="text-xs font-bold text-[#1E293B]">{{ $tpl->name }}</span>
                                                <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 text-[10px] font-semibold">{{ $tpl->slide_count }} slide</span>
                                            </div>
                                            <p class="text-[11px] text-slate-500 mt-1 leading-snug">{{ $tpl->description }}</p>
                                            <a href="{{ route('files.ppt-templates.preview', $tpl) }}" target="_blank"
                                               class="inline-flex items-center gap-1 text-[11px] font-semibold text-[#2563EB] hover:underline mt-1.5">
                                                <i data-lucide="eye" class="w-3 h-3"></i> Preview contoh slide
                                            </a>
                                        </div>
                                    </label>
                                @endforeach
                            </div>

                            <div class="flex justify-end">
                                <button type="submit" class="btn-primary">
                                    <i data-lucide="presentation" class="w-4 h-4"></i> Generate Presentasi PPTX
                                </button>
                            </div>
                        </form>
                    @else
                        <div class="space-y-3">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 opacity-80">
                                @foreach($templates as $tpl)
                                    <div class="p-3.5 rounded-[10px] border {{ (int) $chosenReviewTplId === (int) $tpl->id ? 'border-[#2563EB] bg-blue-50/30' : 'border-[#E2E8F0] bg-[#F8FAFC]' }}">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="text-xs font-bold text-[#1E293B]">{{ $tpl->name }}</span>
                                            <span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 text-[10px] font-semibold">{{ $tpl->slide_count }} slide</span>
                                            @if((int) $chosenReviewTplId === (int) $tpl->id)
                                                <span class="text-[10px] font-semibold text-[#2563EB]">(Dipilih)</span>
                                            @endif
                                        </div>
                                        <p class="text-[11px] text-slate-500 mt-1 leading-snug">{{ $tpl->description }}</p>
                                        <a href="{{ route('files.ppt-templates.preview', $tpl) }}" target="_blank"
                                           class="inline-flex items-center gap-1 text-[11px] font-semibold text-[#2563EB] hover:underline mt-1.5">
                                            <i data-lucide="eye" class="w-3 h-3"></i> Preview contoh slide
                                        </a>
                                    </div>
                                @endforeach
                            </div>
                            <x-alert type="info" message="Klik 'Setujui Hasil (Approve)' di atas terlebih dahulu untuk mengaktifkan tombol Generate Presentasi PPTX." />
                        </div>
                    @endif

                    @if($soapRecord->pptExports->isNotEmpty())
                        <div class="mt-4 pt-4 border-t border-[#E2E8F0] space-y-2">
                            <p class="text-xs font-bold text-slate-700">Riwayat File PPTX Dihasilkan:</p>
                            @foreach($soapRecord->pptExports as $export)
                                <div class="p-3 rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC] flex items-center justify-between gap-3 text-xs">
                                    <div class="min-w-0">
                                        <p class="font-semibold text-[#1E293B] truncate">{{ $export->file_name }}</p>
                                        <p class="text-slate-500">
                                            {{ $export->slide_count }} slide • {{ number_format($export->file_size / 1024, 1) }} KB •
                                            Template: {{ $export->template?->name ?? 'Default' }} •
                                            Diunduh {{ $export->download_count }}x
                                        </p>
                                    </div>
                                    <div class="flex items-center gap-1.5 shrink-0">
                                        <a href="{{ route('files.ppt-exports.preview', $export) }}" class="btn-secondary py-1.5 px-3 text-xs">
                                            <i data-lucide="eye" class="w-3.5 h-3.5"></i> Preview Slide
                                        </a>
                                        <a href="{{ route('files.ppt-exports.download', $export) }}" class="btn-primary py-1.5 px-3 text-xs">
                                            <i data-lucide="download" class="w-3.5 h-3.5"></i> Unduh .pptx
                                        </a>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-card>

                {{-- Revision Audit History --}}
                <x-card title="Riwayat Perubahan (Audit Trail)">
                    <div class="divide-y divide-[#E2E8F0] text-xs">
                        @foreach($soapRecord->revisions as $rev)
                            <div class="py-2 flex items-center justify-between gap-3">
                                <div>
                                    <span class="font-semibold text-[#1E293B]">v{{ $rev->version_number }} — {{ $rev->action }}</span>
                                    <p class="text-slate-500">{{ $rev->notes }}</p>
                                </div>
                                <span class="text-slate-400 whitespace-nowrap">{{ $rev->created_at->format('d/m/Y H:i') }}</span>
                            </div>
                        @endforeach
                    </div>
                </x-card>
            </div>
        </div>

        {{-- Preview Modal --}}
        <div x-show="previewOpen" x-cloak
             @keydown.escape.window="previewOpen = false"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-150"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             class="fixed inset-0 z-50 flex items-center justify-center saas-modal-backdrop p-4"
             role="dialog"
             aria-modal="true">
            <div x-show="previewOpen"
                 @click.away="previewOpen = false"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 scale-95 translate-y-2"
                 x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                 x-transition:leave="transition ease-in duration-150"
                 x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                 x-transition:leave-end="opacity-0 scale-95 translate-y-2"
                 class="saas-modal-panel w-full max-w-3xl max-h-[85vh] flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-[#E2E8F0] flex items-center justify-between gap-3">
                    <div class="flex items-center gap-3 min-w-0">
                        <span class="w-9 h-9 rounded-[10px] bg-blue-50 border border-blue-200 text-[#2563EB] flex items-center justify-center shrink-0">
                            <i data-lucide="file-text" class="w-4 h-4"></i>
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-base font-bold text-[#1E293B] truncate">Preview Hasil Akhir Morning Report</h3>
                            <p class="text-xs text-slate-500 truncate">Ringkasan narasi medis siap ekspor</p>
                        </div>
                    </div>
                    <button type="button" @click="previewOpen = false"
                            class="p-1.5 rounded-[8px] text-slate-400 hover:text-slate-600 hover:bg-slate-100 cursor-pointer transition-colors"
                            aria-label="Tutup dialog">
                        <i data-lucide="x" class="w-4 h-4"></i>
                    </button>
                </div>
                <div class="p-6 overflow-y-auto space-y-4 text-sm">
                    <div class="p-4 rounded-[12px] bg-blue-50/60 border border-blue-200">
                        <p class="text-xs font-bold text-[#2563EB] uppercase tracking-wide">Identitas Kasus</p>
                        <p class="font-semibold text-[#1E293B] mt-1">{{ $soapRecord->patient?->full_name }} ({{ $soapRecord->patient?->medical_record_number }})</p>
                        <p class="text-xs text-slate-600 mt-0.5">{{ $soapRecord->department }} • {{ $soapRecord->exam_date?->translatedFormat('d F Y') }} • {{ $soapRecord->doctor?->full_name_with_title }}</p>
                    </div>
                    <div class="whitespace-pre-line text-slate-700 leading-relaxed bg-[#F8FAFC] p-4 rounded-[12px] border border-[#E2E8F0]">
                        {{ $soapRecord->approved_narrative ?: ($soapRecord->ai_generated_narrative ?: 'Belum ada narasi AI.') }}
                    </div>
                </div>
                <div class="bg-[#F8FAFC] px-6 py-3.5 border-t border-[#E2E8F0] rounded-b-[16px] flex justify-end">
                    <button type="button" @click="previewOpen = false" class="btn-secondary text-xs sm:text-sm">Tutup Preview</button>
                </div>
            </div>
        </div>
    </div>
</x-layouts.app>
