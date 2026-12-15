@php
    $detail = $soapRecord?->detail;
    $mr = $detail?->morning_report_structured_json ?? [];
    $isCreate = $soapRecord === null;
    $existingPatientId = old('patient_id', $soapRecord?->patient_id ?? $patients->first()?->id);
    $initialPatientMode = old('patient_mode', $isCreate ? 'new' : ($patients->isEmpty() ? 'new' : 'existing'));
    $startMethod = $isCreate ? old('input_method', $initialMethod ?? 'manual') : 'manual';
    $savedChecklist = old('physical_exam_checklist', $detail?->physical_exam_checklist ? json_encode($detail->physical_exam_checklist) : '');
    $hasLabInitial = (bool) ($detail?->lab_blood || $detail?->lab_urine || $detail?->ekg_findings || $detail?->cxr_findings || $detail?->supporting_examination || ($mr['lab_chemistry_summary'] ?? null) || ($mr['lab_blood_impression'] ?? null) || ($mr['lab_urine_impression'] ?? null));
    $hasExtraApInitial = (bool) ($detail?->complication_diagnoses || $detail?->differential_diagnosis || $detail?->temporary_problem_list || $detail?->permanent_problem_list || $detail?->monitoring_plan || $detail?->education || $detail?->follow_up_plan || ($mr['dx_secondary_1']['name'] ?? null) || ($mr['dx_complication']['name'] ?? null));
    $templateList = $templates ?? collect();
    $templateExamSlotMap = $templateList->mapWithKeys(fn ($tpl): array => [
        (string) $tpl->id => ($tpl->slide_count >= 15 || str_contains((string) $tpl->file_path, '15')),
    ])->all();
    $activeTemplateId = (string) old('preferred_ppt_template_id', ($selectedTemplate?->id ?? $selectedTemplateId ?? $templateList->firstWhere('is_active', true)?->id ?? $templateList->first()?->id ?? ''));
    $buildDxInitial = static function (string $key, array $fallback = []) use ($mr): array {
        $saved = is_array($mr[$key] ?? null) ? $mr[$key] : [];

        return [
            'name' => (string) old("morning_report_structured.{$key}.name", $saved['name'] ?? ($fallback['name'] ?? '')),
            'pdx' => (string) old("morning_report_structured.{$key}.pdx", $saved['pdx'] ?? ($fallback['pdx'] ?? '')),
            'ptx' => (string) old("morning_report_structured.{$key}.ptx", $saved['ptx'] ?? ($fallback['ptx'] ?? '')),
            'pmx' => (string) old("morning_report_structured.{$key}.pmx", $saved['pmx'] ?? ($fallback['pmx'] ?? '')),
            'education' => (string) old("morning_report_structured.{$key}.education", $saved['education'] ?? ($fallback['education'] ?? '')),
        ];
    };
    $initialAp = [
        'temporary_problem_list' => (string) old('temporary_problem_list', $detail?->temporary_problem_list ?? ($mr['temporary_problem_list'] ?? '')),
        'permanent_problem_list' => (string) old('permanent_problem_list', $detail?->permanent_problem_list ?? ($mr['permanent_problem_list'] ?? '')),
        'diagnosis' => (string) old('diagnosis', $detail?->diagnosis ?? ($mr['dx_primary']['name'] ?? '')),
        'diagnostic_plan' => (string) old('diagnostic_plan', $detail?->diagnostic_plan ?? ($mr['dx_primary']['pdx'] ?? '')),
        'therapy' => (string) old('therapy', $detail?->therapy ?? ($mr['dx_primary']['ptx'] ?? '')),
        'monitoring_plan' => (string) old('monitoring_plan', $detail?->monitoring_plan ?? ($mr['dx_primary']['pmx'] ?? '')),
        'education' => (string) old('education', $detail?->education ?? ($mr['dx_primary']['education'] ?? '')),
        'medication_plan' => (string) old('medication_plan', $detail?->medication_plan ?? ($mr['medication_plan'] ?? '')),
        'secondary_diagnoses' => (string) old('secondary_diagnoses', $detail?->secondary_diagnoses ?? ''),
        'complication_diagnoses' => (string) old('complication_diagnoses', $detail?->complication_diagnoses ?? ''),
        'differential_diagnosis' => (string) old('differential_diagnosis', $detail?->differential_diagnosis ?? ($mr['differential_diagnosis'] ?? '')),
        'follow_up_plan' => (string) old('follow_up_plan', $detail?->follow_up_plan ?? ''),
        'dx_primary' => $buildDxInitial('dx_primary', [
            'name' => $detail?->diagnosis ?? '',
            'pdx' => $detail?->diagnostic_plan ?? '',
            'ptx' => $detail?->therapy ?? '',
            'pmx' => $detail?->monitoring_plan ?? '',
            'education' => $detail?->education ?? '',
        ]),
        'dx_secondary_1' => $buildDxInitial('dx_secondary_1'),
        'dx_secondary_2' => $buildDxInitial('dx_secondary_2'),
        'dx_secondary_3' => $buildDxInitial('dx_secondary_3'),
        'dx_complication' => $buildDxInitial('dx_complication', [
            'name' => $detail?->complication_diagnoses ?? '',
        ]),
    ];
    $initialExam = [
        'lab_blood' => (string) old('lab_blood', $detail?->lab_blood ?? ''),
        'lab_chemistry_summary' => (string) old('morning_report_structured.lab_chemistry_summary', $mr['lab_chemistry_summary'] ?? ''),
        'lab_blood_impression' => (string) old('morning_report_structured.lab_blood_impression', $mr['lab_blood_impression'] ?? ''),
        'lab_urine' => (string) old('lab_urine', $detail?->lab_urine ?? ''),
        'lab_urine_impression' => (string) old('morning_report_structured.lab_urine_impression', $mr['lab_urine_impression'] ?? ''),
        'ekg_findings' => (string) old('ekg_findings', $detail?->ekg_findings ?? ''),
        'cxr_findings' => (string) old('cxr_findings', $detail?->cxr_findings ?? ''),
        'supporting_examination' => (string) old('supporting_examination', $detail?->supporting_examination ?? ''),
    ];
@endphp

