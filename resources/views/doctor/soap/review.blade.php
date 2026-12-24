@php
    $d = $soapRecord->detail;
    $chosenReviewTplId = $soapRecord->preferred_ppt_template_id ?? $templates->firstWhere('is_active', true)?->id ?? $templates->first()?->id;
    $latestExport = $soapRecord->pptExports->first();
    $isApprovedOrDone = in_array($soapRecord->status, ['approved', 'ppt_generated'], true);
@endphp

<x-layouts.app title="Review SOAP — {{ $soapRecord->soap_code }}" subtitle="Cek narasi hasil AI, setujui, dan unduh file PowerPoint">
    <div x-data="{ previewOpen: false, showSoapParts: false, origTab: 's' }" class="space-y-4">

        {{-- 1. Header Pasien + Indikator 3 Langkah Sederhana --}}
        <div class="saas-card p-4 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <div class="space-y-1 min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <x-status-badge :status="$soapRecord->status" />
                    <span class="text-sm font-bold text-[#1E293B] truncate">{{ $soapRecord->patient?->full_name }}</span>
                    <span class="text-xs text-slate-500">({{ $soapRecord->patient?->medical_record_number }} • {{ $soapRecord->patient?->gender_label }}, {{ $soapRecord->patient?->computed_age ?? '-' }} thn)</span>
                </div>
                <p class="text-xs text-slate-500">
                    {{ $soapRecord->department }} • {{ $soapRecord->exam_date?->translatedFormat('d M Y') }} • DPJP: {{ $soapRecord->doctor?->full_name_with_title }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                @if($soapRecord->isEditableByDoctor())
                    <a href="{{ route('doctor.soap.edit', $soapRecord) }}" class="btn-secondary text-xs py-1.5 px-3">
                        <i data-lucide="pencil" class="w-3.5 h-3.5"></i> Edit Input
                    </a>
                @endif

                <form method="POST" action="{{ route('doctor.soap.process-ai', $soapRecord) }}"
                      data-loading-title="Menyusun Ulang Narasi AI..."
                      data-loading-message="AI sedang menyusun ulang narasi Morning Report."
                      data-loading-steps="Membaca data SOAP|Menyusun ulang narasi AI|Menyimpan hasil">
                    @csrf
                    <button type="submit" class="btn-secondary text-xs py-1.5 px-3">
                        <i data-lucide="refresh-cw" class="w-3.5 h-3.5"></i> Susun Ulang AI
                    </button>
                </form>

                <button type="button" @click="previewOpen = true" class="btn-secondary text-xs py-1.5 px-3">
                    <i data-lucide="eye" class="w-3.5 h-3.5"></i> Baca Layar Penuh
                </button>
            </div>
        </div>

        {{-- 2. Jika PPTX Sudah Jadi: Banner Hijau Menonjol di Paling Atas --}}
        @if($latestExport)
            <div class="p-4 rounded-[12px] bg-emerald-50/90 border border-emerald-200 flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-3 min-w-0">
                    <span class="w-9 h-9 rounded-[10px] bg-emerald-600 text-white flex items-center justify-center shrink-0">
                        <i data-lucide="check-circle-2" class="w-5 h-5"></i>
                    </span>
                    <div class="min-w-0">
                        <p class="text-sm font-bold text-emerald-950 truncate">Presentasi Siap Diunduh: {{ $latestExport->file_name }}</p>
                        <p class="text-xs text-emerald-700">{{ $latestExport->slide_count }} slide • {{ $latestExport->template?->name ?? 'Template Standar' }} • {{ number_format($latestExport->file_size / 1024, 1) }} KB</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <a href="{{ route('files.ppt-exports.preview', $latestExport) }}" class="btn-secondary text-xs bg-white">
                        <i data-lucide="eye" class="w-4 h-4"></i> Preview Slide
                    </a>
                    <a href="{{ route('files.ppt-exports.download', $latestExport) }}" class="btn-primary text-xs">
                        <i data-lucide="download" class="w-4 h-4"></i> Unduh File .pptx
                    </a>
                    <form method="POST" action="{{ route('files.ppt-exports.destroy', $latestExport) }}"
                          data-confirm-title="Hapus File PPT?"
                          data-confirm-message="File presentasi {{ $latestExport->file_name }} akan dihapus permanen."
                          data-confirm-button="Ya, Hapus"
                          data-confirm-variant="danger">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn-danger-soft text-xs bg-white">
                            <i data-lucide="trash-2" class="w-4 h-4"></i> Hapus PPT
                        </button>
                    </form>
                </div>
            </div>
        @endif

        {{-- Error Banner jika AI Gagal (Dilengkapi Opsi Mode Lokal Instan) --}}
        @if($soapRecord->status === 'failed')
            <x-alert type="error" :message="'Pemrosesan AI gagal: ' . ($soapRecord->failure_reason ?: 'Gangguan layanan AI.')">
                <div class="mt-2 flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('doctor.soap.process-ai', $soapRecord) }}"
                          data-loading-title="Mencoba Ulang AI..."
                          data-loading-steps="Mengirim ulang data|Menyusun narasi AI|Membuka review">
                        @csrf
                        <button type="submit" class="btn-primary py-1.5 px-3 text-xs">
                            <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i> Coba Ulang AI
                        </button>
                    </form>
                    <form method="POST" action="{{ route('doctor.soap.process-ai', $soapRecord) }}">
                        @csrf
                        <input type="hidden" name="force_fallback" value="1">
                        <button type="submit" class="btn-secondary py-1.5 px-3 text-xs bg-white">
                            Susun Cepat Mode Lokal (Tanpa AI)
                        </button>
                    </form>
                </div>
            </x-alert>
        @elseif(($soapRecord->ai_structured_json['mode'] ?? null) === 'fallback' && $soapRecord->status === 'waiting_review')
            <div class="px-3.5 py-2.5 rounded-[10px] bg-blue-50/80 border border-blue-200 text-xs text-blue-900 flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <i data-lucide="info" class="w-4 h-4 text-[#2563EB] shrink-0"></i>
                    <span>Narasi disusun otomatis menggunakan <strong>Mode Lokal</strong> karena server AI sedang sibuk/belum aktif. Anda tetap dapat langsung klik <strong>Setujui &amp; Buat PPTX</strong>.</span>
                </div>
            </div>
        @endif

        {{-- Info Ringkas Kolom Belum Terisi --}}
        @if(!empty($d?->missing_info_notes))
            <div class="px-3.5 py-2.5 rounded-[10px] bg-amber-50/80 border border-amber-200 text-xs text-amber-900 flex flex-wrap items-center gap-1.5">
                <i data-lucide="info" class="w-4 h-4 text-amber-600 shrink-0"></i>
                <span class="font-semibold">Kolom belum diisi:</span>
                <span>{{ implode(', ', $d->missing_info_notes) }}</span>
            </div>
        @endif

        {{-- 3. Konten Utama: Kiri (Narasi & Aksi PPT 8 Kolom) | Kanan (Data Asli Ringkas 4 Kolom) --}}
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            {{-- KIRI: Narasi Utama + Setujui & Buat PPTX --}}
            <div class="lg:col-span-8 space-y-4">
                <x-card title="Narasi Morning Report" subtitle="Periksa atau rapikan teks di bawah, lalu klik Setujui & Buat PPTX">
                    <form method="POST" action="{{ route('doctor.soap.review.save-draft', $soapRecord) }}" id="reviewForm" class="space-y-3.5">
                        @csrf

                        <div>
                            <textarea name="ai_generated_narrative" rows="11" required class="saas-input text-sm leading-relaxed">{{ old('ai_generated_narrative', $soapRecord->approved_narrative ?: $soapRecord->ai_generated_narrative) }}</textarea>
                        </div>

                        {{-- Detail S-O-A-P AI disembunyikan rapi agar tidak memenuhi layar --}}
                        <div class="rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC]">
                            <button type="button" @click="showSoapParts = !showSoapParts"
                                    class="w-full px-3.5 py-2 flex items-center justify-between text-xs font-semibold text-slate-600 cursor-pointer">
                                <span>Detail Ringkasan per Bagian S - O - A - P (Opsional untuk diedit)</span>
                                <span class="text-[#2563EB]" x-text="showSoapParts ? 'Tutup ▲' : 'Lihat / Edit ▼'"></span>
                            </button>
                            <div x-show="showSoapParts" x-cloak class="p-3.5 border-t border-[#E2E8F0] bg-white grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label class="saas-label">Subjective (S)</label>
                                    <textarea name="ai_subjective" rows="3" class="saas-input text-xs">{{ old('ai_subjective', $d?->ai_subjective) }}</textarea>
                                </div>
                                <div>
                                    <label class="saas-label">Objective (O)</label>
                                    <textarea name="ai_objective" rows="3" class="saas-input text-xs">{{ old('ai_objective', $d?->ai_objective) }}</textarea>
                                </div>
                                <div>
                                    <label class="saas-label">Assessment (A)</label>
                                    <textarea name="ai_assessment" rows="2" class="saas-input text-xs">{{ old('ai_assessment', $d?->ai_assessment) }}</textarea>
                                </div>
                                <div>
                                    <label class="saas-label">Planning (P)</label>
                                    <textarea name="ai_planning" rows="2" class="saas-input text-xs">{{ old('ai_planning', $d?->ai_planning) }}</textarea>
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="saas-label">Catatan Revisi (Opsional)</label>
                                    <input type="text" name="notes" class="saas-input text-xs" placeholder="Catatan singkat bila ada perubahan...">
                                </div>
                            </div>
                        </div>

                        {{-- Pilihan Template PPT + Nama File + Tombol 1-Klik Setujui & Buat PPTX --}}
                        <div class="p-3.5 rounded-[10px] bg-blue-50/40 border border-blue-200/70 space-y-3">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-start">
                                <div>
                                    <label for="review_ppt_template_id" class="block text-xs font-bold text-[#1E293B] mb-1">Format Slide PowerPoint</label>
                                    <select id="review_ppt_template_id" name="ppt_template_id" class="saas-input text-xs bg-white py-1.5">
                                        @foreach($templates as $tpl)
                                            <option value="{{ $tpl->id }}" @selected((int) $chosenReviewTplId === (int) $tpl->id)>
                                                {{ $tpl->name }} ({{ $tpl->slide_count }} slide)
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div>
                                    <label for="review_ppt_file_name" class="block text-xs font-bold text-[#1E293B] mb-1">Nama File PowerPoint (Opsional)</label>
                                    <div class="flex items-stretch">
                                        <input type="text"
                                               id="review_ppt_file_name"
                                               name="ppt_file_name"
                                               value="{{ old('ppt_file_name', $soapRecord->preferred_ppt_filename) }}"
                                               maxlength="150"
                                               class="saas-input text-xs bg-white py-1.5 rounded-r-none border-r-0"
                                               placeholder="MorningReport-{{ $soapRecord->soap_code }}">
                                        <span class="inline-flex items-center px-2.5 rounded-r-[10px] border border-[#E2E8F0] bg-slate-100 text-[11px] font-mono font-semibold text-slate-600 select-none">.pptx</span>
                                    </div>
                                    <p class="text-[11px] text-slate-500 mt-1">Kosongkan bila ingin memakai nama file otomatis.</p>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-blue-100">
                                <div class="flex flex-wrap items-center gap-2">
                                    <button type="submit" class="btn-secondary text-xs bg-white">
                                        Simpan Draft
                                    </button>
                                    <button type="submit" formaction="{{ route('doctor.soap.review.approve', $soapRecord) }}" class="btn-secondary text-xs bg-white">
                                        Setujui Saja
                                    </button>
                                </div>

                                <button type="submit"
                                        name="and_generate_ppt"
                                        value="1"
                                        formaction="{{ route('doctor.soap.review.approve', $soapRecord) }}"
                                        data-loading-title="Menyetujui & Membuat File PPTX..."
                                        data-loading-message="Narasi sedang disetujui dan langsung diekspor menjadi slide PowerPoint."
                                        data-loading-steps="Menyetujui narasi|Mengisi slide PowerPoint|Menyiapkan file .pptx"
                                        class="btn-primary text-xs sm:text-sm">
                                    <i data-lucide="presentation" class="w-4 h-4"></i>
                                    @if($latestExport !== null)
                                        Simpan &amp; Buat Ulang PPTX
                                    @elseif($soapRecord->status === 'approved')
                                        Simpan &amp; Buat PPTX
                                    @else
                                        Setujui &amp; Buat PPTX
                                    @endif
                                </button>
                            </div>
                        </div>
                    </form>

                    @if($isApprovedOrDone && $soapRecord->pptExports->isNotEmpty())
                        <details class="mt-3 pt-3 border-t border-[#E2E8F0] text-xs">
                            <summary class="font-semibold text-slate-600 cursor-pointer hover:text-[#2563EB]">
                                Riwayat File PPTX ({{ $soapRecord->pptExports->count() }} file)
                            </summary>
                            <div class="mt-2 space-y-1.5">
                                @foreach($soapRecord->pptExports as $export)
                                    <div class="p-2.5 rounded-lg border border-[#E2E8F0] bg-[#F8FAFC] flex flex-wrap items-center justify-between gap-2">
                                        <div class="min-w-0">
                                            <p class="truncate font-medium text-[#1E293B]">{{ $export->file_name }} ({{ $export->slide_count }} slide)</p>
                                            <p class="text-[11px] text-slate-500">{{ $export->template?->name ?? 'Template Standar' }} • {{ number_format($export->file_size / 1024, 1) }} KB • {{ $export->created_at?->format('d/m/Y H:i') }}</p>
                                        </div>
                                        <div class="flex items-center gap-1.5 shrink-0">
                                            <a href="{{ route('files.ppt-exports.preview', $export) }}" class="btn-secondary py-1 px-2 text-[11px]">Preview</a>
                                            <a href="{{ route('files.ppt-exports.download', $export) }}" class="btn-primary py-1 px-2 text-[11px]">Unduh</a>
                                            <form method="POST" action="{{ route('files.ppt-exports.destroy', $export) }}"
                                                  data-confirm-title="Hapus File PPT?"
                                                  data-confirm-message="File presentasi {{ $export->file_name }} akan dihapus permanen."
                                                  data-confirm-button="Ya, Hapus"
                                                  data-confirm-variant="danger">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-danger-soft py-1 px-2 text-[11px]">
                                                    <i data-lucide="trash-2" class="w-3 h-3"></i> Hapus
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif
                </x-card>
            </div>

            {{-- KANAN: Data Asli Dokter dengan Tab S | O | A | P yang Sangat Ringkas --}}
            <div class="lg:col-span-4 space-y-4">
                <x-card title="Data Input Asli" subtitle="Klik tab S / O / A / P untuk melihat data awal">
                    <div class="flex gap-1 p-1 rounded-[8px] bg-slate-100 mb-3">
                        @foreach(['s' => 'S (Anamnesis)', 'o' => 'O (Fisik)', 'a' => 'A (Dx)', 'p' => 'P (Terapi)'] as $tabKey => $tabLabel)
                            <button type="button" @click="origTab = '{{ $tabKey }}'"
                                    :class="origTab === '{{ $tabKey }}' ? 'bg-white text-[#2563EB] shadow-2xs font-bold' : 'text-slate-600 hover:text-slate-900'"
                                    class="flex-1 py-1 px-2 rounded-[6px] text-[11px] transition-colors cursor-pointer">
                                {{ $tabLabel }}
                            </button>
                        @endforeach
                    </div>

                    <div class="text-xs leading-relaxed text-slate-700 space-y-2">
                        {{-- Tab S --}}
                        <div x-show="origTab === 's'" class="space-y-1.5">
                            <p><strong>Keluhan Utama:</strong> {{ $d?->chief_complaint ?: '-' }}</p>
                            @if($d?->complaint_onset)<p><strong>Onset:</strong> {{ $d->complaint_onset }}</p>@endif
                            @if($d?->complaint_location)<p><strong>Lokasi:</strong> {{ $d->complaint_location }}</p>@endif
                            @if($d?->complaint_quality)<p><strong>Kualitas:</strong> {{ $d->complaint_quality }}</p>@endif
                            @if($d?->complaint_quantity)<p><strong>Kuantitas:</strong> {{ $d->complaint_quantity }}</p>@endif
                            @if($d?->complaint_chronology)<p><strong>Kronologi:</strong> {{ $d->complaint_chronology }}</p>@endif
                            @if($d?->relieving_factors)<p><strong>Faktor (-):</strong> {{ $d->relieving_factors }}</p>@endif
                            @if($d?->aggravating_factors)<p><strong>Faktor (+):</strong> {{ $d->aggravating_factors }}</p>@endif
                            @if($d?->associated_symptoms)<p><strong>Gejala Lainnya:</strong> {{ $d->associated_symptoms }}</p>@endif
                            @if($d?->history_of_present_illness && !$d?->complaint_chronology)
                                <p class="whitespace-pre-line"><strong>RPS:</strong> {{ $d->history_of_present_illness }}</p>
                            @endif
                            <hr class="border-slate-200 my-1.5">
                            @php
                                $isPediatricReview = is_array($d?->morning_report_structured_json['pediatric'] ?? null)
                                    || ($soapRecord->preferredTemplate?->slide_count === 24);
                            @endphp
                            @if($isPediatricReview)
                                <p class="whitespace-pre-line"><strong>RPD / Alergi:</strong> {{ trim(implode("\n", array_filter([$d?->past_medical_history, $d?->allergy_history]))) ?: '-' }}</p>
                            @else
                                <p><strong>RPD:</strong> {{ $d?->past_medical_history ?: '-' }}</p>
                            @endif
                            @if($d?->hospitalization_history)
                                <p><strong>Riwayat RMS/MRS:</strong> {{ $d->hospitalization_history }}</p>
                            @endif
                            @if($d?->family_history)<p><strong>RPK:</strong> {{ $d->family_history }}</p>@endif
                            <p><strong>Obat:</strong> {{ $d?->medication_history ?: '-' }}</p>
                            @if(! $isPediatricReview)
                                <p><strong>Alergi:</strong> {{ $d?->allergy_history ?: '-' }}</p>
                            @endif
                            @if($d?->social_history)<p><strong>Sosial:</strong> {{ $d->social_history }}</p>@endif
                        </div>

                        {{-- Tab O --}}
                        <div x-show="origTab === 'o'" x-cloak class="space-y-1.5">
                            @php
                                $pedReview = is_array($d?->morning_report_structured_json['pediatric'] ?? null)
                                    ? $d->morning_report_structured_json['pediatric']
                                    : null;
                            @endphp
                            <p><strong>KU / GCS:</strong> {{ $d?->general_condition ?: '-' }} / {{ $d?->gcs ?: '-' }}</p>
                            <p><strong>TTV:</strong> {{ $d?->vitalSignsSummary() }}</p>
                            @if($pedReview && (filled($pedReview['weight_kg'] ?? null) || filled($pedReview['height_cm'] ?? null)))
                                <p><strong>Antropometri:</strong> BB {{ $pedReview['weight_kg'] ?? '-' }} kg, PB {{ $pedReview['height_cm'] ?? '-' }} cm, LK {{ $pedReview['head_circumference_cm'] ?? '-' }} cm, LILA {{ $pedReview['muac_cm'] ?? '-' }} cm</p>
                            @endif
                            <p class="whitespace-pre-line"><strong>Pemeriksaan Fisik:</strong> {{ $d?->physical_examination ?: '-' }}</p>
                            @if($d?->lab_blood)<p class="whitespace-pre-line"><strong>Lab Darah:</strong> {{ $d->lab_blood }}</p>@endif
                            @if($d?->lab_urine)<p class="whitespace-pre-line"><strong>Urinalisa:</strong> {{ $d->lab_urine }}</p>@endif
                            @if($d?->ekg_findings)<p class="whitespace-pre-line"><strong>EKG:</strong> {{ $d->ekg_findings }}</p>@endif
                            @if($d?->cxr_findings)<p class="whitespace-pre-line"><strong>CXR:</strong> {{ $d->cxr_findings }}</p>@endif
                            @if($d?->supporting_examination)<p><strong>Penunjang Lain:</strong> {{ $d->supporting_examination }}</p>@endif
                        </div>

                        {{-- Tab A --}}
                        <div x-show="origTab === 'a'" x-cloak class="space-y-1.5">
                            <p><strong>Dx Utama:</strong> {{ $d?->diagnosis ?: '-' }}</p>
                            @if($d?->secondary_diagnoses)<p><strong>Dx Sekunder:</strong> {{ $d->secondary_diagnoses }}</p>@endif
                            @if($d?->complication_diagnoses)<p><strong>Dx Komplikasi:</strong> {{ $d->complication_diagnoses }}</p>@endif
                            @if($d?->differential_diagnosis)<p><strong>DD:</strong> {{ $d->differential_diagnosis }}</p>@endif
                        </div>

                        {{-- Tab P --}}
                        <div x-show="origTab === 'p'" x-cloak class="space-y-1.5">
                            <p><strong>Pdx:</strong> {{ $d?->diagnostic_plan ?: '-' }}</p>
                            <p><strong>Terapi (Ptx):</strong> {{ $d?->therapy ?: '-' }}</p>
                            @if($d?->medication_plan)<p><strong>Obat:</strong> {{ $d->medication_plan }}</p>@endif
                            @if($d?->monitoring_plan)<p><strong>Monitoring:</strong> {{ $d->monitoring_plan }}</p>@endif
                            @if($d?->education)<p><strong>Edukasi:</strong> {{ $d->education }}</p>@endif
                        </div>
                    </div>

                    @if($soapRecord->status !== 'ppt_generated')
                        <div class="mt-4 pt-3 border-t border-[#E2E8F0]">
                            <form method="POST" action="{{ route('doctor.soap.review.cancel', $soapRecord) }}"
                                  data-confirm-title="Kembalikan ke Draft?"
                                  data-confirm-message="Status SOAP akan kembali menjadi Draft agar bisa diedit dari awal."
                                  data-confirm-button="Ya, Kembalikan"
                                  data-confirm-variant="danger">
                                @csrf
                                <button type="submit" class="w-full btn-danger-soft text-xs py-1.5">
                                    Kembalikan ke Draft
                                </button>
                            </form>
                        </div>
                    @endif
                </x-card>

                {{-- Riwayat Revisi Dibuat Lipat --}}
                <details class="saas-card p-3.5 text-xs">
                    <summary class="font-semibold text-slate-600 cursor-pointer hover:text-[#2563EB]">
                        Riwayat Perubahan ({{ $soapRecord->revisions->count() }} versi)
                    </summary>
                    <div class="mt-2.5 divide-y divide-[#E2E8F0]">
                        @foreach($soapRecord->revisions as $rev)
                            <div class="py-1.5 flex items-start justify-between gap-2">
                                <div>
                                    <span class="font-semibold text-[#1E293B]">v{{ $rev->version_number }} • {{ $rev->action }}</span>
                                    <p class="text-slate-500 text-[11px]">{{ $rev->notes }}</p>
                                </div>
                                <span class="text-slate-400 text-[11px] whitespace-nowrap">{{ $rev->created_at->format('d/m H:i') }}</span>
                            </div>
                        @endforeach
                    </div>
                </details>
            </div>
        </div>

        {{-- Modal Baca Layar Penuh --}}
        <div x-show="previewOpen" x-cloak
             @keydown.escape.window="previewOpen = false"
             class="fixed inset-0 z-50 flex items-center justify-center saas-modal-backdrop p-4"
             role="dialog" aria-modal="true">
            <div x-show="previewOpen" @click.away="previewOpen = false"
                 class="saas-modal-panel w-full max-w-2xl max-h-[85vh] flex flex-col overflow-hidden">
                <div class="px-5 py-3.5 border-b border-[#E2E8F0] flex items-center justify-between">
                    <h3 class="text-sm font-bold text-[#1E293B]">Preview Narasi — {{ $soapRecord->patient?->full_name }}</h3>
                    <button type="button" @click="previewOpen = false" class="p-1 rounded-lg text-slate-400 hover:bg-slate-100 cursor-pointer">
                        <i data-lucide="x" class="w-4 h-4"></i>
                    </button>
                </div>
                <div class="p-5 overflow-y-auto text-sm whitespace-pre-line text-slate-700 leading-relaxed">
                    {{ $soapRecord->approved_narrative ?: ($soapRecord->ai_generated_narrative ?: 'Belum ada narasi AI.') }}
                </div>
                <div class="bg-[#F8FAFC] px-5 py-3 border-t border-[#E2E8F0] flex justify-end">
                    <button type="button" @click="previewOpen = false" class="btn-secondary text-xs">Tutup</button>
                </div>
            </div>
        </div>
    </div>
</x-layouts.app>
