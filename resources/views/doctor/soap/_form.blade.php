@php
    $detail = $soapRecord?->detail;
    $isCreate = $soapRecord === null;
    $existingPatientId = old('patient_id', $soapRecord?->patient_id ?? $patients->first()?->id);
    $initialPatientMode = old('patient_mode', $patients->isEmpty() ? 'new' : 'existing');
    $startMethod = $isCreate ? old('input_method', $initialMethod ?? 'manual') : 'manual';
@endphp

<div x-data="soapFormManager({
    initialTab: '{{ $startMethod }}',
    patientMode: '{{ $initialPatientMode }}',
    maxUploadMb: {{ $maxUploadMb }},
    extractUrl: '{{ route('doctor.soap.extract-ocr') }}',
    csrfToken: '{{ csrf_token() }}'
})" class="space-y-6">

    @if($isCreate)
        {{-- Tab Switcher: Manual vs Upload Formulir SOAP (OCR) --}}
        <div class="saas-card p-2 inline-flex flex-wrap gap-2">
            <button type="button" @click="setTab('manual')"
                    :class="tab === 'manual' ? 'bg-[#2563EB] text-white' : 'text-slate-600 hover:bg-slate-50'"
                    class="px-4 py-2 rounded-[10px] text-sm font-semibold inline-flex items-center gap-2 transition-colors cursor-pointer">
                <i data-lucide="file-pen-line" class="w-4 h-4"></i> A. Input Manual SOAP
            </button>
            <button type="button" @click="setTab('ocr')"
                    :class="tab === 'ocr' ? 'bg-[#2563EB] text-white' : 'text-slate-600 hover:bg-slate-50'"
                    class="px-4 py-2 rounded-[10px] text-sm font-semibold inline-flex items-center gap-2 transition-colors cursor-pointer">
                <i data-lucide="scan-text" class="w-4 h-4"></i> B. Upload Formulir SOAP (OCR / AI Vision)
            </button>
        </div>

        {{-- Panel Upload OCR (Langsung ekstrak & generate narasi AI tanpa form manual di bawah) --}}
        <div x-show="tab === 'ocr'" x-cloak>
            <x-card title="Upload Formulir SOAP (JPG, JPEG, PNG, PDF)" subtitle="Unggah formulir SOAP — sistem otomatis mengekstrak data dan langsung meng-generate narasi Morning Report untuk direview">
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
                                <p class="text-sm font-semibold text-[#1E293B]">Seret & lepas file formulir SOAP di sini</p>
                                <p class="text-xs text-slate-500 mt-1">Begitu file dipilih, sistem langsung mengekstrak & menyusun narasi AI</p>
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
                                        Sedang memproses formulir ke AI secara otomatis...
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
                                    <p class="text-xs">Preview dokumen formulir SOAP akan muncul di sini</p>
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
    <form method="POST" action="{{ $actionUrl }}" enctype="multipart/form-data"
          @if($isCreate) x-show="tab === 'manual'" x-cloak @endif
          class="space-y-6">
        @csrf
        @if($httpMethod === 'PUT')
            @method('PUT')
        @endif

        <input type="hidden" name="input_method" :value="tab">
        <input type="hidden" name="ocr_temp_path" x-model="ocrMeta.temp_path">
        <input type="hidden" name="ocr_original_name" x-model="ocrMeta.original_name">
        <input type="hidden" name="ocr_mime_type" x-model="ocrMeta.mime_type">
        <input type="hidden" name="ocr_file_size" x-model="ocrMeta.file_size">
        <input type="hidden" name="ocr_raw_text" x-model="ocrMeta.raw_text">

        {{-- Identitas Pasien --}}
        <x-card title="1. Identitas Pasien & Kunjungan" subtitle="Pilih pasien terdaftar atau daftarkan pasien baru (data fiktif/uji)">
            <div class="mb-4 flex flex-wrap gap-3">
                <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
                    <input type="radio" name="patient_mode" value="existing" x-model="patientMode" class="text-[#2563EB]">
                    <span class="font-medium">Pilih Pasien Terdaftar</span>
                </label>
                <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
                    <input type="radio" name="patient_mode" value="new" x-model="patientMode" class="text-[#2563EB]">
                    <span class="font-medium">Input Pasien Baru</span>
                </label>
            </div>

            <div x-show="patientMode === 'existing'" class="mb-4">
                <label class="saas-label">Pasien *</label>
                <select name="patient_id" class="saas-input">
                    <option value="">-- Pilih Pasien --</option>
                    @foreach($patients as $p)
                        <option value="{{ $p->id }}" @selected($existingPatientId == $p->id)>
                            {{ $p->medical_record_number }} — {{ $p->full_name }} ({{ $p->gender_label }}, {{ $p->computed_age ?? '-' }} thn)
                        </option>
                    @endforeach
                </select>
            </div>

            <div x-show="patientMode === 'new'" x-cloak class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4 mb-4 p-4 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0]">
                <div class="lg:col-span-2">
                    <label class="saas-label">Nama Pasien *</label>
                    <input type="text" name="new_patient_name" id="field_new_patient_name" value="{{ old('new_patient_name') }}" class="saas-input" placeholder="Nama lengkap pasien">
                </div>
                <div>
                    <label class="saas-label">Nomor Rekam Medis *</label>
                    <input type="text" name="new_patient_mrn" id="field_new_patient_mrn" value="{{ old('new_patient_mrn') }}" class="saas-input" placeholder="RM-2026-XXXX">
                </div>
                <div>
                    <label class="saas-label">Jenis Kelamin *</label>
                    <select name="new_patient_gender" id="field_new_patient_gender" class="saas-input">
                        <option value="L" @selected(old('new_patient_gender') === 'L')>Laki-laki</option>
                        <option value="P" @selected(old('new_patient_gender') === 'P')>Perempuan</option>
                    </select>
                </div>
                <div>
                    <label class="saas-label">Umur (Tahun)</label>
                    <input type="number" name="new_patient_age" id="field_new_patient_age" value="{{ old('new_patient_age') }}" min="0" max="130" class="saas-input" placeholder="45">
                </div>
                <div>
                    <label class="saas-label">Tanggal Lahir (Opsional)</label>
                    <input type="date" name="new_patient_dob" value="{{ old('new_patient_dob') }}" class="saas-input">
                </div>
                <div class="lg:col-span-2">
                    <label class="saas-label">Pekerjaan</label>
                    <input type="text" name="new_patient_occupation" id="field_new_patient_occupation" value="{{ old('new_patient_occupation') }}" class="saas-input" placeholder="Penjual / Wiraswasta / IRT">
                </div>
                <div class="lg:col-span-2">
                    <label class="saas-label">Alamat</label>
                    <input type="text" name="new_patient_address" id="field_new_patient_address" value="{{ old('new_patient_address') }}" class="saas-input" placeholder="Jl. ...">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="saas-label">Tanggal Pemeriksaan *</label>
                    <input type="date" name="exam_date" id="field_exam_date"
                           value="{{ old('exam_date', $soapRecord?->exam_date?->format('Y-m-d') ?? now()->format('Y-m-d')) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Ruangan / Unit Pelayanan *</label>
                    <input type="text" name="department" id="field_department"
                           value="{{ old('department', $soapRecord?->department ?? $doctor->department) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Dokter Penanggung Jawab</label>
                    <input type="text" value="{{ $doctor->full_name_with_title }}" disabled class="saas-input bg-slate-50 text-slate-500">
                </div>
            </div>
        </x-card>

        {{-- Subjective (S) --}}
        <x-card title="2. Subjective (S)" subtitle="Anamnesis dan riwayat klinis pasien">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="saas-label">Jenis Anamnesis</label>
                    <select name="anamnesis_type" id="field_anamnesis_type" class="saas-input">
                        <option value="Autoanamnesis" @selected(old('anamnesis_type', $detail?->anamnesis_type ?? 'Autoanamnesis') === 'Autoanamnesis')>Autoanamnesis</option>
                        <option value="Alloanamnesis" @selected(old('anamnesis_type', $detail?->anamnesis_type) === 'Alloanamnesis')>Alloanamnesis</option>
                        <option value="Auto & Alloanamnesis" @selected(old('anamnesis_type', $detail?->anamnesis_type) === 'Auto & Alloanamnesis')>Auto &amp; Alloanamnesis</option>
                    </select>
                </div>
                <div>
                    <label class="saas-label">Keluhan Utama</label>
                    <input type="text" name="chief_complaint" id="field_chief_complaint" value="{{ old('chief_complaint', $detail?->chief_complaint) }}" class="saas-input" placeholder="Mis. Lemas seluruh badan">
                </div>
                <div class="md:col-span-2">
                    <label class="saas-label">Riwayat Penyakit Sekarang (RPS)</label>
                    <textarea name="history_of_present_illness" id="field_history_of_present_illness" rows="3" class="saas-input">{{ old('history_of_present_illness', $detail?->history_of_present_illness) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Riwayat Penyakit Dahulu (RPD)</label>
                    <textarea name="past_medical_history" id="field_past_medical_history" rows="2" class="saas-input">{{ old('past_medical_history', $detail?->past_medical_history) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Riwayat Penyakit Keluarga (RPK)</label>
                    <textarea name="family_history" id="field_family_history" rows="2" class="saas-input">{{ old('family_history', $detail?->family_history) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Riwayat Pengobatan (RPO)</label>
                    <textarea name="medication_history" id="field_medication_history" rows="2" class="saas-input">{{ old('medication_history', $detail?->medication_history) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Riwayat Alergi</label>
                    <input type="text" name="allergy_history" id="field_allergy_history" value="{{ old('allergy_history', $detail?->allergy_history) }}" class="saas-input" placeholder="Disangkal / Alergi ...">
                </div>
                <div class="md:col-span-2">
                    <label class="saas-label">Riwayat Sosial</label>
                    <textarea name="social_history" id="field_social_history" rows="2" class="saas-input" placeholder="Merokok (-), alkohol (-), pekerjaan & lingkungan tempat tinggal...">{{ old('social_history', $detail?->social_history) }}</textarea>
                </div>
            </div>
        </x-card>

        {{-- Objective (O) --}}
        <x-card title="3. Objective (O)" subtitle="Keadaan umum, TTV, pemeriksaan fisik per regio, dan penunjang">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="saas-label">Keadaan Umum</label>
                    <input type="text" name="general_condition" id="field_general_condition" value="{{ old('general_condition', $detail?->general_condition) }}" placeholder="Mis. Lemah / Baik / Tampak sakit sedang" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">GCS</label>
                    <input type="text" name="gcs" id="field_gcs" value="{{ old('gcs', $detail?->gcs) }}" placeholder="Mis. 456" class="saas-input">
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 mb-4">
                <div>
                    <label class="saas-label">Tekanan Darah</label>
                    <input type="text" name="blood_pressure" id="field_blood_pressure" value="{{ old('blood_pressure', $detail?->blood_pressure) }}" placeholder="120/80" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Nadi (x/mnt)</label>
                    <input type="text" name="heart_rate" id="field_heart_rate" value="{{ old('heart_rate', $detail?->heart_rate) }}" placeholder="84" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Suhu (°C)</label>
                    <input type="text" name="temperature" id="field_temperature" value="{{ old('temperature', $detail?->temperature) }}" placeholder="36.8" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Resp. Rate (x/mnt)</label>
                    <input type="text" name="respiratory_rate" id="field_respiratory_rate" value="{{ old('respiratory_rate', $detail?->respiratory_rate) }}" placeholder="20" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">SpO2 (%)</label>
                    <input type="text" name="oxygen_saturation" id="field_oxygen_saturation" value="{{ old('oxygen_saturation', $detail?->oxygen_saturation) }}" placeholder="98" class="saas-input">
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                <div>
                    <label class="saas-label">Kepala / Leher</label>
                    <textarea name="exam_head_neck" id="field_exam_head_neck" rows="3" class="saas-input" placeholder="A/I/C/D: -/-/-/-, Pembesaran tiroid (-), Deviasi trakea (-)">{{ old('exam_head_neck', $detail?->exam_head_neck) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Thorax (Cor &amp; Pulmo)</label>
                    <textarea name="exam_thorax" id="field_exam_thorax" rows="3" class="saas-input" placeholder="Cor: S1/S2 tunggal, murmur (-), gallop (-)&#10;Pulmo: Vesikuler +/+, Rhonchi -/-, Wheezing -/-">{{ old('exam_thorax', $detail?->exam_thorax) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Abdomen</label>
                    <textarea name="exam_abdomen" id="field_exam_abdomen" rows="3" class="saas-input" placeholder="I: Distended (-), simetris (+)&#10;A: Bising usus (+) normal&#10;P/P: Nyeri tekan (-)">{{ old('exam_abdomen', $detail?->exam_abdomen) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Ekstremitas</label>
                    <textarea name="exam_extremities" id="field_exam_extremities" rows="3" class="saas-input" placeholder="Akral hangat kering merah, CRT <2 detik, edema (-/-)">{{ old('exam_extremities', $detail?->exam_extremities) }}</textarea>
                </div>
                <div class="md:col-span-2">
                    <label class="saas-label">Ringkasan Pemeriksaan Fisik Tambahan (Opsional)</label>
                    <textarea name="physical_examination" id="field_physical_examination" rows="2" class="saas-input">{{ old('physical_examination', $detail?->physical_examination) }}</textarea>
                </div>
            </div>

            <div class="pt-4 border-t border-[#E2E8F0] grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="saas-label">Hasil Lab Darah Lengkap &amp; Kimia Darah</label>
                    <textarea name="lab_blood" id="field_lab_blood" rows="3" class="saas-input" placeholder="Darah Lengkap & Kimia Darah + Kesan...">{{ old('lab_blood', $detail?->lab_blood) }}</textarea>
                    <label class="mt-2 block text-[11px] text-slate-500">Upload Foto Tabel Lab Darah (JPG/PNG, opsional)</label>
                    <input type="file" name="lab_blood_image" accept=".jpg,.jpeg,.png" class="saas-input text-xs mt-1">
                </div>
                <div>
                    <label class="saas-label">Hasil Lab Urinalisa</label>
                    <textarea name="lab_urine" id="field_lab_urine" rows="3" class="saas-input" placeholder="Urinalisa lengkap + Kesan...">{{ old('lab_urine', $detail?->lab_urine) }}</textarea>
                    <label class="mt-2 block text-[11px] text-slate-500">Upload Foto Tabel Urinalisa (JPG/PNG, opsional)</label>
                    <input type="file" name="lab_urine_image" accept=".jpg,.jpeg,.png" class="saas-input text-xs mt-1">
                </div>
                <div>
                    <label class="saas-label">Interpretasi EKG IGD (Slide 8 pada Template Lengkap 15 Slide)</label>
                    <textarea name="ekg_findings" id="field_ekg_findings" rows="3" class="saas-input" placeholder="HR, Rhythm, Axis, Gelombang P, PR, QRS, QTc, ST-T...">{{ old('ekg_findings', $detail?->ekg_findings) }}</textarea>
                    <label class="mt-2 block text-[11px] text-slate-500">Upload Gambar EKG (JPG/PNG, opsional)</label>
                    <input type="file" name="ekg_image" accept=".jpg,.jpeg,.png" class="saas-input text-xs mt-1">
                </div>
                <div>
                    <label class="saas-label">Interpretasi CXR / Rontgen Toraks IGD (Slide 9 pada Template Lengkap 15 Slide)</label>
                    <textarea name="cxr_findings" id="field_cxr_findings" rows="3" class="saas-input" placeholder="Airway, Bone, Cor, Diaphragm, Pulmo, Sinus, Kesan...">{{ old('cxr_findings', $detail?->cxr_findings) }}</textarea>
                    <label class="mt-2 block text-[11px] text-slate-500">Upload Gambar CXR (JPG/PNG, opsional)</label>
                    <input type="file" name="cxr_image" accept=".jpg,.jpeg,.png" class="saas-input text-xs mt-1">
                </div>
                <div class="md:col-span-2">
                    <label class="saas-label">Catatan Penunjang Lainnya</label>
                    <textarea name="supporting_examination" id="field_supporting_examination" rows="2" class="saas-input">{{ old('supporting_examination', $detail?->supporting_examination) }}</textarea>
                </div>
            </div>
        </x-card>

        {{-- Assessment (A) --}}
        <x-card title="4. Assessment (A) &amp; Daftar Masalah" subtitle="Diagnosis utama, sekunder, komplikasi, dan problem list">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                <div>
                    <label class="saas-label">Dx Utama</label>
                    <textarea name="diagnosis" id="field_diagnosis" rows="2" class="saas-input" placeholder="Mis. DM Hiperglikemia">{{ old('diagnosis', $detail?->diagnosis) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Dx Sekunder (pisahkan dengan baris baru)</label>
                    <textarea name="secondary_diagnoses" id="field_secondary_diagnoses" rows="2" class="saas-input" placeholder="ISK&#10;Hipokalemia&#10;Hiponatremia">{{ old('secondary_diagnoses', $detail?->secondary_diagnoses) }}</textarea>
                </div>
                <div>
                    <label class="saas-label">Dx Komplikasi (Slide 14 Template Lengkap)</label>
                    <textarea name="complication_diagnoses" id="field_complication_diagnoses" rows="2" class="saas-input" placeholder="Mis. Tinea corporis">{{ old('complication_diagnoses', $detail?->complication_diagnoses) }}</textarea>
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

        {{-- Planning (P) --}}
        <x-card title="5. Planning (P)" subtitle="Diagnosis (Pdx), Terapi (Ptx), Monitoring (Pmx), dan Edukasi">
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
                    <textarea name="monitoring_plan" id="field_monitoring_plan" rows="3" class="saas-input" placeholder="TD, Nadi, Napas, Status mental, Asupan cairan & urin...">{{ old('monitoring_plan', $detail?->monitoring_plan) }}</textarea>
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
            <x-card title="6. Pilihan Template PowerPoint Morning Report" subtitle="Pilih format slide PPTX yang ingin digunakan untuk kasus ini (Template 1: 15 Slide Lengkap atau Template 2: 12 Slide Standar)">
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
                <button type="submit" name="action" value="draft" class="btn-secondary">
                    <i data-lucide="save" class="w-4 h-4"></i> Simpan Sebagai Draft
                </button>
                <button type="submit" name="action" value="process_ai"
                        data-loading-title="Sedang Menyimpan & Menyusun Narasi AI..."
                        data-loading-message="Data SOAP sedang disimpan dan dikirim ke AI untuk disusun menjadi narasi Morning Report."
                        data-loading-steps="Menyimpan data SOAP|Menyusun narasi medis dengan AI|Membuka halaman review hasil AI"
                        class="btn-primary">
                    <i data-lucide="sparkles" class="w-4 h-4"></i> Simpan & Proses Narasi AI
                </button>
            </div>
        </div>
    </form>
</div>

<script>
function soapFormManager(config) {
    return {
        tab: config.initialTab || 'manual',
        patientMode: config.patientMode || 'existing',
        dragging: false,
        selectedFile: null,
        previewUrl: null,
        isImagePreview: false,
        uploading: false,
        progress: 0,
        ocrMessage: '',
        ocrError: false,
        ocrMeta: {
            temp_path: '',
            original_name: '',
            mime_type: '',
            file_size: '',
            raw_text: '',
        },
        setTab(mode) {
            this.tab = mode;
            this.$nextTick(() => window.refreshLucideIcons && window.refreshLucideIcons());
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
                message: 'AI sedang membaca formulir SOAP yang Anda unggah dan langsung menyusun narasi Morning Report.',
                steps: [
                    'Mengunggah & membaca formulir SOAP (OCR)',
                    'Mengekstrak data klinis S-O-A-P',
                    'Menyusun narasi Morning Report dengan AI',
                ],
            });

            setTimeout(() => {
                this.$refs.ocrAutoForm?.submit();
            }, 150);
        },
        extractWithAi() {
            if (!this.selectedFile) return;
            this.uploading = true;
            this.progress = 10;
            this.ocrMessage = '';
            this.ocrError = false;

            const formData = new FormData();
            formData.append('soap_document', this.selectedFile);

            const xhr = new XMLHttpRequest();
            xhr.open('POST', config.extractUrl, true);
            xhr.setRequestHeader('X-CSRF-TOKEN', config.csrfToken);
            xhr.setRequestHeader('Accept', 'application/json');

            xhr.upload.onprogress = (ev) => {
                if (ev.lengthComputable) {
                    this.progress = Math.min(85, Math.round((ev.loaded / ev.total) * 85));
                }
            };

            xhr.onload = () => {
                this.uploading = false;
                this.progress = 100;
                try {
                    const data = JSON.parse(xhr.responseText);
                    if (xhr.status >= 200 && xhr.status < 300 && data.ok) {
                        this.populateFormFields(data.fields || {});
                        this.ocrMeta = {
                            temp_path: data.attachment?.temp_path || '',
                            original_name: data.attachment?.original_name || '',
                            mime_type: data.attachment?.mime_type || '',
                            file_size: data.attachment?.file_size || '',
                            raw_text: data.raw_text || '',
                        };
                        this.ocrError = false;
                        this.ocrMessage = data.message || 'Ekstraksi berhasil. Periksa dan koreksi data di bawah.';
                    } else {
                        this.ocrError = true;
                        this.ocrMessage = data.message || 'Gagal mengekstrak formulir.';
                    }
                } catch {
                    this.ocrError = true;
                    this.ocrMessage = 'Respons server tidak valid saat ekstraksi OCR.';
                }
            };

            xhr.onerror = () => {
                this.uploading = false;
                this.ocrError = true;
                this.ocrMessage = 'Koneksi gagal saat mengunggah dokumen.';
            };

            xhr.send(formData);
        },
        populateFormFields(fields) {
            const map = [
                'chief_complaint', 'history_of_present_illness', 'past_medical_history', 'family_history',
                'medication_history', 'allergy_history', 'social_history', 'general_condition', 'gcs',
                'blood_pressure', 'heart_rate', 'temperature', 'respiratory_rate', 'oxygen_saturation',
                'physical_examination', 'exam_head_neck', 'exam_thorax', 'exam_abdomen', 'exam_extremities',
                'supporting_examination', 'lab_blood', 'lab_urine', 'ekg_findings', 'cxr_findings',
                'diagnosis', 'secondary_diagnoses', 'complication_diagnoses', 'differential_diagnosis',
                'medical_problems', 'diagnostic_plan', 'therapy', 'medication_plan', 'monitoring_plan',
                'education', 'follow_up_plan', 'department', 'exam_date'
            ];
            map.forEach((key) => {
                const el = document.getElementById('field_' + key);
                if (el && fields[key]) {
                    el.value = fields[key];
                }
            });

            if (fields.patient_name || fields.medical_record_number) {
                this.patientMode = 'new';
                if (fields.patient_name) document.getElementById('field_new_patient_name').value = fields.patient_name;
                if (fields.medical_record_number) document.getElementById('field_new_patient_mrn').value = fields.medical_record_number;
                if (fields.gender) document.getElementById('field_new_patient_gender').value = fields.gender;
                if (fields.age) document.getElementById('field_new_patient_age').value = fields.age;
                if (fields.address) document.getElementById('field_new_patient_address').value = fields.address;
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