<div x-data="soapFormManager({
    initialTab: @js($startMethod),
    patientMode: @js($initialPatientMode),
    maxUploadMb: {{ (int) $maxUploadMb }},
    extractExamsUrl: @js(route('doctor.soap.extract-exams')),
    parseNotesUrl: @js(route('doctor.soap.parse-notes')),
    generateAssessmentUrl: @js(route('doctor.soap.generate-assessment')),
    csrfToken: @js(csrf_token()),
    savedChecklistRaw: @js($savedChecklist),
    hasLabInitial: @js($hasLabInitial),
    hasExtraApInitial: @js($hasExtraApInitial),
    selectedTemplateId: @js($activeTemplateId),
    templateExamSlotMap: @js($templateExamSlotMap),
    defaultDepartment: @js($soapRecord?->department ?? ($doctor->department ?: 'Penyakit Dalam')),
    defaultExamDate: @js($soapRecord?->exam_date?->format('Y-m-d') ?? now()->format('Y-m-d')),
    initialAp: @js($initialAp),
    initialExam: @js($initialExam)
})" class="space-y-4">

    @if($isCreate)
        {{-- Top Bar: Pilihan Cara Input SOAP yang Jelas & Ramah Pengguna --}}
        <div class="space-y-2.5">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <button type="button" @click="setTab('manual')"
                        :class="tab === 'manual' ? 'border-[#2563EB] bg-blue-50/70 ring-2 ring-[#2563EB]/15' : 'border-[#E2E8F0] bg-white hover:border-slate-300'"
                        class="p-3 rounded-[12px] border text-left transition-all cursor-pointer flex items-start gap-3">
                    <span :class="tab === 'manual' ? 'bg-[#2563EB] text-white' : 'bg-slate-100 text-slate-600'"
                          class="w-9 h-9 rounded-[10px] flex items-center justify-center shrink-0 transition-colors">
                        <i data-lucide="file-pen-line" class="w-4 h-4"></i>
                    </span>
                    <div class="min-w-0">
                        <p class="text-xs sm:text-sm font-bold text-[#1E293B]">Input Manual SOAP</p>
                        <p class="text-[11px] text-slate-500 mt-0.5">Isi formulir bertahap langkah demi langkah</p>
                    </div>
                </button>

                <button type="button" @click="setTab('notes')"
                        :class="tab === 'notes' ? 'border-[#2563EB] bg-blue-50/70 ring-2 ring-[#2563EB]/15' : 'border-[#E2E8F0] bg-white hover:border-slate-300'"
                        class="p-3 rounded-[12px] border text-left transition-all cursor-pointer flex items-start gap-3">
                    <span :class="tab === 'notes' ? 'bg-[#2563EB] text-white' : 'bg-slate-100 text-slate-600'"
                          class="w-9 h-9 rounded-[10px] flex items-center justify-center shrink-0 transition-colors">
                        <i data-lucide="clipboard-paste" class="w-4 h-4"></i>
                    </span>
                    <div class="min-w-0">
                        <p class="text-xs sm:text-sm font-bold text-[#1E293B]">Tempel Catatan HP</p>
                        <p class="text-[11px] text-slate-500 mt-0.5">Copy-paste catatan dari WhatsApp / Notes</p>
                    </div>
                </button>
            </div>

            <div x-show="tab === 'manual'" x-cloak class="flex flex-wrap items-center justify-end gap-1.5 text-xs">
                <span class="text-slate-500">Contoh Input Manual:</span>
                <button type="button" @click="fillManualPreset('manualDmComplete')" class="btn-secondary text-[11px] py-1 px-2.5 border-blue-200 text-[#2563EB] bg-blue-50/60">DM Hiperglikemi (15 Slide)</button>
                <button type="button" @click="fillManualPreset('manualPneumonia')" class="btn-secondary text-[11px] py-1 px-2.5">Pneumonia Komunitas</button>
                <button type="button" @click="fillManualPreset('manualAcs')" class="btn-secondary text-[11px] py-1 px-2.5">Nyeri Dada / ACS</button>
            </div>
        </div>

        {{-- Mode 2: Tempel Catatan Mentah --}}
        <div x-show="tab === 'notes'" x-cloak>
            <x-card title="Tempel Catatan Anamnesis (Apple Notes / WhatsApp)" subtitle="Tempel catatan bernomor atau singkat bebas (mis. &quot;nama rizki umur 19 keluhan mual riwayat maag&quot;) — AI otomatis menyusunnya menjadi narasi medis profesional sesuai template PPT">
                <div class="space-y-3">
                    <div class="flex flex-wrap items-center gap-1.5 text-xs">
                        <span class="text-slate-500">Contoh Tempel Catatan HP:</span>
                        <button type="button" @click="loadNotesSample('notesShort')" class="px-2.5 py-1 rounded-md border border-blue-200 bg-blue-50/60 text-[#2563EB] hover:bg-blue-100/70 font-medium cursor-pointer">Singkat Bebas (WA)</button>
                        <button type="button" @click="loadNotesSample('notesConsciousness')" class="px-2.5 py-1 rounded-md border border-slate-200 bg-slate-50 hover:bg-slate-100 font-medium cursor-pointer">Penurunan Kesadaran</button>
                        <button type="button" @click="loadNotesSample('notesEdema')" class="px-2.5 py-1 rounded-md border border-slate-200 bg-slate-50 hover:bg-slate-100 font-medium cursor-pointer">Sesak &amp; Edema (+/+)</button>
                        <button type="button" @click="loadNotesSample('notesHemoptysis')" class="px-2.5 py-1 rounded-md border border-slate-200 bg-slate-50 hover:bg-slate-100 font-medium cursor-pointer">Sesak &amp; Batuk Darah</button>
                    </div>

                    <textarea x-model="rawNotesText" rows="10" class="saas-input font-mono text-xs leading-relaxed"
                              placeholder="Contoh bebas singkat:&#10;nama rizki umur 19 keluhan mual riwayat maag alergi tidak ada&#10;&#10;Atau format bernomor:&#10;1. Nama: ...&#10;2. Usia: ...&#10;3. No RM: ...&#10;8. Keluhan Utama: sesak&#10;onset: 1 minggu&#10;kronologi: ...&#10;9. Riwayat penyakit dahulu: ..."></textarea>

                    {{-- Upload Foto Pemeriksaan Penunjang (Otomatis AI — Slide 6-9) --}}
                    <div class="rounded-[12px] border border-[#E2E8F0] bg-[#F8FAFC] p-3.5 space-y-3">
                        <div>
                            <h4 class="text-xs font-bold text-[#1E293B]">Upload Foto Pemeriksaan Penunjang (Otomatis AI)</h4>
                            <p class="text-[11px] text-slate-500">Unggah foto hasil pemeriksaan di bawah ini bila ada — AI otomatis mengekstrak angka abnormal &amp; kesan klinis saat catatan dimasukkan atau langsung diproses.</p>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            <div class="bg-white rounded-[10px] border border-slate-200 p-2.5 space-y-2">
                                <label class="saas-label mb-0">1. Lab Darah Lengkap &amp; Kimia Darah <span class="text-[10px] font-normal text-slate-400">(Slide 6)</span></label>
                                <div>
                                    <span class="text-[11px] font-medium text-slate-600">Foto Tabel Lab Darah:</span>
                                    <input type="file" x-ref="notesLabBlood" @change="handleExamImageChange('lab_blood', 'notesLabBlood', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-0.5 py-1">
                                </div>
                                <template x-if="examPreviews.lab_blood">
                                    <div class="relative rounded-lg border border-slate-200 p-1 bg-slate-50">
                                        <button type="button" @click="clearExamSlot('lab_blood')" class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow cursor-pointer">&times;</button>
                                        <img :src="examPreviews.lab_blood" alt="Preview Lab Darah" class="w-full h-20 object-contain rounded">
                                    </div>
                                </template>
                                <p class="text-[11px] text-slate-500">Unggah foto tabel Lab Darah — AI otomatis mengekstrak Darah Lengkap, Kimia Darah, dan Kesan Lab.</p>
                            </div>

                            <div class="bg-white rounded-[10px] border border-slate-200 p-2.5 space-y-2">
                                <label class="saas-label mb-0">2. Lab Urinalisa <span class="text-[10px] font-normal text-slate-400">(Slide 7)</span></label>
                                <div>
                                    <span class="text-[11px] font-medium text-slate-600">Foto Tabel Urinalisa:</span>
                                    <input type="file" x-ref="notesLabUrine" @change="handleExamImageChange('lab_urine', 'notesLabUrine', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-0.5 py-1">
                                </div>
                                <template x-if="examPreviews.lab_urine">
                                    <div class="relative rounded-lg border border-slate-200 p-1 bg-slate-50">
                                        <button type="button" @click="clearExamSlot('lab_urine')" class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow cursor-pointer">&times;</button>
                                        <img :src="examPreviews.lab_urine" alt="Preview Lab Urinalisa" class="w-full h-20 object-contain rounded">
                                    </div>
                                </template>
                                <p class="text-[11px] text-slate-500">Unggah foto tabel Urinalisa — AI otomatis mengekstrak parameter abnormal dan Kesan Urinalisa.</p>
                            </div>

                            <div x-show="hasFourExamSlots" x-cloak class="bg-white rounded-[10px] border border-slate-200 p-2.5 space-y-2">
                                <label class="saas-label mb-0">3. Pemeriksaan EKG IGD <span class="text-[10px] font-normal text-slate-400">(Slide 8)</span></label>
                                <input type="file" x-ref="notesEkg" :disabled="!hasFourExamSlots" @change="handleExamImageChange('ekg', 'notesEkg', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] py-1">
                                <template x-if="examPreviews.ekg">
                                    <div class="relative rounded-lg border border-slate-200 p-1 bg-slate-50">
                                        <button type="button" @click="clearExamSlot('ekg')" class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow cursor-pointer">&times;</button>
                                        <img :src="examPreviews.ekg" alt="Preview EKG" class="w-full h-20 object-contain rounded">
                                    </div>
                                </template>
                                <p class="text-[11px] text-slate-500">Unggah foto EKG — AI otomatis menyusun interpretasi HR, Rhythm, Axis, PR, QRS, QTc, dan ST-T.</p>
                            </div>

                            <div x-show="hasFourExamSlots" x-cloak class="bg-white rounded-[10px] border border-slate-200 p-2.5 space-y-2">
                                <label class="saas-label mb-0">4. Pemeriksaan CXR IGD <span class="text-[10px] font-normal text-slate-400">(Slide 9)</span></label>
                                <input type="file" x-ref="notesCxr" :disabled="!hasFourExamSlots" @change="handleExamImageChange('cxr', 'notesCxr', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] py-1">
                                <template x-if="examPreviews.cxr">
                                    <div class="relative rounded-lg border border-slate-200 p-1 bg-slate-50">
                                        <button type="button" @click="clearExamSlot('cxr')" class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow cursor-pointer">&times;</button>
                                        <img :src="examPreviews.cxr" alt="Preview CXR" class="w-full h-20 object-contain rounded">
                                    </div>
                                </template>
                                <p class="text-[11px] text-slate-500">Unggah foto CXR / Rontgen Toraks — AI otomatis menyusun interpretasi Airway, Cor, Pulmo, dan Kesan.</p>
                            </div>
                        </div>
                    </div>

                    <template x-if="notesParseMessage">
                        <div class="rounded-[10px] border px-3.5 py-2.5 text-xs"
                             :class="notesParseError ? 'bg-rose-50 border-rose-200 text-rose-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'">
                            <span x-text="notesParseMessage"></span>
                        </div>
                    </template>

                    <div class="flex flex-wrap justify-end gap-2">
                        <button type="button" @click="parseRawNotes(false)" :disabled="parsingNotes" class="btn-secondary text-xs disabled:opacity-60">
                            <i data-lucide="arrow-down-to-line" class="w-4 h-4"></i>
                            <span x-text="parsingNotes ? 'Menyusun Narasi AI...' : 'Masukkan ke Form'"></span>
                        </button>
                        <button type="button" @click="parseRawNotes(true)" :disabled="parsingNotes" class="btn-primary text-xs disabled:opacity-60">
                            <i data-lucide="sparkles" class="w-4 h-4"></i>
                            <span x-text="parsingNotes ? 'Memproses AI...' : 'Langsung Proses AI'"></span>
                        </button>
                    </div>
                </div>
            </x-card>
        </div>
    @endif

    {{-- Formulir Utama SOAP (Ringkas Bertahap: 1. Pasien -> 2. S -> 3. O -> 4. A & P) --}}
    <form x-ref="manualSoapForm" method="POST" action="{{ $actionUrl }}" enctype="multipart/form-data"
          @if($isCreate) x-show="tab === 'manual'" x-cloak @endif
          class="space-y-4">
        @csrf
        @if($httpMethod === 'PUT')
            @method('PUT')
        @endif

        <input type="hidden" name="input_method" :value="inputMethod">
        <input type="hidden" name="action" x-ref="submitActionInput" value="process_ai">
        <input type="hidden" name="physical_exam_checklist" :value="JSON.stringify(pe)">
        <input type="hidden" name="ocr_attachments_json" :value="JSON.stringify(ocrAttachments)">
        <input type="hidden" name="ocr_temp_path" x-model="ocrMeta.temp_path">
        <input type="hidden" name="ocr_original_name" x-model="ocrMeta.original_name">
        <input type="hidden" name="ocr_mime_type" x-model="ocrMeta.mime_type">
        <input type="hidden" name="ocr_file_size" x-model="ocrMeta.file_size">
        <input type="hidden" name="ocr_raw_text" x-model="ocrMeta.raw_text">

        {{-- Navigasi Langkah Ringkas --}}
        <div class="saas-card p-2 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap gap-1">
                <template x-for="st in steps" :key="st.id">
                    <button type="button" @click="showAllSteps = false; activeStep = st.id"
                            :class="(!showAllSteps && activeStep === st.id) ? 'bg-[#2563EB] text-white' : 'text-slate-600 hover:bg-slate-100'"
                            class="px-3 py-1.5 rounded-[8px] text-xs font-semibold inline-flex items-center gap-1.5 transition-colors cursor-pointer">
                        <span class="w-4 h-4 rounded-full text-[10px] font-bold flex items-center justify-center"
                              :class="(!showAllSteps && activeStep === st.id) ? 'bg-white/20 text-white' : 'bg-slate-200 text-slate-700'"
                              x-text="st.num"></span>
                        <span x-text="st.label"></span>
                    </button>
                </template>
            </div>
            <button type="button" @click="showAllSteps = !showAllSteps"
                    class="text-xs font-medium text-slate-500 hover:text-[#2563EB] px-2.5 py-1 cursor-pointer">
                <span x-text="showAllSteps ? 'Tampilan Per Langkah' : 'Buka Semua Sekaligus'"></span>
            </button>
        </div>

        {{-- STEP 1: IDENTITAS PASIEN --}}
        <div x-show="showAllSteps || activeStep === 'patient'">
            <x-card title="1. Identitas Pasien" subtitle="Data pasien & unit pelayanan">
                <div class="mb-3 flex flex-wrap gap-4 text-xs sm:text-sm">
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input type="radio" name="patient_mode" value="new" x-model="patientMode" class="text-[#2563EB]">
                        <span class="font-medium">Pasien Baru</span>
                    </label>
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input type="radio" name="patient_mode" value="existing" x-model="patientMode" class="text-[#2563EB]">
                        <span class="font-medium">Pasien Terdaftar</span>
                    </label>
                </div>

                <div x-show="patientMode === 'existing'" x-cloak class="mb-3">
                    <select name="patient_id" class="saas-input">
                        <option value="">-- Pilih Pasien --</option>
                        @foreach($patients as $p)
                            <option value="{{ $p->id }}" @selected($existingPatientId == $p->id)>
                                {{ $p->medical_record_number }} — {{ $p->full_name }} ({{ $p->gender_label }}, {{ $p->computed_age ?? '-' }} thn)
                            </option>
                        @endforeach
                    </select>
                </div>

                <div x-show="patientMode === 'new'" x-cloak class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-12 gap-3 mb-3 p-3.5 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0]">
                    <div class="col-span-2 sm:col-span-2 lg:col-span-4">
                        <label class="saas-label">Nama Pasien *</label>
                        <input type="text" name="new_patient_name" id="field_new_patient_name" value="{{ old('new_patient_name') }}" class="saas-input" placeholder="Tn. / Ny. ...">
                    </div>
                    <div class="col-span-1 lg:col-span-2">
                        <label class="saas-label">Usia (Thn)</label>
                        <input type="number" name="new_patient_age" id="field_new_patient_age" value="{{ old('new_patient_age') }}" min="0" max="130" class="saas-input" placeholder="52">
                    </div>
                    <div class="col-span-1 lg:col-span-3">
                        <div class="flex items-center justify-between">
                            <label class="saas-label">No. RM *</label>
                            <button type="button" @click="generateAutoMrn()" class="text-[11px] font-semibold text-[#2563EB] hover:underline mb-1 cursor-pointer">Auto</button>
                        </div>
                        <input type="text" name="new_patient_mrn" id="field_new_patient_mrn" value="{{ old('new_patient_mrn') }}" class="saas-input font-mono" placeholder="RM-2026-XXXX">
                    </div>
                    <div class="col-span-2 sm:col-span-1 lg:col-span-3">
                        <label class="saas-label">Jenis Kelamin *</label>
                        <select name="new_patient_gender" id="field_new_patient_gender" class="saas-input">
                            <option value="L" @selected(old('new_patient_gender', 'L') === 'L')>Laki-laki</option>
                            <option value="P" @selected(old('new_patient_gender') === 'P')>Perempuan</option>
                        </select>
                    </div>

                    <div class="col-span-2 lg:col-span-4">
                        <label class="saas-label">Pekerjaan</label>
                        <input type="text" name="new_patient_occupation" id="field_new_patient_occupation" value="{{ old('new_patient_occupation') }}" class="saas-input" placeholder="Mis. pedagang / IRT">
                    </div>
                    <div class="col-span-1 lg:col-span-2">
                        <label class="saas-label">Agama</label>
                        <input type="text" name="new_patient_religion" id="field_new_patient_religion" list="religion_options" value="{{ old('new_patient_religion') }}" class="saas-input" placeholder="Islam">
                        <datalist id="religion_options">
                            <option value="Islam"></option><option value="Kristen"></option><option value="Katolik"></option><option value="Hindu"></option><option value="Buddha"></option><option value="Konghucu"></option>
                        </datalist>
                    </div>
                    <div class="col-span-1 lg:col-span-2">
                        <label class="saas-label">Pendidikan</label>
                        <input type="text" name="new_patient_education" id="field_new_patient_education" list="education_options" value="{{ old('new_patient_education') }}" class="saas-input" placeholder="SMA">
                        <datalist id="education_options">
                            <option value="SD"></option><option value="SMP"></option><option value="SMA/SMK"></option><option value="D3"></option><option value="S1"></option>
                        </datalist>
                    </div>
                    <div class="col-span-2 lg:col-span-4">
                        <label class="saas-label">Alamat</label>
                        <input type="text" name="new_patient_address" id="field_new_patient_address" value="{{ old('new_patient_address') }}" class="saas-input" placeholder="Alamat singkat...">
                    </div>
                    <input type="hidden" name="new_patient_dob" value="{{ old('new_patient_dob') }}">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label class="saas-label">Tanggal MRS / Periksa *</label>
                        <input type="date" name="exam_date" id="field_exam_date" value="{{ old('exam_date', $soapRecord?->exam_date?->format('Y-m-d') ?? now()->format('Y-m-d')) }}" required class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Ruangan / Departemen *</label>
                        <input type="text" name="department" id="field_department" value="{{ old('department', $soapRecord?->department ?? ($doctor->department ?: 'Penyakit Dalam')) }}" required class="saas-input" placeholder="Mis. IGD dan Safir">
                    </div>
                    <div>
                        <label class="saas-label">DPJP</label>
                        <input type="text" value="{{ $doctor->full_name_with_title }}" disabled class="saas-input bg-slate-50 text-slate-500">
                    </div>
                </div>

                <div x-show="!showAllSteps" class="mt-4 pt-3 border-t border-slate-100 flex justify-end">
                    <button type="button" @click="activeStep = 'subjective'" class="btn-primary text-xs">
                        Lanjut ke Subjective (S) <i data-lucide="arrow-right" class="w-3.5 h-3.5"></i>
                    </button>
                </div>
            </x-card>
        </div>

        {{-- STEP 2: SUBJECTIVE (ANAMNESIS IPD) --}}
        <div x-show="showAllSteps || activeStep === 'subjective'" x-cloak>
            <x-card title="2. Subjective (S) — Anamnesis" subtitle="Keluhan utama, Sacred Seven, dan riwayat penyakit">
                <div class="space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="sm:col-span-2">
                            <label class="saas-label">Keluhan Utama *</label>
                            <input type="text" name="chief_complaint" id="field_chief_complaint" value="{{ old('chief_complaint', $detail?->chief_complaint) }}" class="saas-input font-medium" placeholder="Mis. sesak / penurunan kesadaran">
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

                    {{-- Sacred Seven Compact Box --}}
                    <div class="p-3.5 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0] space-y-3">
                        <p class="text-xs font-bold text-[#2563EB] uppercase tracking-wide">Detail Keluhan Utama (Sacred Seven)</p>
                        <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
                            <div>
                                <label class="saas-label">Onset</label>
                                <input type="text" name="complaint_onset" id="field_complaint_onset" value="{{ old('complaint_onset', $detail?->complaint_onset) }}" class="saas-input text-xs" placeholder="1 minggu / sejak sore">
                            </div>
                            <div>
                                <label class="saas-label">Lokasi</label>
                                <input type="text" name="complaint_location" id="field_complaint_location" value="{{ old('complaint_location', $detail?->complaint_location) }}" class="saas-input text-xs" placeholder="Seluruh dada">
                            </div>
                            <div>
                                <label class="saas-label">Kualitas</label>
                                <input type="text" name="complaint_quality" id="field_complaint_quality" value="{{ old('complaint_quality', $detail?->complaint_quality) }}" class="saas-input text-xs" placeholder="Sulit beraktivitas">
                            </div>
                            <div>
                                <label class="saas-label">Kuantitas</label>
                                <input type="text" name="complaint_quantity" id="field_complaint_quantity" value="{{ old('complaint_quantity', $detail?->complaint_quantity) }}" class="saas-input text-xs" placeholder="Saat berbaring / terus-menerus">
                            </div>
                        </div>

                        <div>
                            <label class="saas-label">Kronologi</label>
                            <textarea name="complaint_chronology" id="field_complaint_chronology" rows="2" class="saas-input text-xs" placeholder="Ceritakan urutan perjalanan keluhan pasien...">{{ old('complaint_chronology', $detail?->complaint_chronology) }}</textarea>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                            <div>
                                <label class="saas-label">Faktor (-) Memperingan</label>
                                <input type="text" name="relieving_factors" id="field_relieving_factors" value="{{ old('relieving_factors', $detail?->relieving_factors) }}" class="saas-input text-xs" placeholder="Duduk lebih enak">
                            </div>
                            <div>
                                <label class="saas-label">Faktor (+) Memperberat</label>
                                <input type="text" name="aggravating_factors" id="field_aggravating_factors" value="{{ old('aggravating_factors', $detail?->aggravating_factors) }}" class="saas-input text-xs" placeholder="Saat tiduran">
                            </div>
                            <div>
                                <label class="saas-label">Gejala Lainnya</label>
                                <input type="text" name="associated_symptoms" id="field_associated_symptoms" value="{{ old('associated_symptoms', $detail?->associated_symptoms) }}" class="saas-input text-xs" placeholder="Demam, bengkak, mual, diare...">
                            </div>
                        </div>
                        <input type="hidden" name="history_of_present_illness" id="field_history_of_present_illness" value="{{ old('history_of_present_illness', $detail?->history_of_present_illness) }}">
                    </div>

                    {{-- Riwayat Medis Ringkas 3 Kolom (Slide 3) --}}
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                        <div>
                            <label class="saas-label">R. Penyakit Dahulu (RPD)</label>
                            <textarea name="past_medical_history" id="field_past_medical_history" rows="2" class="saas-input text-xs" placeholder="HT (-), DM (+) tidak kontrol...">{{ old('past_medical_history', $detail?->past_medical_history) }}</textarea>
                        </div>
                        <div>
                            <label class="saas-label">Riwayat MRS / Opname</label>
                            <textarea name="hospitalization_history" id="field_hospitalization_history" rows="2" class="saas-input text-xs" placeholder="2 bulan lalu mengalami hal yang sama...">{{ old('hospitalization_history', $detail?->hospitalization_history) }}</textarea>
                        </div>
                        <div>
                            <label class="saas-label">R. Penyakit Keluarga</label>
                            <textarea name="family_history" id="field_family_history" rows="2" class="saas-input text-xs" placeholder="Ibu penyakit jantung / DM...">{{ old('family_history', $detail?->family_history) }}</textarea>
                        </div>
                        <div>
                            <label class="saas-label">R. Pengobatan (RPO)</label>
                            <textarea name="medication_history" id="field_medication_history" rows="2" class="saas-input text-xs" placeholder="Metformin, amlodipin / Pasien lupa...">{{ old('medication_history', $detail?->medication_history) }}</textarea>
                        </div>
                        <div>
                            <label class="saas-label">Riwayat Alergi</label>
                            <input type="text" name="allergy_history" id="field_allergy_history" value="{{ old('allergy_history', $detail?->allergy_history) }}" class="saas-input text-xs" placeholder="Disangkal">
                        </div>
                        <div>
                            <label class="saas-label">Riwayat Sosial</label>
                            <textarea name="social_history" id="field_social_history" rows="2" class="saas-input text-xs" placeholder="Merokok (-), alkohol (-), pekerjaan &amp; tinggal dengan...">{{ old('social_history', $detail?->social_history) }}</textarea>
                        </div>
                    </div>
                </div>

                <div x-show="!showAllSteps" class="mt-4 pt-3 border-t border-slate-100 flex justify-between">
                    <button type="button" @click="activeStep = 'patient'" class="btn-secondary text-xs">
                        <i data-lucide="arrow-left" class="w-3.5 h-3.5"></i> Pasien
                    </button>
                    <button type="button" @click="activeStep = 'objective'" class="btn-primary text-xs">
                        Lanjut ke Objective (O) <i data-lucide="arrow-right" class="w-3.5 h-3.5"></i>
                    </button>
                </div>
            </x-card>
        </div>

        {{-- STEP 3: OBJECTIVE (TTV + TAB REGIO FISIK + ACCORDION LAB) --}}
        <div x-show="showAllSteps || activeStep === 'objective'" x-cloak>
            <x-card title="3. Objective (O) — Pemeriksaan Fisik & Penunjang" subtitle="TTV, checklist pemeriksaan fisik per regio, dan penunjang opsional">
                <div class="space-y-4">
                    {{-- Baris tunggal KU + GCS + TTV --}}
                    <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-2.5 p-3 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0]">
                        <div class="col-span-2 sm:col-span-2 lg:col-span-2">
                            <label class="saas-label">Keadaan Umum</label>
                            <input type="text" name="general_condition" id="field_general_condition" value="{{ old('general_condition', $detail?->general_condition) }}" placeholder="Lemah / Sedang" class="saas-input text-xs">
                        </div>
                        <div>
                            <label class="saas-label">GCS</label>
                            <input type="text" name="gcs" id="field_gcs" value="{{ old('gcs', $detail?->gcs) }}" placeholder="456" class="saas-input text-xs">
                        </div>
                        <div>
                            <label class="saas-label">TD</label>
                            <input type="text" name="blood_pressure" id="field_blood_pressure" value="{{ old('blood_pressure', $detail?->blood_pressure) }}" placeholder="120/80" class="saas-input text-xs">
                        </div>
                        <div>
                            <label class="saas-label">HR</label>
                            <input type="text" name="heart_rate" id="field_heart_rate" value="{{ old('heart_rate', $detail?->heart_rate) }}" placeholder="84" class="saas-input text-xs">
                        </div>
                        <div>
                            <label class="saas-label">RR / Suhu</label>
                            <div class="grid grid-cols-2 gap-1.5">
                                <input type="text" name="respiratory_rate" id="field_respiratory_rate" value="{{ old('respiratory_rate', $detail?->respiratory_rate) }}" placeholder="RR" title="RR (x/mnt)" class="saas-input text-xs px-2">
                                <input type="text" name="temperature" id="field_temperature" value="{{ old('temperature', $detail?->temperature) }}" placeholder="°C" title="Suhu (°C)" class="saas-input text-xs px-2">
                            </div>
                        </div>
                        <div>
                            <label class="saas-label">SpO2 (%)</label>
                            <input type="text" name="oxygen_saturation" id="field_oxygen_saturation" value="{{ old('oxygen_saturation', $detail?->oxygen_saturation) }}" placeholder="98" class="saas-input text-xs">
                        </div>
                    </div>

                    {{-- Pemeriksaan Fisik dengan Sub-Tab Regio yang Sangat Ringkas --}}
                    <div class="rounded-[12px] border border-[#E2E8F0] overflow-hidden">
                        <div class="bg-[#F8FAFC] px-3 py-2 border-b border-[#E2E8F0] flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap gap-1">
                                <template x-for="rt in regionTabs" :key="rt.key">
                                    <button type="button" @click="activeRegionTab = rt.key"
                                            :class="activeRegionTab === rt.key ? 'bg-white text-[#2563EB] border-[#E2E8F0] shadow-2xs font-bold' : 'text-slate-600 border-transparent hover:text-[#1E293B]'"
                                            class="px-2.5 py-1 rounded-[8px] border text-xs transition-colors cursor-pointer inline-flex items-center gap-1.5">
                                        <span x-text="rt.label"></span>
                                        <span x-show="regions[rt.field]?.trim()" class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                    </button>
                                </template>
                            </div>
                            <div class="flex items-center gap-1.5">
                                <button type="button" @click="applyNormalPhysicalExam()" class="px-2.5 py-1 rounded-md bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100 text-[11px] font-semibold cursor-pointer">
                                    ✓ Set Semua Normal
                                </button>
                                <button type="button" @click="clearPhysicalExamChecklist()" class="px-2 py-1 rounded-md text-slate-500 hover:bg-slate-100 text-[11px] cursor-pointer">
                                    Reset
                                </button>
                            </div>
                        </div>

                        <div class="p-3.5 bg-white">
                            {{-- Kepala / Leher --}}
                            <div x-show="activeRegionTab === 'headNeck'" class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <div class="space-y-1.5">
                                    <div class="flex items-center gap-1.5 mb-2 text-xs">
                                        <span class="font-semibold text-slate-600">A/I/C/D:</span>
                                        <template x-for="flagKey in ['a', 'i', 'c', 'd']" :key="flagKey">
                                            <button type="button" @click="toggleAicd(flagKey)"
                                                    :class="pe.aicd[flagKey] ? 'bg-amber-400 text-slate-950 border-amber-500 font-bold' : 'bg-slate-50 text-slate-600 border-slate-300'"
                                                    class="px-2 py-0.5 rounded border text-xs cursor-pointer"
                                                    x-text="flagKey.toUpperCase() + (pe.aicd[flagKey] ? '+' : '-')"></button>
                                        </template>
                                    </div>
                                    <template x-for="item in checklistCatalog.headNeck" :key="item">
                                        <button type="button" @click="toggleRegionItem('headNeck', item)"
                                                class="w-full flex items-center gap-2 px-2.5 py-1.5 rounded-lg text-left text-xs border cursor-pointer"
                                                :class="isItemChecked('headNeck', item) ? 'bg-amber-50 border-amber-300 font-medium text-slate-900' : 'bg-slate-50/60 border-slate-200 text-slate-600'">
                                            <span class="w-4 h-4 rounded-full border flex items-center justify-center shrink-0"
                                                  :class="isItemChecked('headNeck', item) ? 'bg-amber-400 border-amber-500 text-slate-950' : 'bg-white border-slate-300'">
                                                <span x-show="isItemChecked('headNeck', item)" class="text-[10px] font-bold">✓</span>
                                            </span>
                                            <span x-text="item"></span>
                                        </button>
                                    </template>
                                </div>
                                <div>
                                    <label class="saas-label">Ringkasan Kepala / Leher</label>
                                    <textarea name="exam_head_neck" id="field_exam_head_neck" x-model="regions.exam_head_neck" rows="5" class="saas-input text-xs">{{ old('exam_head_neck', $detail?->exam_head_neck) }}</textarea>
                                </div>
                            </div>

                            {{-- Thorax --}}
                            <div x-show="activeRegionTab === 'thorax'" x-cloak class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <div class="space-y-1.5">
                                    <template x-for="item in checklistCatalog.thorax" :key="item">
                                        <button type="button" @click="toggleRegionItem('thorax', item)"
                                                class="w-full flex items-center gap-2 px-2.5 py-1.5 rounded-lg text-left text-xs border cursor-pointer"
                                                :class="isItemChecked('thorax', item) ? 'bg-amber-50 border-amber-300 font-medium text-slate-900' : 'bg-slate-50/60 border-slate-200 text-slate-600'">
                                            <span class="w-4 h-4 rounded-full border flex items-center justify-center shrink-0"
                                                  :class="isItemChecked('thorax', item) ? 'bg-amber-400 border-amber-500 text-slate-950' : 'bg-white border-slate-300'">
                                                <span x-show="isItemChecked('thorax', item)" class="text-[10px] font-bold">✓</span>
                                            </span>
                                            <span x-text="item"></span>
                                        </button>
                                    </template>
                                </div>
                                <div>
                                    <label class="saas-label">Ringkasan Thorax (Cor &amp; Pulmo)</label>
                                    <textarea name="exam_thorax" id="field_exam_thorax" x-model="regions.exam_thorax" rows="6" class="saas-input text-xs">{{ old('exam_thorax', $detail?->exam_thorax) }}</textarea>
                                </div>
                            </div>

                            {{-- Abdomen --}}
                            <div x-show="activeRegionTab === 'abdomen'" x-cloak class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <div class="space-y-1.5">
                                    <template x-for="item in checklistCatalog.abdomen" :key="item">
                                        <button type="button" @click="toggleRegionItem('abdomen', item)"
                                                class="w-full flex items-center gap-2 px-2.5 py-1.5 rounded-lg text-left text-xs border cursor-pointer"
                                                :class="isItemChecked('abdomen', item) ? 'bg-amber-50 border-amber-300 font-medium text-slate-900' : 'bg-slate-50/60 border-slate-200 text-slate-600'">
                                            <span class="w-4 h-4 rounded-full border flex items-center justify-center shrink-0"
                                                  :class="isItemChecked('abdomen', item) ? 'bg-amber-400 border-amber-500 text-slate-950' : 'bg-white border-slate-300'">
                                                <span x-show="isItemChecked('abdomen', item)" class="text-[10px] font-bold">✓</span>
                                            </span>
                                            <span x-text="item"></span>
                                        </button>
                                    </template>
                                </div>
                                <div>
                                    <label class="saas-label">Ringkasan Abdomen</label>
                                    <textarea name="exam_abdomen" id="field_exam_abdomen" x-model="regions.exam_abdomen" rows="5" class="saas-input text-xs">{{ old('exam_abdomen', $detail?->exam_abdomen) }}</textarea>
                                </div>
                            </div>

                            {{-- Ekstremitas --}}
                            <div x-show="activeRegionTab === 'extremities'" x-cloak class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <div class="space-y-1.5">
                                    <template x-for="item in checklistCatalog.extremities" :key="item">
                                        <button type="button" @click="toggleRegionItem('extremities', item)"
                                                class="w-full flex items-center gap-2 px-2.5 py-1.5 rounded-lg text-left text-xs border cursor-pointer"
                                                :class="isItemChecked('extremities', item) ? 'bg-amber-50 border-amber-300 font-medium text-slate-900' : 'bg-slate-50/60 border-slate-200 text-slate-600'">
                                            <span class="w-4 h-4 rounded-full border flex items-center justify-center shrink-0"
                                                  :class="isItemChecked('extremities', item) ? 'bg-amber-400 border-amber-500 text-slate-950' : 'bg-white border-slate-300'">
                                                <span x-show="isItemChecked('extremities', item)" class="text-[10px] font-bold">✓</span>
                                            </span>
                                            <span x-text="item"></span>
                                        </button>
                                    </template>
                                    <input type="text" x-model="pe.extremitiesExtra" @input="syncRegionText('extremities')" class="saas-input text-xs mt-1.5" placeholder="Temuan tambahan (mis. scrotum bengkak)">
                                </div>
                                <div>
                                    <label class="saas-label">Ringkasan Ekstremitas</label>
                                    <textarea name="exam_extremities" id="field_exam_extremities" x-model="regions.exam_extremities" rows="5" class="saas-input text-xs">{{ old('exam_extremities', $detail?->exam_extremities) }}</textarea>
                                </div>
                            </div>
                        </div>
                        <input type="hidden" name="physical_examination" id="field_physical_examination" value="{{ old('physical_examination', $detail?->physical_examination) }}">
                    </div>

                    {{-- Pemeriksaan Penunjang Full AI dari Foto (Slide 6-9) --}}
                    <div class="rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC]">
                        <button type="button" @click="showLabSection = !showLabSection"
                                class="w-full px-3.5 py-2.5 flex items-center justify-between text-xs font-semibold text-slate-700 cursor-pointer">
                            <span x-text="hasFourExamSlots ? 'Pemeriksaan Penunjang (Otomatis AI dari Foto): Lab Darah, Urin, EKG, Foto Toraks — 4 Slide' : 'Pemeriksaan Penunjang (Otomatis AI dari Foto): Lab Darah & Lab Urinalisa — 2 Slide'"></span>
                            <span class="text-[#2563EB]" x-text="showLabSection ? 'Sembunyikan ▲' : 'Buka Penunjang AI ▼'"></span>
                        </button>
                        <div x-show="showLabSection" x-cloak class="p-3.5 pt-2 border-t border-[#E2E8F0] bg-white space-y-3">
                            {{-- Hidden inputs synced with AI-extracted exam results --}}
                            <input type="hidden" name="lab_blood" :value="examResult.lab_blood">
                            <input type="hidden" name="morning_report_structured[lab_chemistry_summary]" :value="examResult.lab_chemistry_summary">
                            <input type="hidden" name="morning_report_structured[lab_blood_impression]" :value="examResult.lab_blood_impression">
                            <input type="hidden" name="lab_urine" :value="examResult.lab_urine">
                            <input type="hidden" name="morning_report_structured[lab_urine_impression]" :value="examResult.lab_urine_impression">
                            <input type="hidden" name="ekg_findings" :value="examResult.ekg_findings" :disabled="!hasFourExamSlots">
                            <input type="hidden" name="cxr_findings" :value="examResult.cxr_findings" :disabled="!hasFourExamSlots">
                            <input type="hidden" name="supporting_examination" :value="examResult.supporting_examination">

                            {{-- Banner Kontrol AI Penunjang --}}
                            <div class="p-3 rounded-[10px] border border-blue-200 bg-blue-50/60 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div class="space-y-0.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-xs font-bold text-[#1E293B] uppercase tracking-wide">Pembacaan Hasil Penunjang Full AI</span>
                                        <span x-cloak x-show="examStatusLabel" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-100 text-emerald-800 border border-emerald-200" x-text="examStatusLabel"></span>
                                    </div>
                                    <p class="text-[11px] text-slate-600 leading-relaxed">
                                        Cukup unggah foto hasil Lab Darah, Urinalisa, EKG, atau Foto Toraks — seluruh pembacaan parameter, interpretasi, dan kesan klinis dikerjakan otomatis oleh AI.
                                    </p>
                                </div>
                                <button type="button"
                                        @click="extractExamsWithAi()"
                                        :disabled="extractingExams || !hasAnyManualExamFile"
                                        class="btn-primary text-xs shrink-0 disabled:opacity-50 disabled:cursor-not-allowed">
                                    <i data-lucide="sparkles" class="w-4 h-4"></i>
                                    <span x-text="extractingExams ? 'Membaca Foto dengan AI...' : (hasExamResult ? 'Baca Ulang Foto dengan AI' : 'Baca Foto Penunjang dengan AI')"></span>
                                </button>
                            </div>

                            <div x-cloak x-show="examExtractError" class="p-2.5 rounded-[8px] border border-rose-200 bg-rose-50 text-xs text-rose-800" x-text="examExtractError"></div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                {{-- 1. Lab Darah Lengkap & Kimia Darah (Slide 6) --}}
                                <div class="p-3 rounded-[10px] border border-slate-200 bg-slate-50/50 space-y-2.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <label class="saas-label mb-0">1. Lab Darah Lengkap &amp; Kimia Darah <span class="text-[10px] font-normal text-slate-400">(Slide 6)</span></label>
                                        <span x-cloak x-show="examResult.lab_blood || examResult.lab_chemistry_summary || examResult.lab_blood_impression" class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">Terisi AI</span>
                                    </div>
                                    <div>
                                        <span class="text-[11px] font-medium text-slate-600">Foto Tabel Lab Darah:</span>
                                        <input type="file" name="lab_blood_image" x-ref="manualLabBlood" @change="handleManualExamImage('lab_blood', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-0.5 py-1 bg-white">
                                    </div>
                                    <div x-cloak x-show="manualExamPreviews.lab_blood" class="relative rounded-lg border border-[#E2E8F0] bg-white p-1.5">
                                        <img :src="manualExamPreviews.lab_blood" alt="Preview Lab Darah" class="w-full h-24 object-contain rounded">
                                        <button type="button" @click="clearManualExamImage('lab_blood', 'manualLabBlood')" class="absolute top-1 right-1 px-1.5 py-0.5 rounded bg-rose-600 text-white text-[10px] cursor-pointer">Hapus Foto</button>
                                    </div>
                                    <div x-show="examResult.lab_blood || examResult.lab_chemistry_summary || examResult.lab_blood_impression" x-cloak class="space-y-1.5 text-xs bg-white rounded-[8px] border border-[#E2E8F0] p-2.5">
                                        <div>
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Darah Lengkap (AI)</span>
                                            <p class="whitespace-pre-line text-slate-800" x-text="examResult.lab_blood || '-'"></p>
                                        </div>
                                        <div>
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Kimia Darah (AI)</span>
                                            <p class="whitespace-pre-line text-slate-800" x-text="examResult.lab_chemistry_summary || '-'"></p>
                                        </div>
                                        <div>
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Kesan Lab Darah (AI)</span>
                                            <p class="whitespace-pre-line text-slate-800" x-text="examResult.lab_blood_impression || '-'"></p>
                                        </div>
                                    </div>
                                    <p x-show="!examResult.lab_blood && !examResult.lab_chemistry_summary && !examResult.lab_blood_impression" class="text-[11px] text-slate-500 italic bg-white/70 rounded-[8px] border border-dashed border-slate-200 p-2.5">
                                        Unggah foto tabel Lab Darah — AI otomatis mengekstrak Darah Lengkap, Kimia Darah, dan Kesan Lab.
                                    </p>
                                </div>

                                {{-- 2. Lab Urinalisa (Slide 7) --}}
                                <div class="p-3 rounded-[10px] border border-slate-200 bg-slate-50/50 space-y-2.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <label class="saas-label mb-0">2. Lab Urinalisa <span class="text-[10px] font-normal text-slate-400">(Slide 7)</span></label>
                                        <span x-cloak x-show="examResult.lab_urine || examResult.lab_urine_impression" class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">Terisi AI</span>
                                    </div>
                                    <div>
                                        <span class="text-[11px] font-medium text-slate-600">Foto Tabel Urinalisa:</span>
                                        <input type="file" name="lab_urine_image" x-ref="manualLabUrine" @change="handleManualExamImage('lab_urine', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-0.5 py-1 bg-white">
                                    </div>
                                    <div x-cloak x-show="manualExamPreviews.lab_urine" class="relative rounded-lg border border-[#E2E8F0] bg-white p-1.5">
                                        <img :src="manualExamPreviews.lab_urine" alt="Preview Urinalisa" class="w-full h-24 object-contain rounded">
                                        <button type="button" @click="clearManualExamImage('lab_urine', 'manualLabUrine')" class="absolute top-1 right-1 px-1.5 py-0.5 rounded bg-rose-600 text-white text-[10px] cursor-pointer">Hapus Foto</button>
                                    </div>
                                    <div x-show="examResult.lab_urine || examResult.lab_urine_impression" x-cloak class="space-y-1.5 text-xs bg-white rounded-[8px] border border-[#E2E8F0] p-2.5">
                                        <div>
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Urinalisa (AI)</span>
                                            <p class="whitespace-pre-line text-slate-800" x-text="examResult.lab_urine || '-'"></p>
                                        </div>
                                        <div>
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Kesan Urinalisa (AI)</span>
                                            <p class="whitespace-pre-line text-slate-800" x-text="examResult.lab_urine_impression || '-'"></p>
                                        </div>
                                    </div>
                                    <p x-show="!examResult.lab_urine && !examResult.lab_urine_impression" class="text-[11px] text-slate-500 italic bg-white/70 rounded-[8px] border border-dashed border-slate-200 p-2.5">
                                        Unggah foto tabel Urinalisa — AI otomatis mengekstrak parameter abnormal dan Kesan Urinalisa.
                                    </p>
                                </div>

                                {{-- 3. Pemeriksaan EKG IGD (Slide 8) --}}
                                <div x-show="hasFourExamSlots" x-cloak class="p-3 rounded-[10px] border border-slate-200 bg-slate-50/50 space-y-2.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <label class="saas-label mb-0">3. Pemeriksaan EKG IGD <span class="text-[10px] font-normal text-slate-400">(Slide 8)</span></label>
                                        <span x-cloak x-show="examResult.ekg_findings" class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">Terisi AI</span>
                                    </div>
                                    <input :disabled="!hasFourExamSlots" type="file" name="ekg_image" x-ref="manualEkg" @change="handleManualExamImage('ekg', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] py-1 bg-white">
                                    <div x-cloak x-show="manualExamPreviews.ekg" class="relative rounded-lg border border-[#E2E8F0] bg-white p-1.5">
                                        <img :src="manualExamPreviews.ekg" alt="Preview EKG" class="w-full h-24 object-contain rounded">
                                        <button type="button" @click="clearManualExamImage('ekg', 'manualEkg')" class="absolute top-1 right-1 px-1.5 py-0.5 rounded bg-rose-600 text-white text-[10px] cursor-pointer">Hapus Foto</button>
                                    </div>
                                    <div x-show="examResult.ekg_findings" x-cloak class="text-xs bg-white rounded-[8px] border border-[#E2E8F0] p-2.5">
                                        <span class="block text-[10px] font-bold text-slate-400 uppercase mb-0.5">Interpretasi EKG (AI)</span>
                                        <p class="whitespace-pre-line text-slate-800" x-text="examResult.ekg_findings"></p>
                                    </div>
                                    <p x-show="!examResult.ekg_findings" class="text-[11px] text-slate-500 italic bg-white/70 rounded-[8px] border border-dashed border-slate-200 p-2.5">
                                        Unggah foto EKG — AI otomatis menyusun interpretasi HR, Rhythm, Axis, PR, QRS, QTc, dan ST-T.
                                    </p>
                                </div>

                                {{-- 4. Pemeriksaan CXR IGD (Slide 9) --}}
                                <div x-show="hasFourExamSlots" x-cloak class="p-3 rounded-[10px] border border-slate-200 bg-slate-50/50 space-y-2.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <label class="saas-label mb-0">4. Pemeriksaan CXR IGD <span class="text-[10px] font-normal text-slate-400">(Slide 9)</span></label>
                                        <span x-cloak x-show="examResult.cxr_findings" class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">Terisi AI</span>
                                    </div>
                                    <input :disabled="!hasFourExamSlots" type="file" name="cxr_image" x-ref="manualCxr" @change="handleManualExamImage('cxr', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] py-1 bg-white">
                                    <div x-cloak x-show="manualExamPreviews.cxr" class="relative rounded-lg border border-[#E2E8F0] bg-white p-1.5">
                                        <img :src="manualExamPreviews.cxr" alt="Preview CXR" class="w-full h-24 object-contain rounded">
                                        <button type="button" @click="clearManualExamImage('cxr', 'manualCxr')" class="absolute top-1 right-1 px-1.5 py-0.5 rounded bg-rose-600 text-white text-[10px] cursor-pointer">Hapus Foto</button>
                                    </div>
                                    <div x-show="examResult.cxr_findings" x-cloak class="text-xs bg-white rounded-[8px] border border-[#E2E8F0] p-2.5">
                                        <span class="block text-[10px] font-bold text-slate-400 uppercase mb-0.5">Interpretasi CXR (AI)</span>
                                        <p class="whitespace-pre-line text-slate-800" x-text="examResult.cxr_findings"></p>
                                    </div>
                                    <p x-show="!examResult.cxr_findings" class="text-[11px] text-slate-500 italic bg-white/70 rounded-[8px] border border-dashed border-slate-200 p-2.5">
                                        Unggah foto CXR / Rontgen Toraks — AI otomatis menyusun interpretasi Airway, Cor, Pulmo, dan Kesan.
                                    </p>
                                </div>
                            </div>

                            <div x-show="examResult.supporting_examination" x-cloak class="p-3 rounded-[8px] bg-slate-50 border border-[#E2E8F0] text-xs">
                                <span class="block text-[10px] font-bold text-slate-400 uppercase mb-0.5">Ringkasan Penunjang Lainnya (Otomatis AI)</span>
                                <p class="whitespace-pre-line text-slate-800" x-text="examResult.supporting_examination"></p>
                            </div>
                        </div>
                    </div>
                </div>

                <div x-show="!showAllSteps" class="mt-4 pt-3 border-t border-slate-100 flex justify-between">
                    <button type="button" @click="activeStep = 'subjective'" class="btn-secondary text-xs">
                        <i data-lucide="arrow-left" class="w-3.5 h-3.5"></i> Subjective (S)
                    </button>
                    <button type="button" @click="activeStep = 'ap'" class="btn-primary text-xs">
                        Lanjut ke Diagnosis & Terapi (A & P) <i data-lucide="arrow-right" class="w-3.5 h-3.5"></i>
                    </button>
                </div>
            </x-card>
        </div>

        {{-- STEP 4: ASSESSMENT & PLANNING OTOMATIS AI --}}
        <div x-show="showAllSteps || activeStep === 'ap'" x-cloak>
            <x-card title="4. Assessment (A) & Planning (P) — Otomatis AI" subtitle="Disusun otomatis oleh AI berdasarkan data Pasien, Anamnesis (S), Pemeriksaan Fisik (O), serta hasil Pemeriksaan Lab/EKG/CXR">
                <div class="space-y-4">
                    {{-- Hidden inputs synced with AI-generated Assessment & Planning --}}
                    <input type="hidden" name="temporary_problem_list" :value="apResult.temporary_problem_list">
                    <input type="hidden" name="permanent_problem_list" :value="apResult.permanent_problem_list">
                    <input type="hidden" name="diagnosis" :value="apResult.diagnosis">
                    <input type="hidden" name="diagnostic_plan" :value="apResult.diagnostic_plan">
                    <input type="hidden" name="therapy" :value="apResult.therapy">
                    <input type="hidden" name="monitoring_plan" :value="apResult.monitoring_plan">
                    <input type="hidden" name="education" :value="apResult.education">
                    <input type="hidden" name="medication_plan" :value="apResult.medication_plan">
                    <input type="hidden" name="secondary_diagnoses" :value="apResult.secondary_diagnoses">
                    <input type="hidden" name="complication_diagnoses" :value="apResult.complication_diagnoses">
                    <input type="hidden" name="differential_diagnosis" :value="apResult.differential_diagnosis">
                    <input type="hidden" name="follow_up_plan" :value="apResult.follow_up_plan">

                    <input type="hidden" name="morning_report_structured[dx_primary][name]" :value="apResult.dx_primary.name">
                    <input type="hidden" name="morning_report_structured[dx_primary][pdx]" :value="apResult.dx_primary.pdx">
                    <input type="hidden" name="morning_report_structured[dx_primary][ptx]" :value="apResult.dx_primary.ptx">
                    <input type="hidden" name="morning_report_structured[dx_primary][pmx]" :value="apResult.dx_primary.pmx">
                    <input type="hidden" name="morning_report_structured[dx_primary][education]" :value="apResult.dx_primary.education">

                    @foreach(['dx_secondary_1', 'dx_secondary_2', 'dx_secondary_3', 'dx_complication'] as $dxKey)
                        <input type="hidden" name="morning_report_structured[{{ $dxKey }}][name]" :value="apResult.{{ $dxKey }}.name">
                        <input type="hidden" name="morning_report_structured[{{ $dxKey }}][pdx]" :value="apResult.{{ $dxKey }}.pdx">
                        <input type="hidden" name="morning_report_structured[{{ $dxKey }}][ptx]" :value="apResult.{{ $dxKey }}.ptx">
                        <input type="hidden" name="morning_report_structured[{{ $dxKey }}][pmx]" :value="apResult.{{ $dxKey }}.pmx">
                        <input type="hidden" name="morning_report_structured[{{ $dxKey }}][education]" :value="apResult.{{ $dxKey }}.education">
                    @endforeach

                    {{-- Banner Aksi Generate AI --}}
                    <div class="p-4 rounded-[12px] border border-blue-200 bg-blue-50/60 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-xs font-bold text-[#1E293B] uppercase tracking-wide">Diagnosis &amp; Terapi Berbasis AI</span>
                                <span x-cloak x-show="apStatusLabel" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-100 text-emerald-800 border border-emerald-200" x-text="apStatusLabel"></span>
                            </div>
                            <p class="text-xs text-slate-600 leading-relaxed">
                                Bagian ini dibuat otomatis oleh AI dari data <strong>Pasien</strong>, <strong>Subjective (S)</strong>, <strong>Objective (O)</strong>, dan <strong>hasil Lab/EKG/CXR</strong> (termasuk foto pemeriksaan di Langkah 3) tanpa perlu pengisian manual.
                            </p>
                        </div>

                        <button type="button"
                                @click="generateAssessmentWithAi()"
                                :disabled="generatingAp"
                                class="btn-primary text-xs shrink-0 disabled:opacity-60 disabled:cursor-not-allowed">
                            <i data-lucide="sparkles" class="w-4 h-4"></i>
                            <span x-text="generatingAp ? 'Menyusun dengan AI...' : (hasApResult ? 'Generate Ulang dengan AI' : 'Generate Diagnosis & Terapi (AI)')"></span>
                        </button>
                    </div>

                    <div x-cloak x-show="apError" class="p-3 rounded-[10px] border border-rose-200 bg-rose-50 text-xs text-rose-800" x-text="apError"></div>

                    {{-- Empty State sebelum AI digenerate --}}
                    <div x-show="!hasApResult" class="p-6 rounded-[12px] border border-dashed border-slate-300 bg-[#F8FAFC] text-center space-y-2">
                        <div class="w-10 h-10 rounded-[10px] bg-blue-50 text-[#2563EB] border border-blue-100 flex items-center justify-center mx-auto">
                            <i data-lucide="bot" class="w-5 h-5"></i>
                        </div>
                        <p class="text-sm font-semibold text-[#1E293B]">Belum Ada Hasil Diagnosis &amp; Terapi AI</p>
                        <p class="text-xs text-slate-500 max-w-xl mx-auto leading-relaxed">
                            Klik <strong>Generate Diagnosis &amp; Terapi (AI)</strong> di atas untuk melihat daftar masalah, diagnosis utama/sekunder, serta rencana Pdx, Ptx, Pmx, dan Edukasi dari hasil pemeriksaan lab dan langkah sebelumnya — atau langsung klik <strong>Simpan &amp; Proses Narasi AI</strong> di bawah.
                        </p>
                    </div>

                    {{-- Preview Read-Only Hasil AI --}}
                    <div x-show="hasApResult" x-cloak class="space-y-4">
                        <div class="p-3.5 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0] space-y-3">
                            <p class="text-xs font-bold text-[#2563EB] uppercase tracking-wide">Daftar Masalah (Slide 10–11)</p>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                <div class="p-3 rounded-[8px] bg-white border border-[#E2E8F0]">
                                    <p class="text-[11px] font-bold text-slate-500 uppercase mb-1">Temporary Problem List</p>
                                    <p class="text-xs text-slate-800 whitespace-pre-line leading-relaxed" x-text="apResult.temporary_problem_list || '-'"></p>
                                </div>
                                <div class="p-3 rounded-[8px] bg-white border border-[#E2E8F0]">
                                    <p class="text-[11px] font-bold text-slate-500 uppercase mb-1">Permanent Problem List</p>
                                    <p class="text-xs text-slate-800 whitespace-pre-line leading-relaxed" x-text="apResult.permanent_problem_list || '-'"></p>
                                </div>
                            </div>
                        </div>

                        <div class="p-3.5 rounded-[10px] border border-blue-200 bg-blue-50/30 space-y-3">
                            <p class="text-xs font-bold text-[#1E293B] uppercase tracking-wide">Dx Utama &amp; Planning (Slide 12)</p>
                            <div class="p-3 rounded-[8px] bg-white border border-blue-100">
                                <p class="text-[11px] font-bold text-slate-500 uppercase mb-0.5">Diagnosis Utama (Dx Utama)</p>
                                <p class="text-sm font-bold text-[#1E293B]" x-text="apResult.diagnosis || '-'"></p>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5">
                                <div class="p-3 rounded-[8px] bg-white border border-[#E2E8F0]">
                                    <p class="text-[11px] font-bold text-slate-500 uppercase mb-1">Diagnosis (Pdx)</p>
                                    <p class="text-xs text-slate-800 whitespace-pre-line leading-relaxed" x-text="apResult.diagnostic_plan || '-'"></p>
                                </div>
                                <div class="p-3 rounded-[8px] bg-white border border-[#E2E8F0]">
                                    <p class="text-[11px] font-bold text-slate-500 uppercase mb-1">Terapi (Ptx)</p>
                                    <p class="text-xs text-slate-800 whitespace-pre-line leading-relaxed" x-text="apResult.therapy || '-'"></p>
                                </div>
                                <div class="p-3 rounded-[8px] bg-white border border-[#E2E8F0]">
                                    <p class="text-[11px] font-bold text-slate-500 uppercase mb-1">Monitoring (Pmx)</p>
                                    <p class="text-xs text-slate-800 whitespace-pre-line leading-relaxed" x-text="apResult.monitoring_plan || '-'"></p>
                                </div>
                                <div class="p-3 rounded-[8px] bg-white border border-[#E2E8F0]">
                                    <p class="text-[11px] font-bold text-slate-500 uppercase mb-1">Edukasi</p>
                                    <p class="text-xs text-slate-800 whitespace-pre-line leading-relaxed" x-text="apResult.education || '-'"></p>
                                </div>
                            </div>
                            <div x-show="apResult.medication_plan" class="p-3 rounded-[8px] bg-white border border-[#E2E8F0]">
                                <p class="text-[11px] font-bold text-slate-500 uppercase mb-0.5">Obat / Resep Lanjutan</p>
                                <p class="text-xs text-slate-800 whitespace-pre-line" x-text="apResult.medication_plan"></p>
                            </div>
                        </div>

                        <div x-show="apResult.dx_secondary_1.name || apResult.dx_secondary_2.name || apResult.dx_secondary_3.name || apResult.dx_complication.name || apResult.differential_diagnosis"
                             class="p-3.5 rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC] space-y-3">
                            <p class="text-xs font-bold text-slate-700 uppercase tracking-wide">Dx Sekunder, Dx Komplikasi &amp; Planning per Diagnosis (Slide 12–14)</p>

                            @foreach([
                                ['key' => 'dx_secondary_1', 'label' => 'Dx Sekunder 1 (Slide 12)'],
                                ['key' => 'dx_secondary_2', 'label' => 'Dx Sekunder 2 (Slide 13)'],
                                ['key' => 'dx_secondary_3', 'label' => 'Dx Sekunder 3 (Slide 13)'],
                                ['key' => 'dx_complication', 'label' => 'Dx Komplikasi (Slide 14)'],
                            ] as $card)
                                <div x-show="apResult.{{ $card['key'] }}.name" class="p-3 rounded-[10px] border border-slate-200 bg-white space-y-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-[11px] font-bold text-[#2563EB] uppercase">{{ $card['label'] }}:</span>
                                        <span class="text-xs font-bold text-[#1E293B]" x-text="apResult.{{ $card['key'] }}.name"></span>
                                    </div>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2 text-xs">
                                        <div class="p-2 rounded bg-slate-50 border border-slate-100">
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Pdx</span>
                                            <span class="whitespace-pre-line text-slate-700" x-text="apResult.{{ $card['key'] }}.pdx || '-'"></span>
                                        </div>
                                        <div class="p-2 rounded bg-slate-50 border border-slate-100">
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Ptx</span>
                                            <span class="whitespace-pre-line text-slate-700" x-text="apResult.{{ $card['key'] }}.ptx || '-'"></span>
                                        </div>
                                        <div class="p-2 rounded bg-slate-50 border border-slate-100">
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Pmx</span>
                                            <span class="whitespace-pre-line text-slate-700" x-text="apResult.{{ $card['key'] }}.pmx || '-'"></span>
                                        </div>
                                        <div class="p-2 rounded bg-slate-50 border border-slate-100">
                                            <span class="block text-[10px] font-bold text-slate-400 uppercase">Edukasi</span>
                                            <span class="whitespace-pre-line text-slate-700" x-text="apResult.{{ $card['key'] }}.education || '-'"></span>
                                        </div>
                                    </div>
                                </div>
                            @endforeach

                            <div x-show="apResult.differential_diagnosis" class="p-3 rounded-[8px] bg-white border border-[#E2E8F0]">
                                <p class="text-[11px] font-bold text-slate-500 uppercase mb-0.5">Diagnosis Banding</p>
                                <p class="text-xs text-slate-800 whitespace-pre-line" x-text="apResult.differential_diagnosis"></p>
                            </div>
                        </div>
                    </div>

                    @if(isset($selectedTemplate) && $selectedTemplate && $soapRecord === null)
                        <input type="hidden" name="preferred_ppt_template_id" value="{{ $selectedTemplate->id }}">
                    @elseif(isset($templates) && $templates->isNotEmpty())
                        @php
                            $chosenTemplateId = old('preferred_ppt_template_id', $selectedTemplateId ?? $templates->firstWhere('is_active', true)?->id);
                        @endphp
                        <div>
                            <label class="saas-label">Template Slide Morning Report</label>
                            <select name="preferred_ppt_template_id" x-model="selectedTemplateId" class="saas-input text-xs">
                                @foreach($templates as $tpl)
                                    <option value="{{ $tpl->id }}" @selected((int) $chosenTemplateId === (int) $tpl->id)>
                                        {{ $tpl->name }} ({{ $tpl->slide_count }} slide)
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>

                <div x-show="!showAllSteps" class="mt-4 pt-3 border-t border-slate-100 flex justify-start">
                    <button type="button" @click="activeStep = 'objective'" class="btn-secondary text-xs">
                        <i data-lucide="arrow-left" class="w-3.5 h-3.5"></i> Objective (O)
                    </button>
                </div>
            </x-card>
        </div>

        {{-- Sticky/Clean Bottom Action Bar --}}
        <div class="sticky bottom-3 z-20 saas-card px-4 py-3 flex flex-wrap items-center justify-between gap-3 shadow-lg border border-slate-200/90 bg-white/95 backdrop-blur">
            <a href="{{ route('doctor.soap.index') }}" class="btn-secondary text-xs">Batal</a>
            <div class="flex flex-wrap items-center gap-2.5">
                <button type="submit" name="action" value="draft"
                        @click="$refs.submitActionInput.value = 'draft'"
                        class="btn-secondary text-xs">
                    <i data-lucide="save" class="w-4 h-4"></i> Simpan Draft
                </button>
                <button type="submit" name="action" value="process_ai"
                        @click="$refs.submitActionInput.value = 'process_ai'"
                        data-loading-title="Menyusun Narasi Morning Report..."
                        data-loading-message="Data SOAP sedang diolah oleh AI menjadi narasi Morning Report yang siap dipresentasikan."
                        data-loading-steps="Menyimpan SOAP|Menyusun narasi medis AI|Membuka halaman review"
                        class="btn-primary text-xs sm:text-sm">
                    <i data-lucide="sparkles" class="w-4 h-4"></i> Simpan &amp; Proses Narasi AI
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
        tab: config.initialTab === 'notes' ? 'notes' : 'manual',
        patientMode: config.patientMode || 'new',
        selectedTemplateId: config.selectedTemplateId || '',
        templateExamSlotMap: config.templateExamSlotMap || {},
        get hasFourExamSlots() {
            const val = this.templateExamSlotMap[String(this.selectedTemplateId)];
            return val === undefined ? true : !!val;
        },
        activeStep: 'patient',
        showAllSteps: false,
        activeRegionTab: 'headNeck',
        showLabSection: true,
        showExtraAp: !!config.hasExtraApInitial,
        extractingExams: false,
        examExtractError: '',
        examStatusLabel: '',
        manualExamPreviews: {
            lab_blood: null,
            lab_urine: null,
            ekg: null,
            cxr: null,
        },
        manualExamFileCount: 0,
        examResult: (() => {
            const src = config.initialExam || {};
            return {
                lab_blood: src.lab_blood || '',
                lab_chemistry_summary: src.lab_chemistry_summary || '',
                lab_blood_impression: src.lab_blood_impression || '',
                lab_urine: src.lab_urine || '',
                lab_urine_impression: src.lab_urine_impression || '',
                ekg_findings: src.ekg_findings || '',
                cxr_findings: src.cxr_findings || '',
                supporting_examination: src.supporting_examination || '',
            };
        })(),
        get hasAnyManualExamFile() {
            return this.manualExamFileCount > 0 || !!(
                this.manualExamPreviews.lab_blood ||
                this.manualExamPreviews.lab_urine ||
                this.manualExamPreviews.ekg ||
                this.manualExamPreviews.cxr
            );
        },
        get hasExamResult() {
            const e = this.examResult;
            return !!(
                (e.lab_blood && e.lab_blood.trim() !== '') ||
                (e.lab_chemistry_summary && e.lab_chemistry_summary.trim() !== '') ||
                (e.lab_blood_impression && e.lab_blood_impression.trim() !== '') ||
                (e.lab_urine && e.lab_urine.trim() !== '') ||
                (e.lab_urine_impression && e.lab_urine_impression.trim() !== '') ||
                (e.ekg_findings && e.ekg_findings.trim() !== '') ||
                (e.cxr_findings && e.cxr_findings.trim() !== '') ||
                (e.supporting_examination && e.supporting_examination.trim() !== '')
            );
        },
        generatingAp: false,
        apError: '',
        apStatusLabel: '',
        apResult: (() => {
            const blankDx = () => ({ name: '', pdx: '', ptx: '', pmx: '', education: '' });
            const src = config.initialAp || {};
            const normDx = (v) => ({
                name: v?.name || '',
                pdx: v?.pdx || '',
                ptx: v?.ptx || '',
                pmx: v?.pmx || '',
                education: v?.education || '',
            });
            return {
                temporary_problem_list: src.temporary_problem_list || '',
                permanent_problem_list: src.permanent_problem_list || '',
                diagnosis: src.diagnosis || '',
                diagnostic_plan: src.diagnostic_plan || '',
                therapy: src.therapy || '',
                monitoring_plan: src.monitoring_plan || '',
                education: src.education || '',
                medication_plan: src.medication_plan || '',
                secondary_diagnoses: src.secondary_diagnoses || '',
                complication_diagnoses: src.complication_diagnoses || '',
                differential_diagnosis: src.differential_diagnosis || '',
                follow_up_plan: src.follow_up_plan || '',
                dx_primary: src.dx_primary ? normDx(src.dx_primary) : blankDx(),
                dx_secondary_1: src.dx_secondary_1 ? normDx(src.dx_secondary_1) : blankDx(),
                dx_secondary_2: src.dx_secondary_2 ? normDx(src.dx_secondary_2) : blankDx(),
                dx_secondary_3: src.dx_secondary_3 ? normDx(src.dx_secondary_3) : blankDx(),
                dx_complication: src.dx_complication ? normDx(src.dx_complication) : blankDx(),
            };
        })(),
        get hasApResult() {
            const a = this.apResult;
            return !!(
                (a.diagnosis && a.diagnosis.trim() !== '') ||
                (a.temporary_problem_list && a.temporary_problem_list.trim() !== '') ||
                (a.permanent_problem_list && a.permanent_problem_list.trim() !== '') ||
                (a.therapy && a.therapy.trim() !== '') ||
                (a.dx_primary?.name && a.dx_primary.name.trim() !== '')
            );
        },
        steps: [
            { id: 'patient', num: '1', label: 'Pasien' },
            { id: 'subjective', num: '2', label: 'Subjective (S)' },
            { id: 'objective', num: '3', label: 'Objective (O)' },
            { id: 'ap', num: '4', label: 'Diagnosis & Terapi' },
        ],
        regionTabs: [
            { key: 'headNeck', label: 'Kepala/Leher', field: 'exam_head_neck' },
            { key: 'thorax', label: 'Thorax (Cor/Pulmo)', field: 'exam_thorax' },
            { key: 'abdomen', label: 'Abdomen', field: 'exam_abdomen' },
            { key: 'extremities', label: 'Ekstremitas', field: 'exam_extremities' },
        ],
        dragging: false,
        selectedFiles: [],
        examPreviews: {
            lab_blood: null,
            lab_urine: null,
            ekg: null,
            cxr: null,
        },
        uploading: false,
        extractingOcr: false,
        progress: 0,
        ocrMessage: '',
        ocrError: false,
        inputMethod: 'manual',
        ocrAttachments: [],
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
                'Pembesaran kelenjar tiroid D/S',
                'Deviasi trakea',
                'Faring hiperemi',
                'Mukosa bibir kering',
                'Peningkatan JVP',
            ],
            thorax: [
                'Cor - I : Abnormalitas dinding dada (-), ictus cordis tidak nampak',
                'Cor - P : Ictus cordis tidak teraba',
                'Cor - P : Pembesaran batas jantung (-)',
                'Cor - A : S1/S2 tunggal, murmur (-), gallop (-)',
                'Pulmo - I : Gerak dinding dada simetris, retraksi intercostal (-)',
                'Pulmo - I : Gerak dinding dada simetris, retraksi intercostal (+)',
                'Pulmo - P : Fremitus raba sama D/S, gerak nafas dada sama',
                'Pulmo - P : Sonor (+/+)',
                'Pulmo - A : Vesikuler (+/+), Rhonchi (-/-), Wheezing (-/-)',
                'Pulmo - A : Ronkhi (+/+)',
                'Pulmo - A : Wheezing (+/+)',
            ],
            abdomen: [
                'I : Distended (-), simetris (+), scar (-)',
                'I : Distended (+)',
                'A : Bising usus (+) normal',
                'P : Undulasi (-), shifting dullness (-)',
                'P : Redup (-), massa (-), hepatomegaly (-), splenomegaly (-), nyeri tekan epigastrium (-)',
                'Nyeri ketok CVA (-)',
            ],
            extremities: [
                'Turgor kulit normal',
                'Ekstremitas atas: Akral hangat kering merah, CRT <2 detik, edema (-/-)',
                'Ekstremitas bawah: Akral hangat kering merah, CRT <2 detik, edema (-/-)',
                'Ekstremitas bawah: Akral hangat kering merah, CRT <2 detik, edema (+/+)',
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
            if (mode === 'manual') {
                this.syncExamImagesToManualForm();
            }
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
                if (group === 'thorax' && item.includes('retraksi intercostal')) {
                    this.pe.thorax = this.pe.thorax.filter(x => !x.includes('retraksi intercostal'));
                }
                if (group === 'abdomen' && item.startsWith('I : Distended')) {
                    this.pe.abdomen = this.pe.abdomen.filter(x => !x.startsWith('I : Distended'));
                }
                this.pe[group].push(item);
            }
            this.syncRegionText(group);
        },
        syncRegionText(group) {
            if (group === 'headNeck') {
                const aicdStr = `- A/I/C/D : ${this.pe.aicd.a ? '+' : '-'}/${this.pe.aicd.i ? '+' : '-'}/${this.pe.aicd.c ? '+' : '-'}/${this.pe.aicd.d ? '+' : '-'}`;
                const tiroidLine = `- Pembesaran kelenjar tiroid D/S: ${this.pe.headNeck.includes('Pembesaran kelenjar tiroid D/S') ? '+/+' : '-/-'}`;
                const trakeaLine = `- Deviasi trakea : ${this.pe.headNeck.includes('Deviasi trakea') ? '+' : '-'}`;
                const extraPositives = this.pe.headNeck
                    .filter(i => !['Pembesaran kelenjar tiroid D/S', 'Deviasi trakea'].includes(i))
                    .map(i => `- ${i} (+)`);
                this.regions.exam_head_neck = [aicdStr, tiroidLine, trakeaLine, ...extraPositives].join('\n');
            } else if (group === 'thorax') {
                const corLines = this.pe.thorax
                    .filter(i => i.startsWith('Cor - '))
                    .map(i => '- ' + i.replace(/^Cor\s*-\s*/, ''));
                const pulmoLines = this.pe.thorax
                    .filter(i => i.startsWith('Pulmo - '))
                    .map(i => '- ' + i.replace(/^Pulmo\s*-\s*/, ''));
                const otherLines = this.pe.thorax
                    .filter(i => !i.startsWith('Cor - ') && !i.startsWith('Pulmo - '))
                    .map(i => '- ' + i);
                const blocks = [];
                if (corLines.length > 0) blocks.push(['Cor:', ...corLines].join('\n'));
                if (pulmoLines.length > 0) blocks.push(['Pulmo:', ...pulmoLines].join('\n'));
                if (otherLines.length > 0) blocks.push(otherLines.join('\n'));
                this.regions.exam_thorax = blocks.join('\n');
            } else if (group === 'abdomen') {
                this.regions.exam_abdomen = this.pe.abdomen.map(i => '- ' + i).join('\n');
            } else if (group === 'extremities') {
                const lines = [...this.pe.extremities];
                if (this.pe.extremitiesExtra && this.pe.extremitiesExtra.trim() !== '') {
                    lines.push(this.pe.extremitiesExtra.trim());
                }
                this.regions.exam_extremities = lines.map(i => '- ' + i).join('\n');
            }
        },
        applyNormalPhysicalExam() {
            this.pe.aicd = { a: false, i: false, c: false, d: false };
            this.pe.headNeck = [];
            this.pe.thorax = [
                'Cor - I : Abnormalitas dinding dada (-), ictus cordis tidak nampak',
                'Cor - P : Ictus cordis tidak teraba',
                'Cor - P : Pembesaran batas jantung (-)',
                'Cor - A : S1/S2 tunggal, murmur (-), gallop (-)',
                'Pulmo - I : Gerak dinding dada simetris, retraksi intercostal (-)',
                'Pulmo - P : Fremitus raba sama D/S, gerak nafas dada sama',
                'Pulmo - P : Sonor (+/+)',
                'Pulmo - A : Vesikuler (+/+), Rhonchi (-/-), Wheezing (-/-)',
            ];
            this.pe.abdomen = [
                'I : Distended (-), simetris (+), scar (-)',
                'A : Bising usus (+) normal',
                'P : Undulasi (-), shifting dullness (-)',
                'P : Redup (-), massa (-), hepatomegaly (-), splenomegaly (-), nyeri tekan epigastrium (-)',
            ];
            this.pe.extremities = [
                'Turgor kulit normal',
                'Ekstremitas atas: Akral hangat kering merah, CRT <2 detik, edema (-/-)',
                'Ekstremitas bawah: Akral hangat kering merah, CRT <2 detik, edema (-/-)',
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
        getManualSampleCases() {
            return {
                manualDmComplete: {
                    fields: {
                        patient_name: 'Ny. Contoh (Fiktif)',
                        age: '54',
                        medical_record_number: 'RM-2026-015',
                        gender: 'P',
                        address: 'Jl. Melati No. 12',
                        occupation: 'Penjual Nasi (Warung)',
                        department: 'IGD dan Safir',
                        anamnesis_type: 'Autoanamnesis',
                        chief_complaint: 'Lemas seluruh badan',
                        complaint_onset: '3 hari yang semakin parah',
                        complaint_location: 'Seluruh badan',
                        complaint_quality: 'Lemas terus-terusan hingga tidak bisa berjalan',
                        complaint_quantity: 'Mengganggu aktivitas keseharian',
                        complaint_chronology: 'Pasien mengeluh lemas seluruh badan 3 hari disertai gemetar, pusing, sesak, nyeri dada, batuk, mual muntah 2 hari (air saja), gatal di punggung & paha atas, kencing keruh dan sering BAK. Penurunan BB dari 87 kg (6 bulan lalu) menjadi 53 kg, sering haus, sering BAK malam 3-4 kali.',
                        associated_symptoms: 'Gemetar, pusing, sesak, nyeri dada, batuk, mual muntah, gatal-gatal, polidipsia, poliuria, nokturia',
                        past_medical_history: "- HT (-)\n- DM (+) tidak kontrol, berhenti kontrol sebulan lalu karena mual\n- 2 bulan lalu mengalami hal yang sama",
                        family_history: '- Ibu penyakit jantung',
                        medication_history: '- Pasien lupa',
                        allergy_history: 'Disangkal',
                        social_history: 'Merokok (-), alkohol (-), penjual nasi bungkus di warung, tinggal dengan anak dan suami',
                        general_condition: 'Lemah',
                        gcs: '456',
                        blood_pressure: '105/79',
                        heart_rate: '119',
                        respiratory_rate: '22',
                        oxygen_saturation: '98% FA',
                        temperature: '37°C dengan termogun',
                        exam_head_neck: "- A/I/C/D : -/-/-/+\n- Pembesaran kelenjar tiroid D/S: -/-\n- Deviasi trakea : -",
                        exam_thorax: "Cor:\n- I : Abnormalitas dinding dada (-), ictus cordis tidak nampak\n- P : Ictus cordis tidak teraba\n- P : Pembesaran batas jantung (-)\n- A : S1/S2 tunggal, murmur (-), gallop (-)\nPulmo:\n- I : Gerak dinding dada simetris, retraksi intercostal (-)\n- P : Fremitus raba sama D/S, gerak nafas dada sama\n- P : Sonor (+/+)\n- A : Vesikuler (+/+), Rhonchi (-/-), Wheezing (-/-)",
                        exam_abdomen: "- I : Distended (-), simetris (+), scar (+), tinea corporis (+)\n- A : Bising usus (+) normal\n- P : Undulasi (-), shifting dullness (-)\n- P : Redup (-), massa (-), hepatomegaly (-), splenomegaly (-), nyeri tekan epigastrium (-)",
                        exam_extremities: "- Turgor kulit normal\n- Ditemukan gambaran seperti tinea pada bagian paha\n- Ekstremitas atas: Akral hangat kering merah, CRT <2 detik, edema (-/-)\n- Ekstremitas bawah: Akral hangat kering merah, CRT <2 detik, edema (-/-)",
                        lab_blood: "- Hematokrit 34.3 (L)\n- Eosinofil 1.4 (L)\n- Jumlah trombosit 478 (H)\n- MCV 74.7 (L)\n- RDW-SD 32.5 (L)",
                        lab_chemistry_summary: "- GDA >600 (H)\n- Kalium Darah 2.7 (L)\n- Natrium Darah 120 (L)",
                        lab_blood_impression: "- Mikrositosis tanpa anemia, trombositosis, penurunan hematokrit ringan.\n- Hiperglikemia berat (>600 mg/dL), hiponatremia (Na 120 mmol/L), hipokalemia (K 2,7 mmol/L).",
                        lab_urine: "- Kreatinin 10 (L), Albumin 150 (H)\n- Leukosit 8576.2 (H), Sel Epitel 31.9 (H)\n- Bakteri 51674.6 (H), Jamur 142.1 (H)",
                        lab_urine_impression: 'Leukosituria dan bakteriuria mengarah pada dugaan infeksi saluran kemih (ISK), disertai glukosuria (4+), proteinuria (1+), eritrosit (2+), dan peningkatan jamur.',
                        ekg_findings: "- HR: 99 kali/menit\n- Rhythm: Irama sinus\n- Axis: Sekitar -16° (deviasi aksis kiri ringan)\n- Interval PR: 180 ms (normal), QRS: 94 ms (normal)\n- Interval QT/QTc: 386/454 ms (QTc borderline memanjang)",
                        cxr_findings: "- Airway: Trachea di tengah\n- Cor & Pulmo: Ukuran normal, tak tampak infiltrat\n- Sinus phrenicocostalis tajam\n- Kesan: Normal tak tampak kelainan",
                        temporary_problem_list: "1. Hiperglikemia berat (GDA >600 mg/dL)\n2. Hipokalemia (K 2,7 mmol/L)\n3. Hiponatremia (Na 120 mmol/L)\n4. Mual dan muntah\n5. Penurunan nafsu makan\n6. Penurunan BB drastis (87 kg ke 53 kg)\n7. Polidipsia, poliuria, nokturia\n8. Sesak napas (dyspnea) & gatal-gatal",
                        permanent_problem_list: "DM hiperglikemi\n- Penurunan BB, sering haus, BAK malam 3-4x, DM tidak terkontrol, GDS >600\nISK\n- Kencing keruh, bakteri urine (51674)\nHiponatremi\n- Mual muntah cairan, Na 120\nHipokalemia\n- Mual muntah cairan, K 2.7\nTinea\n- Gatal-gatal, gambaran tinea di paha",
                        diagnosis: 'DM hiperglikemi',
                        diagnostic_plan: "- GDA serial\n- BGA\n- DL Keton\n- Osmolalitas serum\n- Fungsi ginjal",
                        therapy: "- IV NaCl 0,9% 500ml\n- Pemberian insulin setelah perbaikan kalium",
                        monitoring_plan: "- TD, Nadi, Nafas\n- Status mental\n- Asupan cairan dan urin tiap 1-4 jam",
                        education: "- Edukasi kepatuhan obat dan nutrisi\n- Edukasi kontrol diabetes",
                        secondary_diagnoses: 'ISK; Hipokalemi; Hiponatremi',
                        complication_diagnoses: 'Tinea',
                        dx_secondary_1_name: 'ISK',
                        dx_secondary_1_pdx: "- Kultur urin\n- Urinalisis\n- DL",
                        dx_secondary_1_ptx: '- IV Levofloxacin 1x750mg',
                        dx_secondary_1_pmx: "- Status hidrasi pasien\n- Urinalisis",
                        dx_secondary_1_education: "- Menjaga hygiene genitalia eksterna\n- Konsumsi air cukup sesuai anjuran dokter",
                        dx_secondary_2_name: 'Hipokalemi',
                        dx_secondary_2_pdx: "- EKG serial\n- SE serial",
                        dx_secondary_2_ptx: "- IV RL 1000cc/24 jam + KCl 25 mEq\n- KSR 3x1 tab",
                        dx_secondary_2_pmx: "- TTV, Status hidrasi, Balans cairan\n- Evaluasi respon koreksi kalium",
                        dx_secondary_2_education: '- Kepatuhan pengobatan',
                        dx_secondary_3_name: 'Hiponatremi',
                        dx_secondary_3_pdx: '- SE serial',
                        dx_secondary_3_ptx: '- Kapsul garam 6 gram/hari',
                        dx_secondary_3_pmx: "- Status hidrasi\n- Kesadaran dan gejala neurologis",
                        dx_secondary_3_education: '- Kepatuhan pengobatan',
                        dx_complication_name: 'Tinea',
                        dx_complication_pdx: "- Pemeriksaan KOH 10-20%\n- Kultur Jamur",
                        dx_complication_ptx: "- Konsultasi dermatologi\n- Ketoconazole 2% cream",
                        dx_complication_pmx: '- Keluhan pasien',
                        dx_complication_education: "- Hygiene pasien\n- Menurunkan kadar gula darah\n- Menjaga area kulit tetap kering",
                    }
                },
                manualPneumonia: {
                    fields: {
                        patient_name: 'Tn. Agus Santoso (Fiktif)',
                        age: '61',
                        medical_record_number: 'RM-2026-4102',
                        gender: 'L',
                        address: 'Jl. Anggrek No. 18',
                        occupation: 'Pensiunan',
                        department: 'Penyakit Dalam',
                        anamnesis_type: 'Autoanamnesis',
                        chief_complaint: 'Demam tinggi disertai batuk berdahak dan sesak napas',
                        complaint_onset: '4 hari sebelum masuk rumah sakit',
                        complaint_location: 'Dada kanan',
                        complaint_quality: 'Batuk berdahak kuning kental dan napas terasa berat',
                        complaint_quantity: 'Memberat dalam 24 jam terakhir',
                        complaint_chronology: 'Pasien mengeluh demam tinggi sejak 4 hari lalu disertai batuk berdahak kekuningan, sesak napas progresif, dan penurunan nafsu makan.',
                        aggravating_factors: 'Beraktivitas ringan dan berbaring datar',
                        relieving_factors: 'Posisi setengah duduk',
                        associated_symptoms: 'Menggigil, nyeri dada pleuritik kanan, nafsu makan menurun',
                        past_medical_history: 'Riwayat hipertensi terkontrol 5 tahun, DM (-)',
                        family_history: 'Disangkal',
                        medication_history: 'Amlodipine 1x5 mg PO',
                        allergy_history: 'Riwayat alergi obat dan makanan disangkal.',
                        social_history: 'Riwayat merokok 1 bungkus/hari selama 20 tahun, berhenti 5 tahun lalu.',
                        general_condition: 'Tampak sakit sedang',
                        gcs: '456',
                        blood_pressure: '130/80',
                        heart_rate: '104',
                        respiratory_rate: '26',
                        temperature: '38.6',
                        oxygen_saturation: '93',
                        exam_head_neck: "- A/I/C/D : -/-/-/-\n- Pembesaran kelenjar tiroid D/S: -/-\n- Deviasi trakea : -",
                        exam_thorax: "Cor:\n- I : Abnormalitas dinding dada (-), ictus cordis tidak nampak\n- P : Ictus cordis tidak teraba\n- P : Pembesaran batas jantung (-)\n- A : S1/S2 tunggal, murmur (-), gallop (-)\nPulmo:\n- I : Gerak dinding dada simetris, retraksi intercostal (-)\n- P : Fremitus raba meningkat di basal kanan\n- P : Redup basal kanan\n- A : Suara napas vesikuler menurun dengan ronkhi basah halus (+/+) dominan kanan",
                        exam_abdomen: "- I : Distended (-), simetris (+), scar (-)\n- A : Bising usus (+) normal\n- P : Undulasi (-), shifting dullness (-)\n- P : Supel, nyeri tekan (-), hepatosplenomegali (-)",
                        exam_extremities: "- Turgor kulit normal\n- Ekstremitas atas: Akral hangat kering merah, CRT <2 detik, edema (-/-)\n- Ekstremitas bawah: Akral hangat kering merah, CRT <2 detik, edema (-/-)",
                        lab_blood: "- Leukosit 16.800 (H)\n- Neutrofil 84.2% (H)\n- CRP 92 mg/L (H)",
                        lab_blood_impression: 'Leukositosis dengan dominasi neutrofil dan peningkatan CRP sesuai proses infeksi bakteri akut.',
                        cxr_findings: "- Airway: Trachea di tengah\n- Cor: CTR <50%\n- Pulmo: Tampak infiltrat di lapangan bawah paru kanan\n- Kesan: Pneumonia lobaris / basal kanan",
                    }
                },
                manualAcs: {
                    fields: {
                        patient_name: 'Tn. Dedi Kurniawan (Fiktif)',
                        age: '58',
                        medical_record_number: 'RM-2026-4209',
                        gender: 'L',
                        address: 'Jl. Diponegoro No. 45',
                        occupation: 'Wiraswasta',
                        department: 'IGD / Jantung & Penyakit Dalam',
                        anamnesis_type: 'Autoanamnesis',
                        chief_complaint: 'Nyeri dada kiri menjalar ke lengan kiri',
                        complaint_onset: '3 jam sebelum masuk IGD',
                        complaint_location: 'Dada kiri substernal menjalar ke bahu dan lengan kiri',
                        complaint_quality: 'Terasa seperti tertindih beban berat',
                        complaint_quantity: 'Skala nyeri 8/10 berlangsung terus-menerus >30 menit',
                        complaint_chronology: 'Pasien mendadak nyeri dada kiri berat saat istirahat pagi hari disertai keringat dingin, mual, dan sesak ringan.',
                        aggravating_factors: 'Tidak membaik dengan istirahat',
                        relieving_factors: 'Belum membaik dengan perubahan posisi',
                        associated_symptoms: 'Keringat dingin (diaforesis), mual, lemas',
                        past_medical_history: 'Hipertensi tidak rutin kontrol, dislipidemia',
                        family_history: 'Ayah riwayat penyakit jantung koroner',
                        medication_history: 'Tidak mengonsumsi obat rutin',
                        allergy_history: 'Riwayat alergi obat disangkal.',
                        social_history: 'Perokok aktif 12 batang/hari selama 25 tahun.',
                        general_condition: 'Tampak sakit berat, gelisah',
                        gcs: '456',
                        blood_pressure: '150/95',
                        heart_rate: '98',
                        respiratory_rate: '22',
                        temperature: '36.7',
                        oxygen_saturation: '96',
                        exam_head_neck: "- A/I/C/D : -/-/-/-\n- Pembesaran kelenjar tiroid D/S: -/-\n- Deviasi trakea : -\n- JVP tidak meningkat",
                        exam_thorax: "Cor:\n- I : Abnormalitas dinding dada (-), ictus cordis tidak nampak\n- P : Ictus cordis tidak teraba\n- P : Pembesaran batas jantung (-)\n- A : S1/S2 tunggal reguler, murmur (-), gallop (-)\nPulmo:\n- I : Gerak dinding dada simetris, retraksi intercostal (-)\n- P : Fremitus raba sama D/S, gerak nafas dada sama\n- P : Sonor (+/+)\n- A : Vesikuler (+/+), ronkhi (-/-), wheezing (-/-)",
                        exam_abdomen: "- I : Distended (-), simetris (+), scar (-)\n- A : Bising usus (+) normal\n- P : Undulasi (-), shifting dullness (-)\n- P : Supel, hepatosplenomegali (-), nyeri tekan epigastrium (-)",
                        exam_extremities: "- Turgor kulit normal\n- Ekstremitas atas: Akral dingin berkeringat, CRT <2 detik, edema (-/-)\n- Ekstremitas bawah: Akral dingin berkeringat, CRT <2 detik, edema (-/-)",
                        lab_blood: "- Troponin I meningkat signifikan (H)\n- Kolesterol LDL 172 mg/dL (H)",
                        lab_blood_impression: 'Peningkatan Troponin I mendukung cedera miokard akut.',
                        ekg_findings: "- HR: 98 kali/menit, irama sinus reguler\n- ST-elevasi 3 mm pada lead V2–V4 dengan T inversi resiprokal minimal\n- Kesan: Infark miokard akut elevasi segmen ST (STEMI) anterior",
                    }
                }
            };
        },
        getNotesSampleCases() {
            return {
                notesShort: {
                    raw: 'nama rizki umur 19 keluhan mual muntah sejak pagi riwayat maag tidak ada alergi td 110/70 nadi 88 suhu 36.8',
                    anamnesis_type: 'Autoanamnesis',
                    gender: 'L',
                },
                notesConsciousness: {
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
✓ kualitas: pasien mengantuk berat dan tidak nyambung saat diajak bicara
✓ kuantitas: terus-menerus sejak sore
✓ kronologi: waktu anak pulang kerja diberitahu cucunya napas bunyi grok-grok dan demam tambah tinggi, ternyata penurunan kesadaran. Hari Kamis komunikasi masih bisa, Jumat tidak nyambung. Senin sempat diare, Selasa badan panas dan keringat dingin, lemas sejak Jumat pagi.
✓ faktor (-) belum membaik dengan istirahat
✓ faktor (+) demam tinggi dan asupan turun
✓ gejala lainnya demam, napas grok-grok, riwayat diare, keringat dingin
9. Riwayat penyakit dahulu: riwayat stroke 2 kali kiri terus kanan, DM kontrol rutin, HT tinggi, kolesterol
10. Riwayat RMS: stroke dirawat di RS sebelumnya, stroke ke-2 obat jalan
11. Riwayat penyakit keluarga: ibunya darah tinggi
12. Riwayat pengobatan: obat kontrol DM dan hipertensi
13. Riwayat alergi: disangkal
14. Riwayat sosial: jualan nasi goreng, rokok 3 batang/hari, kopi hitam 3 hari sekali, alkohol (-)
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
✓ P: Soepl, Hepar dan lien tidak teraba, nyeri tekan suprapubik (-)
- Ekstremitas
✓ Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
✓ Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
Dx Utama: Penurunan Kesadaran ec Suspek Sepsis Fokus Paru + Riwayat CVA Berulang
Dx Sekunder: DM Tipe 2; Hipertensi Stage II
Diagnosis (Pdx): DL, GDS, Elektrolit, Ureum/Kreatinin, AGD, Foto Toraks, CT Scan Kepala
Terapi (Ptx): O2 NRM 10 lpm, head up 30 derajat, IVFD NaCl 0.9% 20 tpm, Paracetamol infus 1 g, antibiotik empiris`,
                    anamnesis_type: 'Alloanamnesis',
                    gender: 'L',
                },
                notesEdema: {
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
○ gejala lainnya kaki gabisa ditekuk, scrotum bengkak, diare coklat >10x/hari, kencing sangat sedikit, muntah sekali tadi malam
9. Riwayat penyakit dahulu: diabet obat puskes metformin, darah tinggi waktu di RS
10. Riwayat RMS: 2 minggu kemarin opname
11. Riwayat peny keluarga: ibu diabet saja
12. Riwayat pengobatan: metformin
13. Riwayat alergi: disangkal
14. Riwayat sosial: sering konsumsi minuman manis kemasan
15. Pemeriksaan fisik
- Keadaan umum: Tampak sakit sedang-berat, sesak semifowler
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
✓ A: Ronkhi (+/+)
- Abdomen
✓ I: Distended (+)
✓ A: Bising Usus (+) normal
- Ekstremitas
○ Turgor kulit normal
○ Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
✓ Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (+/+)
scrotum bengkak
Dx Utama: CKD Stage V ec Nefropati Diabetikum + Overload Cairan
Dx Sekunder: DM Tipe 2; Diare Akut
Dx Komplikasi: Edema Skrotum & Oliguria
Diagnosis (Pdx): DL, Ureum, Kreatinin, Elektrolit, AGD, GDS, Urinalisa, EKG, Foto Toraks
Terapi (Ptx): O2 4 lpm semifowler, restriksi cairan, Furosemid IV, edukasi hemodialisis Cito`,
                    anamnesis_type: 'Autoanamnesis',
                    gender: 'L',
                },
                notesHemoptysis: {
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
○ kualitas: ngos-ngosan saat menyetir
○ kuantitas: memberat malam hari
○ kronologi: sesak sebulan dibiarkan, seminggu terakhir batuk darah segar encer, riwayat batu ginjal kambuh
○ faktor (-) duduk istirahat
○ faktor (+) beraktivitas & menyetir jauh
○ gejala lainnya nyeri dada kiri tembus belakang pinggang kiri, batuk bercak darah
9. Riwayat penyakit dahulu: hipertensi (amlodipin), batu ginjal, dispepsia
10. Riwayat RMS: belum pernah opname penyakit dalam
11. Riwayat peny keluarga: disangkal
12. Riwayat pengobatan: amlodipin
13. Riwayat alergi: disangkal
14. Riwayat sosial: rokok 1 batang/hari, tinggal berdua dengan istri
15. Pemeriksaan fisik
- Keadaan umum: Tampak sakit sedang, compos mentis
- GCS: 456
- TTV
  1. TD: 148/92
  2. HR: 94
  3. RR: 24
  4. T: 37.1
  5. SpO2: 95
- Thorax
✓ Cor : S1/S2 tunggal, murmur (-), gallop (-)
- Pulmo
✓ A: Vesikuler (+/+), ronkhi (-/-), wheezing (-/-)
- Ekstremitas
✓ Ekstremitas atas: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
✓ Ekstremitas bawah: Akral Hangat Kering Merah, CRT <2 detik, Edema (-/-)
Dx Utama: Hemoptisis ec Suspek TB Paru / Bronkiektasis + Dyspnea
Dx Sekunder: Hipertensi; Nefrolitiasis
Diagnosis (Pdx): DL, Hemostasis, TCM Sputum, Foto Toraks PA, EKG, USG Urologi
Terapi (Ptx): Asam traneksamat IV 3x500 mg, Omeprazole IV 2x40 mg, Amlodipin 1x5 mg PO`,
                    anamnesis_type: 'Autoanamnesis',
                    gender: 'L',
                }
            };
        },
        resetFormClinicalFields() {
            [
                'new_patient_name', 'new_patient_mrn', 'new_patient_age',
                'new_patient_address', 'new_patient_religion', 'new_patient_education', 'new_patient_occupation',
                'anamnesis_type', 'chief_complaint',
                'complaint_onset', 'complaint_location', 'complaint_quality', 'complaint_quantity',
                'complaint_chronology', 'aggravating_factors', 'relieving_factors', 'associated_symptoms',
                'history_of_present_illness', 'past_medical_history', 'hospitalization_history',
                'family_history', 'medication_history', 'allergy_history', 'social_history',
                'general_condition', 'gcs', 'blood_pressure', 'heart_rate', 'temperature',
                'respiratory_rate', 'oxygen_saturation', 'physical_examination',
                'exam_head_neck', 'exam_thorax', 'exam_abdomen', 'exam_extremities', 'department'
            ].forEach((key) => {
                const el = document.getElementById('field_' + key);
                if (el) el.value = '';
            });
            this.clearPhysicalExamChecklist();
            this.examResult = {
                lab_blood: '',
                lab_chemistry_summary: '',
                lab_blood_impression: '',
                lab_urine: '',
                lab_urine_impression: '',
                ekg_findings: '',
                cxr_findings: '',
                supporting_examination: '',
            };
            this.examStatusLabel = '';
            this.applyAssessmentPlanning({});
            this.apStatusLabel = '';
        },
        loadNotesSample(key) {
            const sample = this.getNotesSampleCases()[key];
            if (!sample) return;
            this.rawNotesText = sample.raw;
            this.notesParseMessage = 'Contoh catatan HP dimuat. Klik "Masukkan ke Form" atau "Langsung Proses AI".';
            this.notesParseError = false;
        },
        ensureRequiredFormDefaults() {
            const existingSelect = document.querySelector('select[name="patient_id"]');
            if (this.patientMode === 'existing' && (!existingSelect || !existingSelect.value)) {
                this.patientMode = 'new';
            }
            if (!document.getElementById('field_new_patient_mrn')?.value) {
                this.generateAutoMrn();
            }
            const nameEl = document.getElementById('field_new_patient_name');
            if (nameEl && !nameEl.value.trim()) {
                nameEl.value = 'Pasien Anamnesis IPD';
            }
            const genderEl = document.getElementById('field_new_patient_gender');
            if (genderEl && !genderEl.value) {
                genderEl.value = 'L';
            }
            const deptEl = document.getElementById('field_department');
            if (deptEl && !deptEl.value.trim()) {
                deptEl.value = config.defaultDepartment || 'Penyakit Dalam';
            }
            const dateEl = document.getElementById('field_exam_date');
            if (dateEl && !dateEl.value) {
                dateEl.value = config.defaultExamDate || new Date().toISOString().slice(0, 10);
            }
        },
        fillManualPreset(key) {
            const sample = this.getManualSampleCases()[key];
            if (!sample || !sample.fields) return;
            this.resetFormClinicalFields();
            this.populateFormFields(sample.fields);
            this.ensureRequiredFormDefaults();
            this.showLabSection = true;
            this.showExtraAp = true;
            this.tab = 'manual';
            this.showAllSteps = true;
            window.showToast?.({
                type: 'success',
                title: 'Contoh Input Manual Dimuat',
                message: 'Data contoh formulir manual telah diisi. Silakan tinjau atau klik Generate Diagnosis & Terapi (AI).',
            });
        },
        parseRawNotes(autoSubmitAi = false, anamnesisOverride = null, genderOverride = null) {
            if (!this.rawNotesText || this.rawNotesText.trim() === '') {
                this.notesParseError = true;
                this.notesParseMessage = 'Silakan tempel teks catatan terlebih dahulu.';
                return;
            }
            this.parsingNotes = true;
            this.notesParseError = false;
            this.notesParseMessage = '';

            const formData = new FormData();
            formData.append('raw_notes', this.rawNotesText);

            [
                ['lab_blood_image', 'notesLabBlood'],
                ['lab_urine_image', 'notesLabUrine'],
                ['ekg_image', 'notesEkg'],
                ['cxr_image', 'notesCxr'],
            ].forEach(([fieldName, refName]) => {
                const input = this.$refs[refName];
                if (input && !input.disabled && input.files && input.files.length > 0) {
                    formData.append(fieldName, input.files[0]);
                }
            });

            window.showLoading?.({
                title: 'Menyusun Catatan dengan AI...',
                message: 'AI sedang merapikan catatan ke format medis profesional dan membaca foto pemeriksaan penunjang.',
                steps: ['Membaca catatan & foto penunjang', 'Menyusun kalimat medis profesional', 'Mengisi formulir sesuai template PPT'],
            });

            fetch(config.parseNotesUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': config.csrfToken,
                    'Accept': 'application/json',
                },
                body: formData,
            })
                .then(async (res) => {
                    const data = await res.json().catch(() => ({}));
                    return { ok: res.ok, data };
                })
                .then(({ ok, data }) => {
                    this.parsingNotes = false;
                    if (!autoSubmitAi || !ok || !data.ok) {
                        window.hideLoading?.();
                    }

                    if (!ok || !data.ok) {
                        this.notesParseError = true;
                        this.notesParseMessage = data.message || 'Gagal memetakan catatan.';
                        return;
                    }

                    const fields = data.fields || {};
                    if (anamnesisOverride && !fields.anamnesis_type) fields.anamnesis_type = anamnesisOverride;
                    if (genderOverride && !fields.gender) fields.gender = genderOverride;
                    this.resetFormClinicalFields();
                    this.populateFormFields(fields);
                    this.syncExamImagesToManualForm();
                    if (data.extracted_exam_fields && Object.keys(data.extracted_exam_fields).length > 0) {
                        this.examStatusLabel = 'Dibaca oleh AI';
                    }
                    this.ensureRequiredFormDefaults();

                    this.tab = 'manual';
                    this.showAllSteps = true;
                    window.showToast?.({
                        type: 'success',
                        title: data.mode === 'ai' ? 'Narasi Profesional Tersusun' : 'Catatan Masuk ke Form',
                        message: data.message || 'Silakan cek sekilas lalu klik Simpan & Proses Narasi AI.',
                    });

                    if (autoSubmitAi) {
                        this.$nextTick(() => {
                            if (this.$refs.submitActionInput) this.$refs.submitActionInput.value = 'process_ai';
                            window.showLoading?.({
                                title: 'Menyusun Narasi Morning Report...',
                                message: 'Catatan sedang diolah oleh AI menjadi narasi Morning Report.',
                                steps: ['Menyimpan catatan SOAP', 'Menyusun narasi AI', 'Membuka halaman review'],
                            });
                            this.$refs.manualSoapForm?.submit();
                        });
                    }
                })
                .catch(() => {
                    this.parsingNotes = false;
                    window.hideLoading?.();
                    this.notesParseError = true;
                    this.notesParseMessage = 'Gagal menghubungi server.';
                });
        },
        examSlotRefs: {
            lab_blood: ['manualLabBlood', 'notesLabBlood'],
            lab_urine: ['manualLabUrine', 'notesLabUrine'],
            ekg: ['manualEkg', 'notesEkg'],
            cxr: ['manualCxr', 'notesCxr'],
        },
        mirrorFileInput(srcRef, dstRef) {
            const src = this.$refs[srcRef];
            const dst = this.$refs[dstRef];
            if (!src || !dst) return;
            if (!src.files || src.files.length === 0) {
                dst.value = '';
                return;
            }
            if (typeof DataTransfer === 'undefined') return;
            const dt = new DataTransfer();
            Array.from(src.files).forEach((f) => dt.items.add(f));
            dst.files = dt.files;
        },
        resetExamSlotText(slot) {
            if (slot === 'lab_blood') {
                this.examResult.lab_blood = '';
                this.examResult.lab_chemistry_summary = '';
                this.examResult.lab_blood_impression = '';
            } else if (slot === 'lab_urine') {
                this.examResult.lab_urine = '';
                this.examResult.lab_urine_impression = '';
            } else if (slot === 'ekg') {
                this.examResult.ekg_findings = '';
            } else if (slot === 'cxr') {
                this.examResult.cxr_findings = '';
            }
        },
        handleExamImageChange(slot, sourceRef, e) {
            const file = e.target.files?.[0];
            if (this.examPreviews[slot]) {
                URL.revokeObjectURL(this.examPreviews[slot]);
                this.examPreviews[slot] = null;
            }
            if (this.manualExamPreviews[slot]) {
                URL.revokeObjectURL(this.manualExamPreviews[slot]);
                this.manualExamPreviews[slot] = null;
            }
            this.examExtractError = '';
            const refs = this.examSlotRefs[slot] || [];
            if (!file) {
                refs.filter((r) => r !== sourceRef).forEach((r) => this.mirrorFileInput(sourceRef, r));
                this.resetExamSlotText(slot);
                this.refreshManualExamFileCount();
                return;
            }
            if (!['image/jpeg', 'image/png'].includes(file.type) && !/\.(jpg|jpeg|png)$/i.test(file.name)) {
                this.ocrError = true;
                this.ocrMessage = 'Gambar pemeriksaan harus berupa foto JPG, JPEG, atau PNG.';
                this.examExtractError = 'Foto pemeriksaan harus berupa JPG, JPEG, atau PNG.';
                e.target.value = '';
                refs.filter((r) => r !== sourceRef).forEach((r) => this.mirrorFileInput(sourceRef, r));
                this.refreshManualExamFileCount();
                return;
            }
            this.examPreviews[slot] = URL.createObjectURL(file);
            this.manualExamPreviews[slot] = URL.createObjectURL(file);
            refs.filter((r) => r !== sourceRef).forEach((r) => this.mirrorFileInput(sourceRef, r));
            this.resetExamSlotText(slot);
            this.showLabSection = true;
            this.refreshManualExamFileCount();
        },
        clearExamSlot(slot) {
            if (this.examPreviews[slot]) {
                URL.revokeObjectURL(this.examPreviews[slot]);
                this.examPreviews[slot] = null;
            }
            if (this.manualExamPreviews[slot]) {
                URL.revokeObjectURL(this.manualExamPreviews[slot]);
                this.manualExamPreviews[slot] = null;
            }
            (this.examSlotRefs[slot] || []).forEach((r) => {
                if (this.$refs[r]) {
                    this.$refs[r].value = '';
                }
            });
            this.resetExamSlotText(slot);
            this.refreshManualExamFileCount();
        },
        syncExamImagesToManualForm() {
            if (typeof DataTransfer === 'undefined') return;
            let hasAny = false;
            Object.entries(this.examSlotRefs).forEach(([slot, refs]) => {
                const [manualRef] = refs;
                const sourceRef = refs.find((r) => {
                    const el = this.$refs[r];
                    return el && el.files && el.files.length > 0;
                });
                if (!sourceRef || !manualRef) return;
                const srcEl = this.$refs[sourceRef];
                if (sourceRef !== manualRef) {
                    this.mirrorFileInput(sourceRef, manualRef);
                }
                if (this.manualExamPreviews[slot]) {
                    URL.revokeObjectURL(this.manualExamPreviews[slot]);
                }
                this.manualExamPreviews[slot] = URL.createObjectURL(srcEl.files[0]);
                hasAny = true;
            });
            if (hasAny) {
                this.showLabSection = true;
                this.refreshManualExamFileCount();
            }
        },
        refreshManualExamFileCount() {
            const refs = ['manualLabBlood', 'manualLabUrine', 'manualEkg', 'manualCxr'];
            this.manualExamFileCount = refs.reduce((count, r) => {
                const el = this.$refs[r];
                return count + (el && el.files && el.files.length > 0 ? 1 : 0);
            }, 0);
        },
        handleManualExamImage(slot, e) {
            const [manualRef] = this.examSlotRefs[slot] || [];
            this.handleExamImageChange(slot, manualRef || 'manualLabBlood', e);
        },
        clearManualExamImage(slot, refName) {
            this.clearExamSlot(slot);
        },
        applyExamFields(fields) {
            if (!fields || typeof fields !== 'object') return;
            const keys = [
                'lab_blood',
                'lab_chemistry_summary',
                'lab_blood_impression',
                'lab_urine',
                'lab_urine_impression',
                'ekg_findings',
                'cxr_findings',
                'supporting_examination',
            ];
            let changed = false;
            keys.forEach((k) => {
                if (fields[k] !== undefined && fields[k] !== null && String(fields[k]).trim() !== '') {
                    this.examResult[k] = String(fields[k]);
                    changed = true;
                }
            });
            if (changed) {
                this.showLabSection = true;
            }
        },
        extractExamsWithAi() {
            if (!config.extractExamsUrl) return;
            const pairs = [
                ['lab_blood_image', 'manualLabBlood'],
                ['lab_urine_image', 'manualLabUrine'],
                ['ekg_image', 'manualEkg'],
                ['cxr_image', 'manualCxr'],
            ];
            const formData = new FormData();
            let count = 0;
            pairs.forEach(([fieldName, refName]) => {
                const input = this.$refs[refName];
                if (input && !input.disabled && input.files && input.files.length > 0) {
                    formData.append(fieldName, input.files[0]);
                    count++;
                }
            });
            if (count === 0) {
                this.examExtractError = 'Unggah minimal satu foto hasil pemeriksaan (Lab Darah, Urinalisa, EKG, atau CXR) terlebih dahulu.';
                return;
            }

            this.extractingExams = true;
            this.examExtractError = '';

            window.showLoading?.({
                title: 'Membaca Foto Pemeriksaan dengan AI...',
                message: `AI sedang menganalisis ${count} foto hasil pemeriksaan penunjang.`,
                steps: ['Mengunggah foto pemeriksaan', 'Mengekstrak angka & temuan abnormal', 'Menyusun kesan klinis AI'],
            });

            fetch(config.extractExamsUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': config.csrfToken,
                    'Accept': 'application/json',
                },
                body: formData,
            })
                .then(async (res) => {
                    const data = await res.json().catch(() => ({}));
                    return { ok: res.ok, data };
                })
                .then(({ ok, data }) => {
                    this.extractingExams = false;
                    window.hideLoading?.();

                    if (!ok || !data.ok) {
                        this.examExtractError = data.message || 'Gagal membaca foto pemeriksaan dengan AI.';
                        return;
                    }

                    this.applyExamFields(data.fields);
                    this.examStatusLabel = 'Dibaca oleh AI';
                    this.$nextTick(() => window.refreshLucideIcons?.());

                    window.showToast?.({
                        type: 'success',
                        title: 'Penunjang Dibaca AI',
                        message: data.message || 'Hasil pemeriksaan penunjang berhasil dibaca otomatis oleh AI.',
                    });
                })
                .catch(() => {
                    this.extractingExams = false;
                    window.hideLoading?.();
                    this.examExtractError = 'Gagal menghubungi server saat membaca foto pemeriksaan.';
                });
        },
        applyAssessmentPlanning(ap) {
            if (!ap || typeof ap !== 'object') return;
            const normDx = (v) => ({
                name: v?.name || '',
                pdx: v?.pdx || '',
                ptx: v?.ptx || '',
                pmx: v?.pmx || '',
                education: v?.education || '',
            });
            const dxPrimary = normDx(ap.dx_primary || {
                name: ap.diagnosis || '',
                pdx: ap.diagnostic_plan || '',
                ptx: ap.therapy || '',
                pmx: ap.monitoring_plan || '',
                education: ap.education || '',
            });
            this.apResult = {
                temporary_problem_list: ap.temporary_problem_list || '',
                permanent_problem_list: ap.permanent_problem_list || '',
                diagnosis: ap.diagnosis || dxPrimary.name || '',
                diagnostic_plan: ap.diagnostic_plan || dxPrimary.pdx || '',
                therapy: ap.therapy || dxPrimary.ptx || '',
                monitoring_plan: ap.monitoring_plan || dxPrimary.pmx || '',
                education: ap.education || dxPrimary.education || '',
                medication_plan: ap.medication_plan || '',
                secondary_diagnoses: ap.secondary_diagnoses || '',
                complication_diagnoses: ap.complication_diagnoses || '',
                differential_diagnosis: ap.differential_diagnosis || '',
                follow_up_plan: ap.follow_up_plan || '',
                dx_primary: dxPrimary,
                dx_secondary_1: normDx(ap.dx_secondary_1),
                dx_secondary_2: normDx(ap.dx_secondary_2),
                dx_secondary_3: normDx(ap.dx_secondary_3),
                dx_complication: normDx(ap.dx_complication),
            };
        },
        generateAssessmentWithAi() {
            if (!this.$refs.manualSoapForm || !config.generateAssessmentUrl) return;
            this.generatingAp = true;
            this.apError = '';

            const formData = new FormData(this.$refs.manualSoapForm);
            formData.delete('_method');

            window.showLoading?.({
                title: 'Menyusun Diagnosis & Terapi AI...',
                message: 'AI sedang menganalisis data Pasien, Subjective, Objective, dan hasil pemeriksaan lab/penunjang.',
                steps: ['Membaca data SOAP & hasil lab', 'Menyusun daftar masalah & diagnosis', 'Menyiapkan rencana Pdx/Ptx/Pmx/Edukasi'],
            });

            fetch(config.generateAssessmentUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': config.csrfToken,
                    'Accept': 'application/json',
                },
                body: formData,
            })
                .then(async (res) => {
                    const data = await res.json().catch(() => ({}));
                    return { ok: res.ok, data };
                })
                .then(({ ok, data }) => {
                    this.generatingAp = false;
                    window.hideLoading?.();

                    if (!ok || !data.ok) {
                        this.apError = data.message || 'Gagal menyusun Diagnosis & Terapi dengan AI.';
                        return;
                    }

                    if (data.extracted_exam_fields && typeof data.extracted_exam_fields === 'object') {
                        this.applyExamFields(data.extracted_exam_fields);
                        if (Object.keys(data.extracted_exam_fields).length > 0 && !this.examStatusLabel) {
                            this.examStatusLabel = 'Dibaca oleh AI';
                        }
                    }

                    this.applyAssessmentPlanning(data.assessment_planning);
                    this.apStatusLabel = data.mode === 'success' ? 'Disusun oleh AI' : 'Mode Lokal Fallback';
                    this.$nextTick(() => window.refreshLucideIcons?.());

                    window.showToast?.({
                        type: 'success',
                        title: 'Diagnosis & Terapi Tersusun',
                        message: data.message || 'Diagnosis & Terapi berhasil disusun oleh AI.',
                    });
                })
                .catch(() => {
                    this.generatingAp = false;
                    window.hideLoading?.();
                    this.apError = 'Gagal menghubungi server saat menyusun Diagnosis & Terapi.';
                });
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
                'department', 'exam_date'
            ];
            map.forEach((key) => {
                const el = document.getElementById('field_' + key);
                if (el && fields[key] !== undefined && fields[key] !== null && fields[key] !== '') {
                    el.value = fields[key];
                }
            });

            this.applyExamFields(fields);
            if (this.hasExamResult && !this.examStatusLabel) {
                this.examStatusLabel = 'Data Terisi (AI)';
            }

            const apPayload = {
                temporary_problem_list: fields.temporary_problem_list ?? this.apResult.temporary_problem_list,
                permanent_problem_list: fields.permanent_problem_list ?? this.apResult.permanent_problem_list,
                diagnosis: fields.diagnosis ?? this.apResult.diagnosis,
                diagnostic_plan: fields.diagnostic_plan ?? this.apResult.diagnostic_plan,
                therapy: fields.therapy ?? this.apResult.therapy,
                monitoring_plan: fields.monitoring_plan ?? this.apResult.monitoring_plan,
                education: fields.education ?? this.apResult.education,
                medication_plan: fields.medication_plan ?? this.apResult.medication_plan,
                secondary_diagnoses: fields.secondary_diagnoses ?? this.apResult.secondary_diagnoses,
                complication_diagnoses: fields.complication_diagnoses ?? this.apResult.complication_diagnoses,
                differential_diagnosis: fields.differential_diagnosis ?? this.apResult.differential_diagnosis,
                follow_up_plan: fields.follow_up_plan ?? this.apResult.follow_up_plan,
                dx_primary: {
                    name: fields.diagnosis ?? this.apResult.dx_primary.name,
                    pdx: fields.diagnostic_plan ?? this.apResult.dx_primary.pdx,
                    ptx: fields.therapy ?? this.apResult.dx_primary.ptx,
                    pmx: fields.monitoring_plan ?? this.apResult.dx_primary.pmx,
                    education: fields.education ?? this.apResult.dx_primary.education,
                },
                dx_secondary_1: {
                    name: fields.dx_secondary_1_name ?? this.apResult.dx_secondary_1.name,
                    pdx: fields.dx_secondary_1_pdx ?? this.apResult.dx_secondary_1.pdx,
                    ptx: fields.dx_secondary_1_ptx ?? this.apResult.dx_secondary_1.ptx,
                    pmx: fields.dx_secondary_1_pmx ?? this.apResult.dx_secondary_1.pmx,
                    education: fields.dx_secondary_1_education ?? this.apResult.dx_secondary_1.education,
                },
                dx_secondary_2: {
                    name: fields.dx_secondary_2_name ?? this.apResult.dx_secondary_2.name,
                    pdx: fields.dx_secondary_2_pdx ?? this.apResult.dx_secondary_2.pdx,
                    ptx: fields.dx_secondary_2_ptx ?? this.apResult.dx_secondary_2.ptx,
                    pmx: fields.dx_secondary_2_pmx ?? this.apResult.dx_secondary_2.pmx,
                    education: fields.dx_secondary_2_education ?? this.apResult.dx_secondary_2.education,
                },
                dx_secondary_3: {
                    name: fields.dx_secondary_3_name ?? this.apResult.dx_secondary_3.name,
                    pdx: fields.dx_secondary_3_pdx ?? this.apResult.dx_secondary_3.pdx,
                    ptx: fields.dx_secondary_3_ptx ?? this.apResult.dx_secondary_3.ptx,
                    pmx: fields.dx_secondary_3_pmx ?? this.apResult.dx_secondary_3.pmx,
                    education: fields.dx_secondary_3_education ?? this.apResult.dx_secondary_3.education,
                },
                dx_complication: {
                    name: fields.dx_complication_name ?? this.apResult.dx_complication.name,
                    pdx: fields.dx_complication_pdx ?? this.apResult.dx_complication.pdx,
                    ptx: fields.dx_complication_ptx ?? this.apResult.dx_complication.ptx,
                    pmx: fields.dx_complication_pmx ?? this.apResult.dx_complication.pmx,
                    education: fields.dx_complication_education ?? this.apResult.dx_complication.education,
                },
            };
            this.applyAssessmentPlanning(apPayload);
            if (this.hasApResult && !this.apStatusLabel) {
                this.apStatusLabel = 'Data Terisi (Siap Diproses AI)';
            }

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
        }
    };
}
</script>
