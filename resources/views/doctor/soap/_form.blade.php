@php
    $detail = $soapRecord?->detail;
    $isCreate = $soapRecord === null;
    $existingPatientId = old('patient_id', $soapRecord?->patient_id ?? $patients->first()?->id);
    $initialPatientMode = old('patient_mode', $isCreate ? 'new' : ($patients->isEmpty() ? 'new' : 'existing'));
    $startMethod = $isCreate ? old('input_method', $initialMethod ?? 'manual') : 'manual';
    $savedChecklist = old('physical_exam_checklist', $detail?->physical_exam_checklist ? json_encode($detail->physical_exam_checklist) : '');
@endphp

<div x-data="soapFormManager({
    initialTab: @js($startMethod),
    patientMode: @js($initialPatientMode),
    maxUploadMb: {{ (int) $maxUploadMb }},
    extractUrl: @js(route('doctor.soap.extract-ocr')),
    parseNotesUrl: @js(route('doctor.soap.parse-notes')),
    csrfToken: @js(csrf_token()),
    savedChecklistRaw: @js($savedChecklist)
})" class="space-y-6">

    @if($isCreate)
        {{-- Tab Switcher: Manual Anamnesis IPD vs Tempel Catatan vs Upload OCR --}}
        <div class="saas-card p-2 flex flex-wrap gap-2">
            <button type="button" @click="setTab('manual')"
                    :class="tab === 'manual' ? 'bg-[#2563EB] text-white shadow-xs' : 'text-slate-600 hover:bg-slate-50'"
                    class="px-4 py-2 rounded-[10px] text-sm font-semibold inline-flex items-center gap-2 transition-colors cursor-pointer">
                <i data-lucide="file-pen-line" class="w-4 h-4"></i> A. Input Manual SOAP (Anamnesis IPD)
            </button>
            <button type="button" @click="setTab('notes')"
                    :class="tab === 'notes' ? 'bg-[#2563EB] text-white shadow-xs' : 'text-slate-600 hover:bg-slate-50'"
                    class="px-4 py-2 rounded-[10px] text-sm font-semibold inline-flex items-center gap-2 transition-colors cursor-pointer">
                <i data-lucide="clipboard-paste" class="w-4 h-4"></i> B. Tempel Catatan Anamnesis (Notes / WA)
            </button>
            <button type="button" @click="setTab('ocr')"
                    :class="tab === 'ocr' ? 'bg-[#2563EB] text-white shadow-xs' : 'text-slate-600 hover:bg-slate-50'"
                    class="px-4 py-2 rounded-[10px] text-sm font-semibold inline-flex items-center gap-2 transition-colors cursor-pointer">
                <i data-lucide="scan-text" class="w-4 h-4"></i> C. Upload Formulir / Screenshot SOAP (OCR)
            </button>
        </div>

        {{-- Panel B: Tempel Catatan Mentah Anamnesis IPD --}}
        <div x-show="tab === 'notes'" x-cloak>
            <x-card title="Tempel Catatan Anamnesis IPD / SOAP" subtitle="Salin & tempel format catatan HP (Apple Notes / WhatsApp) bernomor 1–16 — sistem otomatis memetakan ke kolom SOAP & siap diproses Antigravity AI">
                <div class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 p-3 rounded-[10px] bg-slate-50 border border-[#E2E8F0]">
                        <span class="text-xs font-semibold text-slate-600">Muat Contoh Catatan Sesuai Format IPD:</span>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" @click="loadSampleCaseText('case1')" class="btn-secondary text-xs py-1.5 px-2.5">
                                Contoh 1: Penurunan Kesadaran (IPD)
                            </button>
                            <button type="button" @click="loadSampleCaseText('case2')" class="btn-secondary text-xs py-1.5 px-2.5">
                                Contoh 2: Sesak &amp; Edema Skrotum
                            </button>
                            <button type="button" @click="loadSampleCaseText('case3')" class="btn-secondary text-xs py-1.5 px-2.5">
                                Contoh 3: Sesak &amp; Batuk Darah
                            </button>
                        </div>
                    </div>

                    <div>
                        <label class="saas-label">Teks Catatan Anamnesis &amp; Pemeriksaan Fisik *</label>
                        <textarea x-model="rawNotesText" rows="14" class="saas-input font-mono text-xs leading-relaxed"
                                  placeholder="Anamnesis IPD 28/11&#10;1. Nama: ...&#10;2. Usia: ...&#10;3. No RM: ...&#10;4. Alamat: ...&#10;5. Agama: ...&#10;6. Pendidikan: ...&#10;7. Pekerjaan: ...&#10;8. Keluhan Utama: sesak&#10;○ onset: 1 minggu&#10;○ lokasi: seluruh dada&#10;○ kualitas: gabisa aktivitas&#10;○ kuantitas: hanya sesak kalo buat tidur&#10;○ kronologi: ...&#10;○ faktor (-) waktu duduk lebih enak&#10;○ faktor (+) kalo tiduran&#10;○ gejala lainnya ...&#10;9. Riwayat penyakit dahulu: ...&#10;10. Riwayat RMS: ...&#10;15. Pemeriksaan fisik ..."></textarea>
                    </div>

                    <template x-if="notesParseMessage">
                        <div class="rounded-[12px] border px-4 py-3 text-xs"
                             :class="notesParseError ? 'bg-rose-50 border-rose-200 text-rose-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'">
                            <p class="font-medium" x-text="notesParseMessage"></p>
                        </div>
                    </template>

                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <button type="button" @click="parseRawNotes(false)" :disabled="parsingNotes" class="btn-secondary text-xs">
                            <i data-lucide="arrow-down-to-line" class="w-4 h-4"></i>
                            <span x-text="parsingNotes ? 'Memetakan Catatan...' : 'Petakan ke Form Manual untuk Dicek'"></span>
                        </button>
                        <button type="button" @click="parseRawNotes(true)" :disabled="parsingNotes" class="btn-primary text-xs">
                            <i data-lucide="sparkles" class="w-4 h-4"></i>
                            <span x-text="parsingNotes ? 'Memproses...' : 'Petakan & Langsung Proses Narasi AI'"></span>
                        </button>
                    </div>
                </div>
            </x-card>
        </div>

        {{-- Panel C: Upload OCR (Langsung ekstrak & generate narasi AI) --}}
        <div x-show="tab === 'ocr'" x-cloak>
            <x-card title="Upload Formulir / Screenshot Catatan SOAP (JPG, JPEG, PNG, PDF)" subtitle="Unggah screenshot catatan Anamnesis IPD atau foto formulir SOAP — Antigravity AI otomatis mengekstrak & menyusun narasi Morning Report">
                <form x-ref="ocrAutoForm" method="POST" action="{{ route('doctor.soap.upload-generate') }}" enctype="multipart/form-data">
                    @csrf
                    <input type="hidden" name="preferred_ppt_template_id" value="{{ $selectedTemplate?->id ?? $selectedTemplateId }}">

                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div class="space-y-4">
                            <div @dragover.prevent="dragging = true"
                                 @dragleave.prevent="dragging = false"
                                 @drop.prevent="handleDrop($event)"
                                 :class="dragging ? 'border-[#2563EB] bg-blue-50/50' : 'border-slate-300 bg-[#F8FAFC]'"
                                 class="border-2 border-dashed rounded-[12px] p-8 text-center transition-colors">
                                <i data-lucide="upload-cloud" class="w-10 h-10 text-[#2563EB] mx-auto mb-2.5"></i>
                                <p class="text-sm font-semibold text-[#1E293B]">Seret & lepas screenshot catatan / formulir SOAP di sini</p>
                                <p class="text-xs text-slate-500 mt-1">Mendukung screenshot Apple Notes (mode gelap/terang), foto kertas SOAP, dan PDF</p>
                                <p class="text-[11px] text-slate-400 mt-0.5">Format didukung: JPG, JPEG, PNG, PDF (Maks. {{ $maxUploadMb }} MB)</p>

                                <label class="mt-4 inline-flex btn-primary text-xs cursor-pointer">
                                    <i data-lucide="folder-open" class="w-4 h-4"></i> Pilih File & Generate Otomatis
                                    <input type="file" name="soap_document" x-ref="ocrInput" @change="handleFileSelect($event)" accept=".jpg,.jpeg,.png,.pdf" class="hidden">
                                </label>
                            </div>

                            <template x-if="selectedFile">
                                <div class="p-3.5 rounded-[10px] border border-blue-200 bg-blue-50/40 space-y-2.5">
                                    <div class="flex items-center justify-between gap-2 text-xs">
                                        <span class="font-semibold text-[#1E293B] truncate" x-text="selectedFile.name"></span>
                                        <span class="text-slate-500 shrink-0" x-text="formatBytes(selectedFile.size)"></span>
                                    </div>

                                    <p class="text-xs text-[#2563EB] font-medium" x-show="uploading">
                                        Sedang memproses formulir ke Antigravity AI secara otomatis...
                                    </p>

                                    <button type="button" @click="submitOcrAutoGenerate()" :disabled="uploading"
                                            class="btn-primary w-full text-xs py-2.5 disabled:opacity-50">
                                        <i data-lucide="sparkles" class="w-4 h-4"></i>
                                        <span x-text="uploading ? 'Sedang Mengekstrak & Generate AI...' : 'Ekstrak & Generate Narasi AI'"></span>
                                    </button>
                                </div>
                            </template>

                            <template x-if="ocrMessage">
                                <div class="rounded-[12px] border px-4 py-3 text-xs"
                                     :class="ocrError ? 'bg-rose-50 border-rose-200 text-rose-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'">
                                    <p class="font-medium" x-text="ocrMessage"></p>
                                </div>
                            </template>
                        </div>

                        {{-- Preview Dokumen --}}
                        <div class="border border-[#E2E8F0] rounded-[12px] bg-[#F8FAFC] p-4 flex flex-col justify-center items-center min-h-[260px]">
                            <template x-if="!previewUrl">
                                <div class="text-center text-slate-400">
                                    <i data-lucide="file-search" class="w-10 h-10 mx-auto mb-2"></i>
                                    <p class="text-xs">Preview screenshot / dokumen SOAP akan muncul di sini</p>
                                </div>
                            </template>
                            <template x-if="previewUrl && isImagePreview">
                                <img :src="previewUrl" alt="Preview Formulir SOAP" class="max-h-72 rounded-lg border border-[#E2E8F0] object-contain">
                            </template>
                            <template x-if="previewUrl && !isImagePreview">
                                <div class="w-full space-y-2">
                                    <iframe :src="previewUrl" class="w-full h-64 rounded-lg border border-[#E2E8F0] bg-white"></iframe>
                                    <p class="text-xs text-center text-slate-500">Dokumen PDF siap diproses AI</p>
                                </div>
                            </template>
                        </div>
                    </div>
                </form>
            </x-card>
        </div>
    @endif

    {{-- Formulir Utama SOAP (Ditampilkan untuk Input Manual atau Mode Edit) --}}
    <form x-ref="manualSoapForm" method="POST" action="{{ $actionUrl }}" enctype="multipart/form-data"
          @if($isCreate) x-show="tab === 'manual'" x-cloak @endif
          class="space-y-6">
        @csrf
        @if($httpMethod === 'PUT')
            @method('PUT')
        @endif

        <input type="hidden" name="input_method" value="manual">
        <input type="hidden" name="action" x-ref="submitActionInput" value="process_ai">
        <input type="hidden" name="physical_exam_checklist" :value="JSON.stringify(pe)">
        <input type="hidden" name="ocr_temp_path" x-model="ocrMeta.temp_path">
        <input type="hidden" name="ocr_original_name" x-model="ocrMeta.original_name">
        <input type="hidden" name="ocr_mime_type" x-model="ocrMeta.mime_type">
        <input type="hidden" name="ocr_file_size" x-model="ocrMeta.file_size">
        <input type="hidden" name="ocr_raw_text" x-model="ocrMeta.raw_text">

        @if($isCreate)
            {{-- Bar Isi Cepat Kasus Uji Sesuai Contoh Screenshot Anamnesis IPD --}}
            <div class="saas-card px-4 py-3 flex flex-wrap items-center justify-between gap-3 bg-gradient-to-r from-blue-50/70 via-white to-slate-50">
                <div class="flex items-center gap-2 text-xs text-slate-700">
                    <span class="w-6 h-6 rounded-lg bg-[#2563EB] text-white flex items-center justify-center shrink-0">
                        <i data-lucide="wand-2" class="w-3.5 h-3.5"></i>
                    </span>
                    <span><strong>Isi Cepat Contoh Anamnesis IPD:</strong> Klik untuk memuat contoh kasus lengkap ke form di bawah</span>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="fillPresetCase('case1')" class="btn-secondary text-xs py-1.5 px-2.5">
                        Kasus 1: Penurunan Kesadaran
                    </button>
                    <button type="button" @click="fillPresetCase('case2')" class="btn-secondary text-xs py-1.5 px-2.5">
                        Kasus 2: Sesak &amp; Edema (+/+)
                    </button>
                    <button type="button" @click="fillPresetCase('case3')" class="btn-secondary text-xs py-1.5 px-2.5">
                        Kasus 3: Sesak &amp; Hemoptisis
                    </button>
                </div>
            </div>
        @endif

        {{-- 1. Identitas Pasien (Format Poin 1–7 Anamnesis IPD) --}}
        <x-card title="I. Identitas Pasien & Kunjungan (Poin 1–7)" subtitle="Nama, Usia, No. RM, Alamat, Agama, Pendidikan, dan Pekerjaan sesuai format Anamnesis IPD">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap gap-4">
                    <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
                        <input type="radio" name="patient_mode" value="new" x-model="patientMode" class="text-[#2563EB]">
                        <span class="font-medium">Input Identitas Pasien Baru (Format IPD 1–7)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
                        <input type="radio" name="patient_mode" value="existing" x-model="patientMode" class="text-[#2563EB]">
                        <span class="font-medium">Pilih Pasien Terdaftar</span>
                    </label>
                </div>
            </div>

            <div x-show="patientMode === 'existing'" x-cloak class="mb-4">
                <label class="saas-label">Pasien Terdaftar *</label>
                <select name="patient_id" class="saas-input">
                    <option value="">-- Pilih Pasien --</option>
                    @foreach($patients as $p)
                        <option value="{{ $p->id }}" @selected($existingPatientId == $p->id)>
                            {{ $p->medical_record_number }} — {{ $p->full_name }} ({{ $p->gender_label }}, {{ $p->computed_age ?? '-' }} thn{{ $p->occupation ? ' • ' . $p->occupation : '' }})
                        </option>
                    @endforeach
                </select>
            </div>

            <div x-show="patientMode === 'new'" x-cloak class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-4 mb-4 p-4 rounded-[12px] bg-[#F8FAFC] border border-[#E2E8F0]">
                <div class="lg:col-span-4">
                    <label class="saas-label">1. Nama Pasien *</label>
                    <input type="text" name="new_patient_name" id="field_new_patient_name" value="{{ old('new_patient_name') }}" class="saas-input" placeholder="Mis. Tn. Sutarno">
                </div>
                <div class="lg:col-span-2">
                    <label class="saas-label">2. Usia (Tahun)</label>
                    <input type="number" name="new_patient_age" id="field_new_patient_age" value="{{ old('new_patient_age') }}" min="0" max="130" class="saas-input" placeholder="58">
                </div>
                <div class="lg:col-span-3">
                    <div class="flex items-center justify-between">
                        <label class="saas-label">3. No. RM *</label>
                        <button type="button" @click="generateAutoMrn()" class="text-[11px] font-semibold text-[#2563EB] hover:underline mb-1.5 cursor-pointer">
                            Isi Otomatis
                        </button>
                    </div>
                    <input type="text" name="new_patient_mrn" id="field_new_patient_mrn" value="{{ old('new_patient_mrn') }}" class="saas-input font-mono" placeholder="RM-2026-XXXX">
                </div>
                <div class="lg:col-span-3">
                    <label class="saas-label">Jenis Kelamin *</label>
                    <select name="new_patient_gender" id="field_new_patient_gender" class="saas-input">
                        <option value="L" @selected(old('new_patient_gender', 'L') === 'L')>Laki-laki</option>
                        <option value="P" @selected(old('new_patient_gender') === 'P')>Perempuan</option>
                    </select>
                </div>

                <div class="lg:col-span-5">
                    <label class="saas-label">4. Alamat</label>
                    <input type="text" name="new_patient_address" id="field_new_patient_address" value="{{ old('new_patient_address') }}" class="saas-input" placeholder="Alamat tempat tinggal pasien...">
                </div>
                <div class="lg:col-span-2">
                    <label class="saas-label">5. Agama</label>
                    <input type="text" name="new_patient_religion" id="field_new_patient_religion" list="religion_options" value="{{ old('new_patient_religion') }}" class="saas-input" placeholder="Islam">
                    <datalist id="religion_options">
                        <option value="Islam"></option>
                        <option value="Kristen"></option>
                        <option value="Katolik"></option>
                        <option value="Hindu"></option>
                        <option value="Buddha"></option>
                        <option value="Konghucu"></option>
                    </datalist>
                </div>
                <div class="lg:col-span-2">
                    <label class="saas-label">6. Pendidikan</label>
                    <input type="text" name="new_patient_education" id="field_new_patient_education" list="education_options" value="{{ old('new_patient_education') }}" class="saas-input" placeholder="SMA">
                    <datalist id="education_options">
                        <option value="Tidak Sekolah"></option>
                        <option value="SD"></option>
                        <option value="SMP"></option>
                        <option value="SMA/SMK"></option>
                        <option value="D3"></option>
                        <option value="S1"></option>
                        <option value="S2"></option>
                    </datalist>
                </div>
                <div class="lg:col-span-3">
                    <label class="saas-label">7. Pekerjaan</label>
                    <input type="text" name="new_patient_occupation" id="field_new_patient_occupation" value="{{ old('new_patient_occupation') }}" class="saas-input" placeholder="Mis. potong ayam di pasar / cleaning service">
                </div>
                <input type="hidden" name="new_patient_dob" value="{{ old('new_patient_dob') }}">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="saas-label">Tanggal Pemeriksaan *</label>
                    <input type="date" name="exam_date" id="field_exam_date"
                           value="{{ old('exam_date', $soapRecord?->exam_date?->format('Y-m-d') ?? now()->format('Y-m-d')) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Ruangan / Departemen *</label>
                    <input type="text" name="department" id="field_department"
                           value="{{ old('department', $soapRecord?->department ?? ($doctor->department ?: 'Penyakit Dalam')) }}" required class="saas-input" placeholder="Penyakit Dalam (IPD)">
                </div>
                <div>
                    <label class="saas-label">Dokter Penanggung Jawab</label>
                    <input type="text" value="{{ $doctor->full_name_with_title }}" disabled class="saas-input bg-slate-50 text-slate-500">
                </div>
            </div>
        </x-card>

        {{-- 2. Subjective (S) — Anamnesis IPD Poin 8–14 --}}
        <x-card title="II. Subjective (S) — Anamnesis IPD (Poin 8–14)" subtitle="Keluhan utama dengan penjabaran Sacred Seven (Onset, Lokasi, Kualitas, Kuantitas, Kronologi, Faktor +/-, Gejala Lainnya) & Riwayat Medis">
            <div class="space-y-5">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div class="md:col-span-2">
                        <label class="saas-label">8. Keluhan Utama *</label>
                        <input type="text" name="chief_complaint" id="field_chief_complaint"
                               value="{{ old('chief_complaint', $detail?->chief_complaint) }}"
                               class="saas-input font-medium" placeholder="Mis. sesak / penurunan kesadaran">
                    </div>
                    <div>
                        <label class="saas-label">Jenis Anamnesis</label>
                        <select name="anamnesis_type" id="field_anamnesis_type" class="saas-input">
                            <option value="Autoanamnesis" @selected(old('anamnesis_type', $detail?->anamnesis_type ?? 'Autoanamnesis') === 'Autoanamnesis')>Autoanamnesis</option>
                            <option value="Alloanamnesis" @selected(old('anamnesis_type', $detail?->anamnesis_type) === 'Alloanamnesis')>Alloanamnesis</option>
                            <option value="Auto & Alloanamnesis" @selected(old('anamnesis_type', $detail?->anamnesis_type) === 'Auto & Alloanamnesis')>Auto &amp; Alloanamnesis</option>
                        </select>
                    </div>
                </div>

                {{-- Sub-blok Sacred Seven (Onset s/d Gejala Lainnya persis urutan catatan IPD) --}}
                <div class="p-4 rounded-[12px] bg-[#F8FAFC] border border-[#E2E8F0] space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[#E2E8F0] pb-2.5">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wide text-[#2563EB]">Rincian Keluhan Utama (Sacred Seven — RPS)</p>
                            <p class="text-[11px] text-slate-500">Isi sesuai poin catatan anamnesis; otomatis dirangkai menjadi narasi RPS oleh sistem &amp; AI</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                        <div>
                            <label class="saas-label flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-amber-400"></span> Onset
                            </label>
                            <input type="text" name="complaint_onset" id="field_complaint_onset"
                                   value="{{ old('complaint_onset', $detail?->complaint_onset) }}"
                                   class="saas-input text-xs" placeholder="Mis. 1 minggu / sore sekitar jam 5 / sejak maghrib">
                        </div>
                        <div>
                            <label class="saas-label flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-amber-400"></span> Lokasi
                            </label>
                            <input type="text" name="complaint_location" id="field_complaint_location"
                                   value="{{ old('complaint_location', $detail?->complaint_location) }}"
                                   class="saas-input text-xs" placeholder="Mis. seluruh dada / ulu hati">
                        </div>
                        <div>
                            <label class="saas-label flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-amber-400"></span> Kualitas
                            </label>
                            <input type="text" name="complaint_quality" id="field_complaint_quality"
                                   value="{{ old('complaint_quality', $detail?->complaint_quality) }}"
                                   class="saas-input text-xs" placeholder="Mis. gabisa aktivitas / terasa berat">
                        </div>
                        <div>
                            <label class="saas-label flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-amber-400"></span> Kuantitas
                            </label>
                            <input type="text" name="complaint_quantity" id="field_complaint_quantity"
                                   value="{{ old('complaint_quantity', $detail?->complaint_quantity) }}"
                                   class="saas-input text-xs" placeholder="Mis. hanya sesak kalo buat tidur">
                        </div>
                    </div>

                    <div>
                        <label class="saas-label flex items-center gap-1.5">
                            <span class="w-2 h-2 rounded-full bg-amber-400"></span> Kronologi Perjalanan Penyakit
                        </label>
                        <textarea name="complaint_chronology" id="field_complaint_chronology" rows="3" class="saas-input text-xs leading-relaxed"
                                  placeholder="Mis. kontrol tanggal 21, ditawari HD tapi menolak dan dikasih obat seumur hidup tapi pulang dan badan tambah bengkak...">{{ old('complaint_chronology', $detail?->complaint_chronology) }}</textarea>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                        <div>
                            <label class="saas-label flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-emerald-500"></span> Faktor (-) / Memperingan
                            </label>
                            <input type="text" name="relieving_factors" id="field_relieving_factors"
                                   value="{{ old('relieving_factors', $detail?->relieving_factors) }}"
                                   class="saas-input text-xs" placeholder="Mis. waktu duduk lebih enak / istirahat">
                        </div>
                        <div>
                            <label class="saas-label flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-rose-500"></span> Faktor (+) / Memperberat
                            </label>
                            <input type="text" name="aggravating_factors" id="field_aggravating_factors"
                                   value="{{ old('aggravating_factors', $detail?->aggravating_factors) }}"
                                   class="saas-input text-xs" placeholder="Mis. kalo tiduran / aktivitas berat">
                        </div>
                    </div>

                    <div>
                        <label class="saas-label flex items-center gap-1.5">
                            <span class="w-2 h-2 rounded-full bg-amber-400"></span> Gejala Lainnya (Keluhan Penyerta)
                        </label>
                        <textarea name="associated_symptoms" id="field_associated_symptoms" rows="2" class="saas-input text-xs leading-relaxed"
                                  placeholder="Mis. kaki gabisa ditekuk, scrotum bengkak, diare coklat >10x/hari, kencing sedikit, muntah...">{{ old('associated_symptoms', $detail?->associated_symptoms) }}</textarea>
                    </div>

                    <div x-data="{ showManualRps: @js((bool) old('history_of_present_illness', $detail?->history_of_present_illness)) }">
                        <button type="button" @click="showManualRps = !showManualRps"
                                class="text-xs font-semibold text-slate-600 hover:text-[#2563EB] inline-flex items-center gap-1 cursor-pointer">
                            <i data-lucide="chevron-right" class="w-3.5 h-3.5 transition-transform" :class="showManualRps ? 'rotate-90' : ''"></i>
                            <span>Catatan Narasi RPS Tambahan (Opsional — otomatis terisi dari Sacred Seven bila dikosongkan)</span>
                        </button>
                        <div x-show="showManualRps" x-cloak class="mt-2">
                            <textarea name="history_of_present_illness" id="field_history_of_present_illness" rows="2" class="saas-input text-xs">{{ old('history_of_present_illness', $detail?->history_of_present_illness) }}</textarea>
                        </div>
                    </div>
                </div>

                {{-- Poin 9–14: Riwayat Penyakit Dahulu, RMS, Keluarga, Pengobatan, Alergi, Sosial --}}
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="saas-label">9. Riwayat Penyakit Dahulu (RPD)</label>
                        <textarea name="past_medical_history" id="field_past_medical_history" rows="2" class="saas-input text-xs"
                                  placeholder="Mis. diabet obat puskes metformin, riwayat stroke 2x, HT, kolesterol...">{{ old('past_medical_history', $detail?->past_medical_history) }}</textarea>
                    </div>
                    <div>
                        <label class="saas-label">10. Riwayat RMS / MRS (Opname Sebelumnya)</label>
                        <textarea name="hospitalization_history" id="field_hospitalization_history" rows="2" class="saas-input text-xs"
                                  placeholder="Mis. 2 minggu kemarin opname / stroke di RS XXX...">{{ old('hospitalization_history', $detail?->hospitalization_history) }}</textarea>
                    </div>
                    <div>
                        <label class="saas-label">11. Riwayat Penyakit Keluarga (RPK)</label>
                        <textarea name="family_history" id="field_family_history" rows="2" class="saas-input text-xs"
                                  placeholder="Mis. ibu diabet saja / ibu darah tinggi...">{{ old('family_history', $detail?->family_history) }}</textarea>
                    </div>
                    <div>
                        <label class="saas-label">12. Riwayat Pengobatan (RPO)</label>
                        <textarea name="medication_history" id="field_medication_history" rows="2" class="saas-input text-xs"
                                  placeholder="Mis. metformin, amlodipin...">{{ old('medication_history', $detail?->medication_history) }}</textarea>
                    </div>
                    <div>
                        <label class="saas-label">13. Riwayat Alergi</label>
                        <input type="text" name="allergy_history" id="field_allergy_history"
                               value="{{ old('allergy_history', $detail?->allergy_history) }}"
                               class="saas-input text-xs" placeholder="Disangkal / Alergi obat atau makanan...">
                    </div>
                    <div>
                        <label class="saas-label">14. Riwayat Sosial</label>
                        <textarea name="social_history" id="field_social_history" rows="2" class="saas-input text-xs"
                                  placeholder="Mis. jualan nasi goreng, rokok sehari 3 batang, kopi hitam, tinggal berdua dengan istri...">{{ old('social_history', $detail?->social_history) }}</textarea>
                    </div>
                </div>
            </div>
        </x-card>

        {{-- 3. Objective (O) — 15. Pemeriksaan Fisik Checklist Interaktif & Penunjang --}}
        <x-card title="III. Objective (O) — 15. Pemeriksaan Fisik & Penunjang" subtitle="Keadaan umum, GCS, TTV (1–5), checklist pemeriksaan fisik per regio bergaya catatan klinis, serta hasil lab/radiologi">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="saas-label">Keadaan Umum</label>
                    <input type="text" name="general_condition" id="field_general_condition"
                           value="{{ old('general_condition', $detail?->general_condition) }}"
                           placeholder="Mis. Lemah / Tampak sakit sedang / Compos mentis" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">GCS</label>
                    <input type="text" name="gcs" id="field_gcs"
                           value="{{ old('gcs', $detail?->gcs) }}"
                           placeholder="Mis. 456 / E4V5M6" class="saas-input">
                </div>
            </div>

            {{-- TTV urutan 1. TD, 2. HR, 3. RR, 4. T, 5. SpO2 sesuai catatan --}}
            <div class="mb-5 p-3.5 rounded-[12px] bg-[#F8FAFC] border border-[#E2E8F0]">
                <p class="text-xs font-bold text-[#1E293B] mb-2.5">TTV (Tanda-Tanda Vital)</p>
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
                    <div>
                        <label class="saas-label">1. TD (mmHg)</label>
                        <input type="text" name="blood_pressure" id="field_blood_pressure" value="{{ old('blood_pressure', $detail?->blood_pressure) }}" placeholder="120/80" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">2. HR (x/mnt)</label>
                        <input type="text" name="heart_rate" id="field_heart_rate" value="{{ old('heart_rate', $detail?->heart_rate) }}" placeholder="84" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">3. RR (x/mnt)</label>
                        <input type="text" name="respiratory_rate" id="field_respiratory_rate" value="{{ old('respiratory_rate', $detail?->respiratory_rate) }}" placeholder="20" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">4. T / Suhu (°C)</label>
                        <input type="text" name="temperature" id="field_temperature" value="{{ old('temperature', $detail?->temperature) }}" placeholder="36.8" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">5. SpO2 (%)</label>
                        <input type="text" name="oxygen_saturation" id="field_oxygen_saturation" value="{{ old('oxygen_saturation', $detail?->oxygen_saturation) }}" placeholder="98" class="saas-input">
                    </div>
                </div>
            </div>

            {{-- Checklist Pemeriksaan Fisik Per Regio --}}
            <div class="mb-5 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="text-sm font-bold text-[#1E293B]">Checklist Pemeriksaan Fisik Per Regio</p>
                        <p class="text-xs text-slate-500">Klik lingkaran item untuk mencentang temuan (otomatis mengisi teks pemeriksaan regio di bawahnya)</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" @click="applyNormalPhysicalExam()" class="btn-secondary text-xs py-1.5 px-3">
                            <i data-lucide="check-check" class="w-3.5 h-3.5 text-emerald-600"></i> Centang Semua Temuan Normal
                        </button>
                        <button type="button" @click="clearPhysicalExamChecklist()" class="btn-secondary text-xs py-1.5 px-3">
                            Reset Checklist
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    {{-- Regio 1: Kepala / Leher --}}
                    <div class="p-4 rounded-[12px] border border-[#E2E8F0] bg-[#F8FAFC] space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-xs font-bold uppercase tracking-wide text-[#1E293B]">Kepala / Leher</span>
                            <div class="flex items-center gap-1 text-[11px]">
                                <span class="font-semibold text-slate-500 mr-1">A/I/C/D:</span>
                                <template x-for="(flagKey, idx) in ['a', 'i', 'c', 'd']" :key="flagKey">
                                    <button type="button"
                                            @click="toggleAicd(flagKey)"
                                            :class="pe.aicd[flagKey] ? 'bg-amber-400 text-slate-950 border-amber-500 font-bold' : 'bg-white text-slate-600 border-slate-300'"
                                            class="px-2 py-0.5 rounded-md border text-[11px] transition-colors cursor-pointer"
                                            x-text="flagKey.toUpperCase() + (pe.aicd[flagKey] ? '+' : '-')"></button>
                                </template>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <template x-for="item in checklistCatalog.headNeck" :key="item">
                                <button type="button" @click="toggleRegionItem('headNeck', item)"
                                        class="w-full flex items-center gap-2.5 px-2.5 py-1.5 rounded-[8px] text-left text-xs transition-colors cursor-pointer"
                                        :class="isItemChecked('headNeck', item) ? 'bg-amber-50 border border-amber-300 text-slate-900 font-medium' : 'bg-white border border-slate-200/80 text-slate-600 hover:bg-slate-50'">
                                    <span class="w-4 h-4 rounded-full flex items-center justify-center shrink-0 border"
                                          :class="isItemChecked('headNeck', item) ? 'bg-amber-400 border-amber-500 text-slate-950' : 'border-slate-300 bg-white'">
                                        <span x-show="isItemChecked('headNeck', item)" class="text-[10px] font-bold leading-none">✓</span>
                                    </span>
                                    <span x-text="item"></span>
                                </button>
                            </template>
                        </div>

                        <div>
                            <label class="text-[11px] font-semibold text-slate-500 block mb-1">Hasil / Catatan Kepala &amp; Leher (Dapat disunting)</label>
                            <textarea name="exam_head_neck" id="field_exam_head_neck" x-model="regions.exam_head_neck" rows="2" class="saas-input text-xs"
                                      placeholder="A/I/C/D: -/-/-/-, Pembesaran tiroid (-), Deviasi trakea (-), Peningkatan JVP (-)">{{ old('exam_head_neck', $detail?->exam_head_neck) }}</textarea>
                        </div>
                    </div>

                    {{-- Regio 2: Thorax (Cor & Pulmo) --}}
                    <div class="p-4 rounded-[12px] border border-[#E2E8F0] bg-[#F8FAFC] space-y-3">
                        <span class="text-xs font-bold uppercase tracking-wide text-[#1E293B] block">Thorax (Cor &amp; Pulmo)</span>

                        <div class="space-y-1.5">
                            <template x-for="item in checklistCatalog.thorax" :key="item">
                                <button type="button" @click="toggleRegionItem('thorax', item)"
                                        class="w-full flex items-center gap-2.5 px-2.5 py-1.5 rounded-[8px] text-left text-xs transition-colors cursor-pointer"
                                        :class="isItemChecked('thorax', item) ? 'bg-amber-50 border border-amber-300 text-slate-900 font-medium' : 'bg-white border border-slate-200/80 text-slate-600 hover:bg-slate-50'">
                                    <span class="w-4 h-4 rounded-full flex items-center justify-center shrink-0 border"
                                          :class="isItemChecked('thorax', item) ? 'bg-amber-400 border-amber-500 text-slate-950' : 'border-slate-300 bg-white'">
                                        <span x-show="isItemChecked('thorax', item)" class="text-[10px] font-bold leading-none">✓</span>
                                    </span>
                                    <span x-text="item"></span>
                                </button>
                            </template>
                        </div>

                        <div>
                            <label class="text-[11px] font-semibold text-slate-500 block mb-1">Hasil / Catatan Thorax — Cor &amp; Pulmo (Dapat disunting)</label>
                            <textarea name="exam_thorax" id="field_exam_thorax" x-model="regions.exam_thorax" rows="3" class="saas-input text-xs"
                                      placeholder="Cor : S1/S2 tunggal, murmur (-), gallop (-)&#10;Pulmo : I: simetris, P: fremitus sama D/S, P: Sonor/Sonor, A: Vesikuler (+/+), ronkhi (-/-), wheezing (-/-)">{{ old('exam_thorax', $detail?->exam_thorax) }}</textarea>
                        </div>
                    </div>

                    {{-- Regio 3: Abdomen --}}
                    <div class="p-4 rounded-[12px] border border-[#E2E8F0] bg-[#F8FAFC] space-y-3">
                        <span class="text-xs font-bold uppercase tracking-wide text-[#1E293B] block">Abdomen</span>

                        <div class="space-y-1.5">
                            <template x-for="item in checklistCatalog.abdomen" :key="item">
                                <button type="button" @click="toggleRegionItem('abdomen', item)"
                                        class="w-full flex items-center gap-2.5 px-2.5 py-1.5 rounded-[8px] text-left text-xs transition-colors cursor-pointer"
                                        :class="isItemChecked('abdomen', item) ? 'bg-amber-50 border border-amber-300 text-slate-900 font-medium' : 'bg-white border border-slate-200/80 text-slate-600 hover:bg-slate-50'">
                                    <span class="w-4 h-4 rounded-full flex items-center justify-center shrink-0 border"
                                          :class="isItemChecked('abdomen', item) ? 'bg-amber-400 border-amber-500 text-slate-950' : 'border-slate-300 bg-white'">
                                        <span x-show="isItemChecked('abdomen', item)" class="text-[10px] font-bold leading-none">✓</span>
                                    </span>
                                    <span x-text="item"></span>
                                </button>
                            </template>
                        </div>

                        <div>
                            <label class="text-[11px] font-semibold text-slate-500 block mb-1">Hasil / Catatan Abdomen (Dapat disunting)</label>
                            <textarea name="exam_abdomen" id="field_exam_abdomen" x-model="regions.exam_abdomen" rows="3" class="saas-input text-xs"
                                      placeholder="I: Distended (-)&#10;A: Bising Usus (+) normal&#10;P: Timpani&#10;P: Soepl, Hepar dan lien tidak teraba, nyeri tekan suprapubik (-), Nyeri ketok CVA (-)">{{ old('exam_abdomen', $detail?->exam_abdomen) }}</textarea>
                        </div>
                    </div>

                    {{-- Regio 4: Ekstremitas --}}
                    <div class="p-4 rounded-[12px] border border-[#E2E8F0] bg-[#F8FAFC] space-y-3">
                        <span class="text-xs font-bold uppercase tracking-wide text-[#1E293B] block">Ekstremitas &amp; Genitalia Eksterna</span>

                        <div class="space-y-1.5">
                            <template x-for="item in checklistCatalog.extremities" :key="item">
                                <button type="button" @click="toggleRegionItem('extremities', item)"
                                        class="w-full flex items-center gap-2.5 px-2.5 py-1.5 rounded-[8px] text-left text-xs transition-colors cursor-pointer"
                                        :class="isItemChecked('extremities', item) ? 'bg-amber-50 border border-amber-300 text-slate-900 font-medium' : 'bg-white border border-slate-200/80 text-slate-600 hover:bg-slate-50'">
                                    <span class="w-4 h-4 rounded-full flex items-center justify-center shrink-0 border"
                                          :class="isItemChecked('extremities', item) ? 'bg-amber-400 border-amber-500 text-slate-950' : 'border-slate-300 bg-white'">
                                        <span x-show="isItemChecked('extremities', item)" class="text-[10px] font-bold leading-none">✓</span>
                                    </span>
                                    <span x-text="item"></span>
                                </button>
                            </template>
                        </div>

                        <div>
                            <label class="text-[11px] font-semibold text-slate-500 block mb-1">Catatan Tambahan Regio (Mis. scrotum bengkak, ulkus pedis, dll.)</label>
                            <input type="text" x-model="pe.extremitiesExtra" @input="syncRegionText('extremities')"
                                   class="saas-input text-xs mb-2" placeholder="Mis. scrotum bengkak">
                            <label class="text-[11px] font-semibold text-slate-500 block mb-1">Hasil / Catatan Ekstremitas (Dapat disunting)</label>
                            <textarea name="exam_extremities" id="field_exam_extremities" x-model="regions.exam_extremities" rows="2" class="saas-input text-xs"
                                      placeholder="Turgor kulit normal, Ekstremitas atas/bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)">{{ old('exam_extremities', $detail?->exam_extremities) }}</textarea>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="saas-label">Ringkasan Pemeriksaan Fisik Tambahan (Opsional)</label>
                    <textarea name="physical_examination" id="field_physical_examination" rows="2" class="saas-input text-xs"
                              placeholder="Otomatis dirangkum dari pemeriksaan per regio di atas bila dikosongkan...">{{ old('physical_examination', $detail?->physical_examination) }}</textarea>
                </div>
            </div>

            <div class="pt-4 border-t border-[#E2E8F0] grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="saas-label">Hasil Lab Darah Lengkap &amp; Kimia Darah</label>
                    <textarea name="lab_blood" id="field_lab_blood" rows="3" class="saas-input text-xs" placeholder="Darah Lengkap & Kimia Darah + Kesan...">{{ old('lab_blood', $detail?->lab_blood) }}</textarea>
                    <label class="mt-2 block text-[11px] text-slate-500">Upload Foto Tabel Lab Darah (JPG/PNG, opsional)</label>
                    <input type="file" name="lab_blood_image" accept=".jpg,.jpeg,.png" class="saas-input text-xs mt-1">
                </div>
                <div>
                    <label class="saas-label">Hasil Lab Urinalisa</label>
                    <textarea name="lab_urine" id="field_lab_urine" rows="3" class="saas-input text-xs" placeholder="Urinalisa lengkap + Kesan...">{{ old('lab_urine', $detail?->lab_urine) }}</textarea>
                    <label class="mt-2 block text-[11px] text-slate-500">Upload Foto Tabel Urinalisa (JPG/PNG, opsional)</label>
                    <input type="file" name="lab_urine_image" accept=".jpg,.jpeg,.png" class="saas-input text-xs mt-1">
                </div>
                <div>
                    <label class="saas-label">Interpretasi EKG IGD (Slide 8 pada Template Lengkap 15 Slide)</label>
                    <textarea name="ekg_findings" id="field_ekg_findings" rows="3" class="saas-input text-xs" placeholder="HR, Rhythm, Axis, Gelombang P, PR, QRS, QTc, ST-T...">{{ old('ekg_findings', $detail?->ekg_findings) }}</textarea>
                    <label class="mt-2 block text-[11px] text-slate-500">Upload Gambar EKG (JPG/PNG, opsional)</label>
                    <input type="file" name="ekg_image" accept=".jpg,.jpeg,.png" class="saas-input text-xs mt-1">
                </div>
                <div>
                    <label class="saas-label">Interpretasi CXR / Rontgen Toraks IGD (Slide 9 pada Template Lengkap 15 Slide)</label>
                    <textarea name="cxr_findings" id="field_cxr_findings" rows="3" class="saas-input text-xs" placeholder="Airway, Bone, Cor, Diaphragm, Pulmo, Sinus, Kesan...">{{ old('cxr_findings', $detail?->cxr_findings) }}</textarea>
                    <label class="mt-2 block text-[11px] text-slate-500">Upload Gambar CXR (JPG/PNG, opsional)</label>
                    <input type="file" name="cxr_image" accept=".jpg,.jpeg,.png" class="saas-input text-xs mt-1">
                </div>
                <div class="md:col-span-2">
                    <label class="saas-label">Catatan Penunjang Lainnya</label>
                    <textarea name="supporting_examination" id="field_supporting_examination" rows="2" class="saas-input text-xs">{{ old('supporting_examination', $detail?->supporting_examination) }}</textarea>
                </div>
            </div>
        </x-card>

        {{-- 4. Assessment (A) --}}
        <x-card title="IV. Assessment (A) & Daftar Masalah" subtitle="Diagnosis utama, sekunder, komplikasi, dan problem list">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                <div>
                    <label class="saas-label">Dx Utama</label>
                    <textarea name="diagnosis" id="field_diagnosis" rows="2" class="saas-input" placeholder="Mis. CKD Stage V ec Nefropati Diabetikum + Overload Cairan">{{ old('diagnosis', $detail?->diagnosis) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Dx Sekunder (pisahkan dengan baris baru)</label>
                    <textarea name="secondary_diagnoses" id="field_secondary_diagnoses" rows="2" class="saas-input" placeholder="DM Tipe 2&#10;Diare Akut">{{ old('secondary_diagnoses', $detail?->secondary_diagnoses) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Dx Komplikasi (Slide 14 Template Lengkap)</label>
                    <textarea name="complication_diagnoses" id="field_complication_diagnoses" rows="2" class="saas-input" placeholder="Mis. Edema Anasarka / Ensefalopati Uremikum">{{ old('complication_diagnoses', $detail?->complication_diagnoses) }}</textarea>
                </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label class="saas-label">Diagnosis Banding</label>
                    <textarea name="differential_diagnosis" id="field_differential_diagnosis" rows="2" class="saas-input">{{ old('differential_diagnosis', $detail?->differential_diagnosis) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Temporary Problem List (Opsional)</label>
                    <textarea name="temporary_problem_list" id="field_temporary_problem_list" rows="2" class="saas-input" placeholder="Daftar masalah sementara...">{{ old('temporary_problem_list', $detail?->temporary_problem_list) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Permanent Problem List (Opsional)</label>
                    <textarea name="permanent_problem_list" id="field_permanent_problem_list" rows="2" class="saas-input" placeholder="Daftar masalah permanen...">{{ old('permanent_problem_list', $detail?->permanent_problem_list) }}</textarea>
                </div>
            </div>
        </x-card>

        {{-- 5. Planning (P) --}}
        <x-card title="V. Planning (P)" subtitle="Diagnosis (Pdx), Terapi (Ptx), Monitoring (Pmx), dan Edukasi">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="saas-label">Diagnosis (Pdx) / Rencana Pemeriksaan</label>
                    <textarea name="diagnostic_plan" id="field_diagnostic_plan" rows="3" class="saas-input">{{ old('diagnostic_plan', $detail?->diagnostic_plan) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Terapi (Ptx) / Tatalaksana</label>
                    <textarea name="therapy" id="field_therapy" rows="3" class="saas-input">{{ old('therapy', $detail?->therapy) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Pengobatan / Resep</label>
                    <textarea name="medication_plan" id="field_medication_plan" rows="3" class="saas-input">{{ old('medication_plan', $detail?->medication_plan) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Monitoring (Pmx)</label>
                    <textarea name="monitoring_plan" id="field_monitoring_plan" rows="3" class="saas-input" placeholder="TD, HR, RR, SpO2, GCS, balans cairan & produksi urin...">{{ old('monitoring_plan', $detail?->monitoring_plan) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Edukasi Pasien &amp; Keluarga</label>
                    <textarea name="education" id="field_education" rows="2" class="saas-input">{{ old('education', $detail?->education) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Rencana Tindak Lanjut</label>
                    <textarea name="follow_up_plan" id="field_follow_up_plan" rows="2" class="saas-input">{{ old('follow_up_plan', $detail?->follow_up_plan) }}</textarea>
                </div>
            </div>
        </x-card>

        {{-- 6. Pilih Template PowerPoint --}}
        @if(isset($selectedTemplate) && $selectedTemplate && $soapRecord === null)
            <input type="hidden" name="preferred_ppt_template_id" value="{{ $selectedTemplate->id }}">
        @elseif(isset($templates) && $templates->isNotEmpty())
            <x-card title="VI. Pilihan Template PowerPoint Morning Report" subtitle="Pilih format slide PPTX yang ingin digunakan untuk kasus ini (Template 1: 15 Slide Lengkap atau Template 2: 12 Slide Standar)">
                @php
                    $chosenTemplateId = old('preferred_ppt_template_id', $selectedTemplateId ?? $templates->firstWhere('is_active', true)?->id);
                @endphp
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    @foreach($templates as $tpl)
                        <label class="relative flex items-start gap-3 p-4 rounded-[10px] border cursor-pointer transition-colors hover:border-[#2563EB] {{ (int) $chosenTemplateId === (int) $tpl->id ? 'border-[#2563EB] bg-blue-50/40' : 'border-[#E2E8F0] bg-white' }}">
                            <input type="radio" name="preferred_ppt_template_id" value="{{ $tpl->id }}"
                                   @checked((int) $chosenTemplateId === (int) $tpl->id)
                                   class="mt-1 text-[#2563EB] focus:ring-[#2563EB]">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="text-sm font-bold text-[#1E293B]">{{ $tpl->name }}</span>
                                    <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px] font-semibold">{{ $tpl->slide_count }} slide</span>
                                </div>
                                <p class="text-xs text-slate-500 mt-1 leading-snug">{{ $tpl->description }}</p>
                                <a href="{{ route('files.ppt-templates.preview', $tpl) }}" target="_blank"
                                   class="inline-flex items-center gap-1 text-[11px] font-semibold text-[#2563EB] hover:underline mt-2">
                                    <i data-lucide="eye" class="w-3 h-3"></i> Preview contoh slide
                                </a>
                            </div>
                        </label>
                    @endforeach
                </div>
            </x-card>
        @endif

        {{-- Submit Actions --}}
        <div class="saas-card p-4 flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('doctor.soap.index') }}" class="btn-secondary">Batal</a>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" name="action" value="draft"
                        @click="$refs.submitActionInput.value = 'draft'"
                        class="btn-secondary">
                    <i data-lucide="save" class="w-4 h-4"></i> Simpan Sebagai Draft
                </button>
                <button type="submit" name="action" value="process_ai"
                        @click="$refs.submitActionInput.value = 'process_ai'"
                        data-loading-title="Sedang Menyimpan & Menyusun Narasi Antigravity AI..."
                        data-loading-message="Data Anamnesis IPD & SOAP sedang dikirim ke Antigravity AI untuk disusun menjadi narasi Morning Report."
                        data-loading-steps="Menyimpan data klinis SOAP|Menyusun narasi medis dengan Antigravity AI|Membuka halaman review hasil AI"
                        class="btn-primary">
                    <i data-lucide="sparkles" class="w-4 h-4"></i> Simpan & Proses Narasi AI
                </button>
            </div>
        </div>
    </form>
</div>

<script>
function soapFormManager(config) {
    let parsedSavedPe = null;
    if (config.savedChecklistRaw) {
        try {
            parsedSavedPe = JSON.parse(config.savedChecklistRaw);
        } catch {
            parsedSavedPe = null;
        }
    }

    return {
        tab: config.initialTab || 'manual',
        patientMode: config.patientMode || 'new',
        dragging: false,
        selectedFile: null,
        previewUrl: null,
        isImagePreview: false,
        uploading: false,
        progress: 0,
        ocrMessage: '',
        ocrError: false,
        rawNotesText: '',
        parsingNotes: false,
        notesParseMessage: '',
        notesParseError: false,
        ocrMeta: {
            temp_path: '',
            original_name: '',
            mime_type: '',
            file_size: '',
            raw_text: '',
        },
        checklistCatalog: {
            headNeck: [
                'Faring hiperemi',
                'Mukosa bibir kering',
                'Pembesaran kelenjar tiroid',
                'Deviasi trakea',
                'Peningkatan JVP',
            ],
            thorax: [
                'Cor : S1/S2 tunggal, murmur (-), gallop (-)',
                'Pulmo - I : gerak dinding dada simetris, retraksi dinding dada (-/-)',
                'Pulmo - I : gerak dinding dada simetris, retraksi dinding dada (+/+)',
                'Pulmo - P: fremitus raba sama D/S, fremitus suara sama D/S',
                'Pulmo - P: Sonor/ Sonor',
                'Pulmo - A: Vesikuler (+/+), ronkhi (-/-), wheezing (-/-)',
                'Pulmo - A: Ronkhi (+/+)',
                'Pulmo - A: Wheezing (+/+)',
            ],
            abdomen: [
                'I: Distended (-)',
                'I: Distended (+)',
                'A: Bising Usus (+) normal',
                'P: Timpani',
                'P: Soepl, Hepar dan lien tidak teraba, nyeri tekan suprapubik (-)',
                'Nyeri ketok CVA (-)',
            ],
            extremities: [
                'Turgor kulit normal',
                'Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)',
                'Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)',
                'Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (+/+)',
            ],
        },
        pe: parsedSavedPe || {
            aicd: { a: false, i: false, c: false, d: false },
            headNeck: [],
            thorax: [],
            abdomen: [],
            extremities: [],
            extremitiesExtra: '',
        },
        regions: {
            exam_head_neck: @js(old('exam_head_neck', $detail?->exam_head_neck ?? '')),
            exam_thorax: @js(old('exam_thorax', $detail?->exam_thorax ?? '')),
            exam_abdomen: @js(old('exam_abdomen', $detail?->exam_abdomen ?? '')),
            exam_extremities: @js(old('exam_extremities', $detail?->exam_extremities ?? '')),
        },
        setTab(mode) {
            this.tab = mode;
            this.$nextTick(() => window.refreshLucideIcons && window.refreshLucideIcons());
        },
        generateAutoMrn() {
            const rnd = Math.floor(1000 + Math.random() * 9000);
            const el = document.getElementById('field_new_patient_mrn');
            if (el) {
                el.value = `RM-${new Date().getFullYear()}-${rnd}`;
            }
        },
        isItemChecked(group, item) {
            return Array.isArray(this.pe[group]) && this.pe[group].includes(item);
        },
        toggleAicd(flagKey) {
            this.pe.aicd[flagKey] = !this.pe.aicd[flagKey];
            this.syncRegionText('headNeck');
        },
        toggleRegionItem(group, item) {
            if (!Array.isArray(this.pe[group])) {
                this.pe[group] = [];
            }
            const idx = this.pe[group].indexOf(item);
            if (idx >= 0) {
                this.pe[group].splice(idx, 1);
            } else {
                if (group === 'extremities' && item.includes('Ekstremitas bawah:')) {
                    this.pe.extremities = this.pe.extremities.filter(x => !x.includes('Ekstremitas bawah:'));
                }
                if (group === 'thorax' && item.includes('retraksi dinding dada')) {
                    this.pe.thorax = this.pe.thorax.filter(x => !x.includes('retraksi dinding dada'));
                }
                if (group === 'abdomen' && item.startsWith('I: Distended')) {
                    this.pe.abdomen = this.pe.abdomen.filter(x => !x.startsWith('I: Distended'));
                }
                this.pe[group].push(item);
            }
            this.syncRegionText(group);
        },
        syncRegionText(group) {
            if (group === 'headNeck') {
                const aicdStr = `A/I/C/D: ${this.pe.aicd.a ? '+' : '-'}/${this.pe.aicd.i ? '+' : '-'}/${this.pe.aicd.c ? '+' : '-'}/${this.pe.aicd.d ? '+' : '-'}`;
                const positives = this.pe.headNeck.map(i => `${i} (+)` );
                const negatives = this.checklistCatalog.headNeck
                    .filter(i => !this.pe.headNeck.includes(i))
                    .map(i => `${i} (-)`);
                this.regions.exam_head_neck = [aicdStr, ...positives, ...negatives].join(', ');
            } else if (group === 'thorax') {
                this.regions.exam_thorax = this.pe.thorax.join('\n');
            } else if (group === 'abdomen') {
                this.regions.exam_abdomen = this.pe.abdomen.join('\n');
            } else if (group === 'extremities') {
                const lines = [...this.pe.extremities];
                if (this.pe.extremitiesExtra && this.pe.extremitiesExtra.trim() !== '') {
                    lines.push(this.pe.extremitiesExtra.trim());
                }
                this.regions.exam_extremities = lines.join('\n');
            }
        },
        applyNormalPhysicalExam() {
            this.pe.aicd = { a: false, i: false, c: false, d: false };
            this.pe.headNeck = [];
            this.pe.thorax = [
                'Cor : S1/S2 tunggal, murmur (-), gallop (-)',
                'Pulmo - I : gerak dinding dada simetris, retraksi dinding dada (-/-)',
                'Pulmo - P: fremitus raba sama D/S, fremitus suara sama D/S',
                'Pulmo - P: Sonor/ Sonor',
                'Pulmo - A: Vesikuler (+/+), ronkhi (-/-), wheezing (-/-)',
            ];
            this.pe.abdomen = [
                'I: Distended (-)',
                'A: Bising Usus (+) normal',
                'P: Timpani',
                'P: Soepl, Hepar dan lien tidak teraba, nyeri tekan suprapubik (-)',
                'Nyeri ketok CVA (-)',
            ];
            this.pe.extremities = [
                'Turgor kulit normal',
                'Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)',
                'Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)',
            ];
            this.syncRegionText('headNeck');
            this.syncRegionText('thorax');
            this.syncRegionText('abdomen');
            this.syncRegionText('extremities');
        },
        clearPhysicalExamChecklist() {
            this.pe = {
                aicd: { a: false, i: false, c: false, d: false },
                headNeck: [],
                thorax: [],
                abdomen: [],
                extremities: [],
                extremitiesExtra: '',
            };
            this.regions.exam_head_neck = '';
            this.regions.exam_thorax = '';
            this.regions.exam_abdomen = '';
            this.regions.exam_extremities = '';
        },
        getSampleCases() {
            return {
                case1: {
                    raw: `Anamnesis IPD 28/11
1. Nama: Tn. Hendra Wijaya (Fiktif)
2. Usia: 64 tahun
3. No RM: RM-2026-2811
4. Alamat: Jl. Melati No. 14
5. Agama: Islam
6. Pendidikan: SMA
7. Pekerjaan: jualan nasi goreng
8. Keluhan Utama: penurunan kesadaran
✓ onset: sore sekitar jam 5
✓ lokasi: -
✓ kualitas: pasien tampak mengantuk berat dan tidak nyambung saat diajak bicara
✓ kuantitas: terus-menerus sejak sore
✓ kronologi: waktu anak pulang kerja diberitahu cucunya kalau napas bunyi grok-grok dan demam tambah tinggi, ternyata penurunan kesadaran. Sebelumnya hari Kamis komunikasi masih bisa, hari Jumat diajak omong tidak nyambung. Awal mula Senin diare jam 3 subuh sampai maghrib, sebelumnya pasien suka jalan tapi tidak kuat dan keringat dingin, Selasa badan panas dan keringat dingin serta tidak bisa jalan, pasien jadi lemas tidak bisa duduk sendiri sejak Jumat pagi.
✓ faktor (-) belum membaik dengan istirahat di rumah
✓ faktor (+) demam tinggi dan asupan makan minum menurun
✓ gejala lainnya demam, napas grok-grok, riwayat diare, keringat dingin, lemas
9. Riwayat penyakit dahulu: riwayat stroke 2 kali kiri terus kanan, DM kontrol rutin, HT tinggi kontrol rutin, kolesterol
10. Riwayat RMS: stroke dirawat di RS sebelumnya, stroke ke-2 dikasih obat jalan saja
11. Riwayat penyakit keluarga: ibunya darah tinggi
12. Riwayat pengobatan: obat kontrol DM dan hipertensi
13. Riwayat alergi: disangkal
14. Riwayat sosial: jualan nasi goreng, rokok sehari 3 batang, kopi hitam 3 hari sekali, tidak konsumsi alkohol
15. Pemeriksaan fisik
- Keadaan umum: Tampak sakit berat, somnolen
- GCS: E3V3M5
- TTV
  1. TD: 160/95
  2. HR: 108
  3. RR: 26
  4. T: 38.7
  5. SpO2: 92
- Kepala / Leher
✓ Mukosa bibir kering
- Thorax
✓ Cor : S1/S2 tunggal, murmur (-), gallop (-)
- Pulmo
✓ I : gerak dinding dada simetris, retraksi dinding dada (+/+)
✓ P: fremitus raba sama D/S, fremitus suara sama D/S
✓ P: Sonor/ Sonor
✓ A: Ronkhi (+/+)
- Abdomen
✓ I: Distended (-)
✓ A: Bising Usus (+) normal
✓ P: Timpani
✓ P: Soepl, Hepar dan lien tidak teraba, nyeri tekan suprapubik (-)
✓ Nyeri ketok CVA (-)
- Ekstremitas
✓ Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
✓ Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
Dx Utama: Penurunan Kesadaran ec Suspek Sepsis Fokus Paru (Pneumonia Aspirasi) + Riwayat CVA Berulang
Dx Sekunder: DM Tipe 2; Hipertensi Stage II; Dislipidemia
Diagnosis (Pdx): Darah lengkap, GDS, Elektrolit, Ureum/Kreatinin, AGD, Kultur darah, Foto Toraks, CT Scan Kepala non-kontras
Terapi (Ptx): O2 NRM 10 lpm, posisi head up 30 derajat, IVFD NaCl 0.9% 20 tpm, Paracetamol infus 1 g jika T >= 38 C, antibiotik empiris sesuai protokol sepsis`,
                    anamnesis_type: 'Alloanamnesis',
                    gender: 'L',
                },
                case2: {
                    raw: `Anamnesis IPD
1. Nama: Tn. Rahmat Hidayat (Fiktif)
2. Usia: 52 tahun
3. No RM: RM-2026-2105
4. Alamat: Jl. Kenanga Blok C2
5. Agama: Islam
6. Pendidikan: SMP
7. Pekerjaan: cleaning service bagian lapangan
8. Keluhan Utama: sesak
○ onset: 1 minggu
○ lokasi: seluruh dada
○ kualitas: gabisa aktivitas
○ kuantitas: hanya sesak kalo buat tidur
○ kronologi: kontrol tanggal 21, ditawari HD tapi menolak dan dikasih obat seumur hidup tapi pulang dan badan tambah bengkak
○ faktor (-) waktu duduk lebih enak
○ faktor (+) kalo tiduran
○ gejala lainnya kaki gabisa ditekuk, sesak kalo mau tidur, scrotum bengkak, sesak tidak disertai nyeri, diare terus coklat sehari lebih dr 10 kali ampas sedikit banyak air, kencing sedikit hanya 5 detik sehari sekitar 5 kali dan sangat sedikit, kalo duduk gabisa berdiri, riwayat minum manis kyk es teh extrajoss seling air juga tapi, muntah sekali tadi malam tidak dilihat pasien
9. Riwayat penyakit dahulu: diabet obat puskes metformin, darah tinggi gaada hanya ada waktu RS
10. Riwayat RMS: 2 minggu kemarin opname
11. Riwayat peny keluarga: ibu diabet saja
12. Riwayat pengobatan: metformin
13. Riwayat alergi: disangkal
14. Riwayat sosial: bekerja sebagai cleaning service lapangan, riwayat sering konsumsi minuman manis kemasan
15. Pemeriksaan fisik
- Keadaan umum: Tampak sakit sedang-berat, sesak posisi setengah duduk
- GCS: 456
- TTV
  1. TD: 155/90
  2. HR: 96
  3. RR: 28
  4. T: 36.7
  5. SpO2: 93
- Kepala / Leher
✓ A/I/C/D: +/-/-/+
✓ Peningkatan JVP
- Thorax
✓ Cor : S1/S2 tunggal, murmur (-), gallop (-)
- Pulmo
✓ I : gerak dinding dada simetris, retraksi dinding dada (+/+)
✓ P: fremitus raba sama D/S, fremitus suara sama D/S
✓ P: Sonor/ Sonor
✓ A: Ronkhi (+/+)
- Abdomen
✓ I: Distended (+)
✓ A: Bising Usus (+) normal
✓ P: Soepl, Hepar dan lien tidak teraba, nyeri tekan suprapubik (-)
✓ Nyeri ketok CVA (-)
- Ekstremitas
○ Turgor kulit normal
○ Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
✓ Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (+/+)
scrotum bengkak
Dx Utama: CKD Stage V ec Nefropati Diabetikum dengan Sindrom Overload Cairan (Edema Paru & Edema Anasarka)
Dx Sekunder: DM Tipe 2; Diare Akut Dehidrasi Ringan-Sedang
Dx Komplikasi: Edema Skrotum & Oliguria
Diagnosis (Pdx): Darah lengkap, Ureum, Kreatinin, eGFR, Elektrolit, AGD, Albumin, GDS, Urinalisa, EKG, Foto Toraks
Terapi (Ptx): O2 nasal kanul 4 lpm posisi semifowler, restriksi cairan ketat, injeksi Furosemid IV sesuai respon klinis, koreksi asam-basa/elektrolit, edukasi ulang hemodialisis Cito`,
                    anamnesis_type: 'Autoanamnesis',
                    gender: 'L',
                },
                case3: {
                    raw: `Anamnesis IPD
1. Nama: Tn. Bambang Suryono (Fiktif)
2. Usia: 56 tahun
3. No RM: RM-2026-3309
4. Alamat: Pasar Baru No. 8
5. Agama: Islam
6. Pendidikan: SMA
7. Pekerjaan: potong ayam di pasar
8. Keluhan Utama: sesak
○ onset: sejak maghrib
○ lokasi: dada kiri
○ kualitas: sesak memberat disertai ngos-ngosan saat menyetir
○ kuantitas: memberat sejak malam hari
○ kronologi: sesak dari sebulan tapi dibiarin, ke dr umum seminggu terakhir batuk keluar darah segar encer katanya radang akut, sampai ke lambung katanya tukak, tidak pernah ke dr PD, batu ginjal kambuh juga terakhir keluar kota setir ngos-ngosan
○ faktor (-) istirahat duduk tenang
○ faktor (+) beraktivitas dan menyetir jarak jauh
○ gejala lainnya nyeri dada kiri tembus sampai belakang pinggang kiri, batuk bercak darah segar encer
9. Riwayat penyakit dahulu: minum amlodipin (hipertensi), riwayat batu ginjal, keluhan lambung/tukak
10. Riwayat RMS: belum pernah rawat inap penyakit dalam sebelumnya
11. Riwayat peny keluarga: disangkal
12. Riwayat pengobatan: amlodipin, obat klinik dokter umum
13. Riwayat alergi: disangkal
14. Riwayat sosial: rokok sehari 1 batang, alkohol saat muda saja, kopi hitam sehari sekali berhenti sejak sakit, tinggal berdua hanya dengan istri
15. Pemeriksaan fisik
- Keadaan umum: Tampak sakit sedang, compos mentis
- GCS: 456
- TTV
  1. TD: 148/92
  2. HR: 94
  3. RR: 24
  4. T: 37.1
  5. SpO2: 95
- Kepala / Leher
✓ A/I/C/D: -/-/-/-
- Thorax
✓ Cor : S1/S2 tunggal, murmur (-), gallop (-)
- Pulmo
✓ I : gerak dinding dada simetris, retraksi dinding dada (-/-)
✓ P: fremitus raba sama D/S, fremitus suara sama D/S
✓ P: Sonor/ Sonor
✓ A: Vesikuler (+/+), ronkhi (-/-), wheezing (-/-)
- Abdomen
✓ I: Distended (-)
✓ A: Bising Usus (+) normal
✓ P: Timpani
✓ P: Soepl, Hepar dan lien tidak teraba, nyeri tekan suprapubik (-)
✓ Nyeri ketok CVA (-)
- Ekstremitas
✓ Turgor kulit normal
✓ Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
✓ Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
Dx Utama: Hemoptisis ec Suspek TB Paru / Bronkiektasis dd Massa Paru + Dyspnea
Dx Sekunder: Hipertensi; Nefrolitiasis; Sindrom Dispepsia
Diagnosis (Pdx): Darah lengkap, Faal hemostasis, Ureum/Kreatinin, TCM Sputum BTA, Foto Toraks PA, EKG 12 sadapan, USG Urologi
Terapi (Ptx): O2 nasal kanul bila SpO2 < 94%, Asam traneksamat IV 3x500 mg, Omeprazole IV 2x40 mg, lanjut Amlodipin 1x5 mg PO`,
                    anamnesis_type: 'Autoanamnesis',
                    gender: 'L',
                }
            };
        },
        loadSampleCaseText(key) {
            const sample = this.getSampleCases()[key];
            if (!sample) return;
            this.rawNotesText = sample.raw;
            this.notesParseMessage = 'Contoh catatan berhasil dimuat. Klik tombol di bawah untuk memetakan ke form atau langsung proses AI.';
            this.notesParseError = false;
        },
        fillPresetCase(key) {
            const sample = this.getSampleCases()[key];
            if (!sample) return;
            this.rawNotesText = sample.raw;
            this.parseRawNotes(false, sample.anamnesis_type, sample.gender);
        },
        parseRawNotes(autoSubmitAi = false, anamnesisOverride = null, genderOverride = null) {
            if (!this.rawNotesText || this.rawNotesText.trim() === '') {
                this.notesParseError = true;
                this.notesParseMessage = 'Silakan tempel teks catatan Anamnesis IPD terlebih dahulu.';
                return;
            }
            this.parsingNotes = true;
            this.notesParseError = false;
            this.notesParseMessage = '';

            fetch(config.parseNotesUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': config.csrfToken,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ raw_notes: this.rawNotesText }),
            })
                .then(r => r.json())
                .then(data => {
                    this.parsingNotes = false;
                    if (!data.ok) {
                        this.notesParseError = true;
                        this.notesParseMessage = data.message || 'Gagal memetakan catatan.';
                        return;
                    }
                    const fields = data.fields || {};
                    if (anamnesisOverride && !fields.anamnesis_type) {
                        fields.anamnesis_type = anamnesisOverride;
                    }
                    if (genderOverride && !fields.gender) {
                        fields.gender = genderOverride;
                    }
                    this.populateFormFields(fields);
                    if (!document.getElementById('field_new_patient_mrn')?.value) {
                        this.generateAutoMrn();
                    }
                    if (!document.getElementById('field_new_patient_name')?.value) {
                        document.getElementById('field_new_patient_name').value = 'Pasien Anamnesis IPD';
                    }

                    this.tab = 'manual';
                    window.showToast?.({
                        type: 'success',
                        title: 'Catatan Dipetakan',
                        message: 'Seluruh poin Anamnesis IPD berhasil dimasukkan ke kolom SOAP.',
                    });

                    if (autoSubmitAi) {
                        this.$nextTick(() => {
                            if (this.$refs.submitActionInput) {
                                this.$refs.submitActionInput.value = 'process_ai';
                            }
                            window.showLoading?.({
                                title: 'Sedang Menyimpan & Menyusun Narasi Antigravity AI...',
                                message: 'Catatan Anamnesis IPD sedang dikirim ke Antigravity AI untuk disusun menjadi narasi Morning Report.',
                                steps: [
                                    'Memetakan & menyimpan catatan SOAP',
                                    'Menyusun narasi medis dengan Antigravity AI',
                                    'Membuka halaman review hasil AI',
                                ],
                            });
                            this.$refs.manualSoapForm?.submit();
                        });
                    }
                })
                .catch(() => {
                    this.parsingNotes = false;
                    this.notesParseError = true;
                    this.notesParseMessage = 'Gagal menghubungi server untuk memetakan catatan.';
                });
        },
        handleFileSelect(e) {
            const file = e.target.files[0];
            if (file) this.prepareFile(file);
        },
        handleDrop(e) {
            this.dragging = false;
            const file = e.dataTransfer.files[0];
            if (file) {
                if (typeof DataTransfer !== 'undefined' && this.$refs.ocrInput) {
                    const dt = new DataTransfer();
                    dt.items.add(file);
                    this.$refs.ocrInput.files = dt.files;
                }
                this.prepareFile(file);
            }
        },
        prepareFile(file) {
            const allowed = ['image/jpeg', 'image/png', 'application/pdf'];
            const maxBytes = config.maxUploadMb * 1024 * 1024;
            if (!allowed.includes(file.type) && !/\.(jpg|jpeg|png|pdf)$/i.test(file.name)) {
                this.ocrError = true;
                this.ocrMessage = 'Format file tidak didukung. Gunakan JPG, JPEG, PNG, atau PDF.';
                return;
            }
            if (file.size > maxBytes) {
                this.ocrError = true;
                this.ocrMessage = `Ukuran file melebihi batas maksimal ${config.maxUploadMb} MB.`;
                return;
            }
            this.selectedFile = file;
            this.ocrMessage = '';
            this.ocrError = false;
            this.progress = 0;
            this.isImagePreview = file.type.startsWith('image/');
            if (this.previewUrl) URL.revokeObjectURL(this.previewUrl);
            this.previewUrl = URL.createObjectURL(file);

            this.submitOcrAutoGenerate();
        },
        submitOcrAutoGenerate() {
            if (!this.selectedFile || !this.$refs.ocrAutoForm) return;
            this.uploading = true;

            window.showLoading?.({
                title: 'Sedang Mengekstrak & Menyusun Narasi AI...',
                message: 'Antigravity AI sedang membaca formulir / screenshot catatan SOAP yang Anda unggah dan langsung menyusun narasi Morning Report.',
                steps: [
                    'Mengunggah & membaca dokumen SOAP (OCR / Vision)',
                    'Mengekstrak data Anamnesis IPD & S-O-A-P',
                    'Menyusun narasi Morning Report dengan Antigravity AI',
                ],
            });

            setTimeout(() => {
                this.$refs.ocrAutoForm?.submit();
            }, 150);
        },
        populateFormFields(fields) {
            const map = [
                'anamnesis_type', 'chief_complaint',
                'complaint_onset', 'complaint_location', 'complaint_quality', 'complaint_quantity',
                'complaint_chronology', 'aggravating_factors', 'relieving_factors', 'associated_symptoms',
                'history_of_present_illness', 'past_medical_history', 'hospitalization_history',
                'family_history', 'medication_history', 'allergy_history', 'social_history',
                'general_condition', 'gcs', 'blood_pressure', 'heart_rate', 'temperature',
                'respiratory_rate', 'oxygen_saturation', 'physical_examination',
                'exam_head_neck', 'exam_thorax', 'exam_abdomen', 'exam_extremities',
                'supporting_examination', 'lab_blood', 'lab_urine', 'ekg_findings', 'cxr_findings',
                'diagnosis', 'secondary_diagnoses', 'complication_diagnoses', 'differential_diagnosis',
                'medical_problems', 'diagnostic_plan', 'therapy', 'medication_plan', 'monitoring_plan',
                'education', 'follow_up_plan', 'department', 'exam_date'
            ];
            map.forEach((key) => {
                const el = document.getElementById('field_' + key);
                if (el && fields[key] !== undefined && fields[key] !== null && fields[key] !== '') {
                    el.value = fields[key];
                }
            });

            ['exam_head_neck', 'exam_thorax', 'exam_abdomen', 'exam_extremities'].forEach((rKey) => {
                if (fields[rKey]) {
                    this.regions[rKey] = fields[rKey];
                }
            });

            if (fields.patient_name || fields.medical_record_number || fields.occupation || fields.age || fields.religion || fields.education_level) {
                this.patientMode = 'new';
                if (fields.patient_name) document.getElementById('field_new_patient_name').value = fields.patient_name;
                if (fields.medical_record_number) document.getElementById('field_new_patient_mrn').value = fields.medical_record_number;
                if (fields.gender) document.getElementById('field_new_patient_gender').value = fields.gender;
                if (fields.age) document.getElementById('field_new_patient_age').value = fields.age;
                if (fields.address) document.getElementById('field_new_patient_address').value = fields.address;
                if (fields.religion) document.getElementById('field_new_patient_religion').value = fields.religion;
                if (fields.education_level) document.getElementById('field_new_patient_education').value = fields.education_level;
                if (fields.occupation) document.getElementById('field_new_patient_occupation').value = fields.occupation;
            }
        },
        formatBytes(bytes) {
            if (!bytes) return '0 B';
            const kb = bytes / 1024;
            return kb > 1024 ? (kb / 1024).toFixed(2) + ' MB' : kb.toFixed(1) + ' KB';
        }
    };
}
</script>
