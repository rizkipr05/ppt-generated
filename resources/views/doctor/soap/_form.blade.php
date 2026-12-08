@php
    $detail = $soapRecord?->detail;
    $isCreate = $soapRecord === null;
    $existingPatientId = old('patient_id', $soapRecord?->patient_id ?? $patients->first()?->id);
    $initialPatientMode = old('patient_mode', $isCreate ? 'new' : ($patients->isEmpty() ? 'new' : 'existing'));
    $startMethod = $isCreate ? old('input_method', $initialMethod ?? 'manual') : 'manual';
    $savedChecklist = old('physical_exam_checklist', $detail?->physical_exam_checklist ? json_encode($detail->physical_exam_checklist) : '');
    $hasLabInitial = (bool) ($detail?->lab_blood || $detail?->lab_urine || $detail?->ekg_findings || $detail?->cxr_findings || $detail?->supporting_examination);
    $hasExtraApInitial = (bool) ($detail?->complication_diagnoses || $detail?->differential_diagnosis || $detail?->temporary_problem_list || $detail?->permanent_problem_list || $detail?->monitoring_plan || $detail?->education || $detail?->follow_up_plan);
    $templateList = $templates ?? collect();
    $templateExamSlotMap = $templateList->mapWithKeys(fn ($tpl): array => [
        (string) $tpl->id => ($tpl->slide_count >= 15 || str_contains((string) $tpl->file_path, '15')),
    ])->all();
    $activeTemplateId = (string) old('preferred_ppt_template_id', ($selectedTemplate?->id ?? $selectedTemplateId ?? $templateList->firstWhere('is_active', true)?->id ?? $templateList->first()?->id ?? ''));
@endphp

<div x-data="soapFormManager({
    initialTab: @js($startMethod),
    patientMode: @js($initialPatientMode),
    maxUploadMb: {{ (int) $maxUploadMb }},
    extractUrl: @js(route('doctor.soap.extract-ocr')),
    parseNotesUrl: @js(route('doctor.soap.parse-notes')),
    csrfToken: @js(csrf_token()),
    savedChecklistRaw: @js($savedChecklist),
    hasLabInitial: @js($hasLabInitial),
    hasExtraApInitial: @js($hasExtraApInitial),
    selectedTemplateId: @js($activeTemplateId),
    templateExamSlotMap: @js($templateExamSlotMap)
})" class="space-y-4">

    @if($isCreate)
        {{-- Top Bar: Pilihan Cara Input SOAP yang Jelas & Ramah Pengguna --}}
        <div class="space-y-2.5">
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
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

                <button type="button" @click="setTab('ocr')"
                        :class="tab === 'ocr' ? 'border-[#2563EB] bg-blue-50/70 ring-2 ring-[#2563EB]/15' : 'border-[#E2E8F0] bg-white hover:border-slate-300'"
                        class="p-3 rounded-[12px] border text-left transition-all cursor-pointer flex items-start gap-3">
                    <span :class="tab === 'ocr' ? 'bg-[#2563EB] text-white' : 'bg-slate-100 text-slate-600'"
                          class="w-9 h-9 rounded-[10px] flex items-center justify-center shrink-0 transition-colors">
                        <i data-lucide="image-plus" class="w-4 h-4"></i>
                    </span>
                    <div class="min-w-0">
                        <p class="text-xs sm:text-sm font-bold text-[#1E293B]">Upload Foto</p>
                        <p class="text-[11px] text-slate-500 mt-0.5">Unggah banyak foto SOAP &amp; hasil pemeriksaan</p>
                    </div>
                </button>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-1.5 text-xs">
                <span class="text-slate-500">Isi contoh cepat:</span>
                <button type="button" @click="fillPresetCase('case1')" class="btn-secondary text-[11px] py-1 px-2.5">Kasus 1</button>
                <button type="button" @click="fillPresetCase('case2')" class="btn-secondary text-[11px] py-1 px-2.5">Kasus 2</button>
                <button type="button" @click="fillPresetCase('case3')" class="btn-secondary text-[11px] py-1 px-2.5">Kasus 3</button>
            </div>
        </div>

        {{-- Mode 2: Tempel Catatan Mentah --}}
        <div x-show="tab === 'notes'" x-cloak>
            <x-card title="Tempel Catatan Anamnesis (Apple Notes / WhatsApp)" subtitle="Copy-paste catatan bernomor dari HP — sistem otomatis memasukkan ke kolom SOAP">
                <div class="space-y-3">
                    <div class="flex flex-wrap items-center gap-1.5 text-xs">
                        <span class="text-slate-500">Coba teks contoh:</span>
                        <button type="button" @click="loadSampleCaseText('case1')" class="px-2.5 py-1 rounded-md border border-slate-200 bg-slate-50 hover:bg-slate-100 font-medium cursor-pointer">Penurunan Kesadaran</button>
                        <button type="button" @click="loadSampleCaseText('case2')" class="px-2.5 py-1 rounded-md border border-slate-200 bg-slate-50 hover:bg-slate-100 font-medium cursor-pointer">Sesak &amp; Edema (+/+)</button>
                        <button type="button" @click="loadSampleCaseText('case3')" class="px-2.5 py-1 rounded-md border border-slate-200 bg-slate-50 hover:bg-slate-100 font-medium cursor-pointer">Sesak &amp; Batuk Darah</button>
                    </div>

                    <textarea x-model="rawNotesText" rows="11" class="saas-input font-mono text-xs leading-relaxed"
                              placeholder="1. Nama: ...&#10;2. Usia: ...&#10;3. No RM: ...&#10;8. Keluhan Utama: sesak&#10;onset: 1 minggu&#10;kronologi: ...&#10;faktor (-) duduk lebih enak&#10;faktor (+) tiduran&#10;gejala lainnya ...&#10;9. Riwayat penyakit dahulu: ...&#10;10. Riwayat RMS: ...&#10;15. Pemeriksaan fisik ..."></textarea>

                    <template x-if="notesParseMessage">
                        <div class="rounded-[10px] border px-3.5 py-2.5 text-xs"
                             :class="notesParseError ? 'bg-rose-50 border-rose-200 text-rose-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'">
                            <span x-text="notesParseMessage"></span>
                        </div>
                    </template>

                    <div class="flex flex-wrap justify-end gap-2">
                        <button type="button" @click="parseRawNotes(false)" :disabled="parsingNotes" class="btn-secondary text-xs">
                            <i data-lucide="arrow-down-to-line" class="w-4 h-4"></i> Masukkan ke Form
                        </button>
                        <button type="button" @click="parseRawNotes(true)" :disabled="parsingNotes" class="btn-primary text-xs">
                            <i data-lucide="sparkles" class="w-4 h-4"></i> Langsung Proses AI
                        </button>
                    </div>
                </div>
            </x-card>
        </div>

        {{-- Mode 3: Upload Banyak Foto (OCR) + Edit Form + Upload Gambar Pemeriksaan --}}
        <div x-show="tab === 'ocr'" x-cloak>
            <x-card title="Upload Foto Catatan SOAP" subtitle="Mendukung banyak foto sekaligus (JPG, JPEG, PNG — Maks. {{ $maxUploadMb }} MB/foto). PDF tidak didukung.">
                <form x-ref="ocrAutoForm" method="POST" action="{{ route('doctor.soap.upload-generate') }}" enctype="multipart/form-data" class="space-y-4 w-full">
                    @csrf
                    <input type="hidden" name="preferred_ppt_template_id" value="{{ $selectedTemplate?->id ?? $selectedTemplateId }}">

                    <div class="w-full grid grid-cols-1 lg:grid-cols-12 gap-4">
                        {{-- Dropzone Multi-Foto --}}
                        <div class="lg:col-span-5">
                            <div @dragover.prevent="dragging = true"
                                 @dragleave.prevent="dragging = false"
                                 @drop.prevent="handleDrop($event)"
                                 :class="dragging ? 'border-[#2563EB] bg-blue-50/50' : 'border-slate-300 bg-[#F8FAFC]'"
                                 class="border-2 border-dashed rounded-[12px] p-6 text-center flex flex-col items-center justify-center h-full min-h-[200px]">
                                <i data-lucide="images" class="w-8 h-8 text-[#2563EB] mb-2"></i>
                                <p class="text-sm font-semibold text-[#1E293B]">Seret banyak foto SOAP ke sini</p>
                                <p class="text-xs text-slate-500 mt-0.5">Hanya foto JPG, JPEG, atau PNG (maks. 10 foto)</p>
                                <label class="mt-3 inline-flex btn-primary text-xs cursor-pointer">
                                    <i data-lucide="folder-open" class="w-4 h-4"></i> Pilih Foto (Bisa Banyak)
                                    <input type="file" name="soap_documents[]" x-ref="ocrInput" @change="handleFileSelect($event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" multiple class="hidden">
                                </label>
                                <template x-if="ocrMessage">
                                    <p class="mt-2 text-xs font-medium" :class="ocrError ? 'text-rose-600' : 'text-emerald-600'" x-text="ocrMessage"></p>
                                </template>
                            </div>
                        </div>

                        {{-- Preview Grid Banyak Foto --}}
                        <div class="lg:col-span-7 border border-[#E2E8F0] rounded-[12px] bg-[#F8FAFC] p-3 flex flex-col min-h-[200px]">
                            <div class="flex items-center justify-between gap-2 pb-2 mb-2 border-b border-slate-200/80">
                                <span class="text-xs font-semibold text-slate-700" x-text="selectedFiles.length > 0 ? selectedFiles.length + ' foto SOAP dipilih' : 'Preview Foto SOAP'"></span>
                                <button type="button" x-show="selectedFiles.length > 0" @click="clearOcrFiles()" class="text-[11px] font-medium text-rose-600 hover:underline cursor-pointer">
                                    Hapus Semua
                                </button>
                            </div>

                            <template x-if="selectedFiles.length === 0">
                                <div class="flex-1 flex flex-col items-center justify-center text-center py-6">
                                    <i data-lucide="image" class="w-7 h-7 text-slate-300 mb-1.5"></i>
                                    <p class="text-xs text-slate-400">Preview foto catatan SOAP akan muncul di sini</p>
                                </div>
                            </template>

                            <div x-show="selectedFiles.length > 0" class="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                                <template x-for="(item, idx) in selectedFiles" :key="item.url">
                                    <div class="relative group rounded-[10px] border border-slate-200 bg-white p-1.5 shadow-2xs">
                                        <span class="absolute top-2.5 left-2.5 px-1.5 py-0.5 rounded bg-slate-900/75 text-white text-[10px] font-semibold" x-text="'Foto ' + (idx + 1)"></span>
                                        <button type="button" @click="removeOcrFile(idx)"
                                                title="Hapus foto ini"
                                                class="absolute -top-2 -right-2 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow hover:bg-rose-700 cursor-pointer z-10">
                                            &times;
                                        </button>
                                        <img :src="item.url" :alt="item.name" class="w-full h-24 object-cover rounded-[7px] bg-slate-100">
                                        <div class="mt-1 px-0.5">
                                            <p class="text-[11px] font-medium text-slate-700 truncate" x-text="item.name"></p>
                                            <p class="text-[10px] text-slate-400" x-text="item.sizeLabel"></p>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    {{-- Menu Upload Gambar Pemeriksaan Penunjang --}}
                    <div class="rounded-[12px] border border-[#E2E8F0] bg-[#F8FAFC] p-3.5">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                            <div>
                                <h4 class="text-xs font-bold text-[#1E293B]">Upload Gambar Pemeriksaan Penunjang</h4>
                                <p class="text-[11px] text-slate-500" x-text="hasFourExamSlots ? 'PPT 1 (15 Slide) memiliki 4 tempat upload gambar pemeriksaan (Lab Darah, Lab Urinalisa, EKG, CXR) yang masuk ke masing-masing slide.' : 'PPT 2 (12 Slide) memiliki 2 tempat upload gambar pemeriksaan (Lab Darah & Lab Urinalisa) yang masuk ke masing-masing slide.'"></p>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3" :class="hasFourExamSlots ? 'lg:grid-cols-4' : 'lg:grid-cols-2'">
                            <div class="bg-white rounded-[10px] border border-slate-200 p-2.5 flex flex-col justify-between gap-2">
                                <div>
                                    <label class="saas-label">1. Foto Lab Darah &amp; Kimia <span class="text-[10px] font-normal text-slate-400">(Slide 6)</span></label>
                                    <input type="file" name="lab_blood_image" x-ref="ocrLabBlood" @change="previewExamImage('lab_blood', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-1 py-1">
                                </div>
                                <template x-if="examPreviews.lab_blood">
                                    <div class="relative rounded-lg border border-slate-200 p-1 bg-slate-50">
                                        <button type="button" @click="clearExamImage('lab_blood', 'ocrLabBlood')" class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow cursor-pointer">&times;</button>
                                        <img :src="examPreviews.lab_blood" alt="Preview Lab Darah" class="w-full h-20 object-cover rounded">
                                    </div>
                                </template>
                            </div>
                            <div class="bg-white rounded-[10px] border border-slate-200 p-2.5 flex flex-col justify-between gap-2">
                                <div>
                                    <label class="saas-label">2. Foto Lab Urinalisa <span class="text-[10px] font-normal text-slate-400">(Slide 7)</span></label>
                                    <input type="file" name="lab_urine_image" x-ref="ocrLabUrine" @change="previewExamImage('lab_urine', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-1 py-1">
                                </div>
                                <template x-if="examPreviews.lab_urine">
                                    <div class="relative rounded-lg border border-slate-200 p-1 bg-slate-50">
                                        <button type="button" @click="clearExamImage('lab_urine', 'ocrLabUrine')" class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow cursor-pointer">&times;</button>
                                        <img :src="examPreviews.lab_urine" alt="Preview Lab Urinalisa" class="w-full h-20 object-cover rounded">
                                    </div>
                                </template>
                            </div>
                            <div x-show="hasFourExamSlots" x-cloak class="bg-white rounded-[10px] border border-slate-200 p-2.5 flex flex-col justify-between gap-2">
                                <div>
                                    <label class="saas-label">3. Foto EKG <span class="text-[10px] font-normal text-slate-400">(Slide 8)</span></label>
                                    <input type="file" name="ekg_image" x-ref="ocrEkg" :disabled="!hasFourExamSlots" @change="previewExamImage('ekg', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-1 py-1">
                                </div>
                                <template x-if="examPreviews.ekg">
                                    <div class="relative rounded-lg border border-slate-200 p-1 bg-slate-50">
                                        <button type="button" @click="clearExamImage('ekg', 'ocrEkg')" class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow cursor-pointer">&times;</button>
                                        <img :src="examPreviews.ekg" alt="Preview EKG" class="w-full h-20 object-cover rounded">
                                    </div>
                                </template>
                            </div>
                            <div x-show="hasFourExamSlots" x-cloak class="bg-white rounded-[10px] border border-slate-200 p-2.5 flex flex-col justify-between gap-2">
                                <div>
                                    <label class="saas-label">4. Foto CXR / Rontgen Toraks <span class="text-[10px] font-normal text-slate-400">(Slide 9)</span></label>
                                    <input type="file" name="cxr_image" x-ref="ocrCxr" :disabled="!hasFourExamSlots" @change="previewExamImage('cxr', $event)" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-1 py-1">
                                </div>
                                <template x-if="examPreviews.cxr">
                                    <div class="relative rounded-lg border border-slate-200 p-1 bg-slate-50">
                                        <button type="button" @click="clearExamImage('cxr', 'ocrCxr')" class="absolute -top-1.5 -right-1.5 w-5 h-5 rounded-full bg-rose-600 text-white text-xs font-bold flex items-center justify-center shadow cursor-pointer">&times;</button>
                                        <img :src="examPreviews.cxr" alt="Preview CXR" class="w-full h-20 object-cover rounded">
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    {{-- Menu Edit Form & Proses AI --}}
                    <div class="pt-2 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2.5">
                        <button type="button" @click="switchToManualForm()" class="btn-secondary text-xs">
                            <i data-lucide="file-pen-line" class="w-4 h-4"></i> Edit Form Manual
                        </button>

                        <div class="flex flex-wrap items-center gap-2">
                            <button type="button" @click="extractOcrToForm()" :disabled="selectedFiles.length === 0 || extractingOcr"
                                    class="btn-secondary text-xs disabled:opacity-50 disabled:cursor-not-allowed">
                                <i data-lucide="clipboard-edit" class="w-4 h-4"></i>
                                <span x-text="extractingOcr ? 'Mengekstrak Foto...' : 'Ekstrak & Edit Form'"></span>
                            </button>
                            <button type="button" @click="submitOcrAutoGenerate()" :disabled="selectedFiles.length === 0 || uploading"
                                    class="btn-primary text-xs disabled:opacity-50 disabled:cursor-not-allowed">
                                <i data-lucide="sparkles" class="w-4 h-4"></i> Langsung Proses AI
                            </button>
                        </div>
                    </div>
                </form>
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
                        <label class="saas-label">Tanggal Periksa *</label>
                        <input type="date" name="exam_date" id="field_exam_date" value="{{ old('exam_date', $soapRecord?->exam_date?->format('Y-m-d') ?? now()->format('Y-m-d')) }}" required class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Ruangan / Departemen *</label>
                        <input type="text" name="department" id="field_department" value="{{ old('department', $soapRecord?->department ?? ($doctor->department ?: 'Penyakit Dalam')) }}" required class="saas-input">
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

                    {{-- Riwayat Medis Ringkas 3 Kolom --}}
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                        <div>
                            <label class="saas-label">R. Penyakit Dahulu (RPD)</label>
                            <input type="text" name="past_medical_history" id="field_past_medical_history" value="{{ old('past_medical_history', $detail?->past_medical_history) }}" class="saas-input text-xs" placeholder="DM, HT, stroke...">
                        </div>
                        <div>
                            <label class="saas-label">Riwayat RMS / Opname</label>
                            <input type="text" name="hospitalization_history" id="field_hospitalization_history" value="{{ old('hospitalization_history', $detail?->hospitalization_history) }}" class="saas-input text-xs" placeholder="2 minggu lalu opname...">
                        </div>
                        <div>
                            <label class="saas-label">R. Penyakit Keluarga</label>
                            <input type="text" name="family_history" id="field_family_history" value="{{ old('family_history', $detail?->family_history) }}" class="saas-input text-xs" placeholder="Ibu DM / HT...">
                        </div>
                        <div>
                            <label class="saas-label">R. Pengobatan (RPO)</label>
                            <input type="text" name="medication_history" id="field_medication_history" value="{{ old('medication_history', $detail?->medication_history) }}" class="saas-input text-xs" placeholder="Metformin, amlodipin...">
                        </div>
                        <div>
                            <label class="saas-label">Riwayat Alergi</label>
                            <input type="text" name="allergy_history" id="field_allergy_history" value="{{ old('allergy_history', $detail?->allergy_history) }}" class="saas-input text-xs" placeholder="Disangkal">
                        </div>
                        <div>
                            <label class="saas-label">Riwayat Sosial</label>
                            <input type="text" name="social_history" id="field_social_history" value="{{ old('social_history', $detail?->social_history) }}" class="saas-input text-xs" placeholder="Rokok, kopi, aktivitas...">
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

                    {{-- Accordion Pemeriksaan Penunjang (Disesuaikan dengan Slide Template PPT) --}}
                    <div class="rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC]">
                        <button type="button" @click="showLabSection = !showLabSection"
                                class="w-full px-3.5 py-2.5 flex items-center justify-between text-xs font-semibold text-slate-700 cursor-pointer">
                            <span x-text="hasFourExamSlots ? 'Pemeriksaan Penunjang: Lab Darah, Urin, EKG, Foto Toraks — 4 Slide' : 'Pemeriksaan Penunjang: Lab Darah & Lab Urinalisa — 2 Slide'"></span>
                            <span class="text-[#2563EB]" x-text="showLabSection ? 'Sembunyikan ▲' : 'Buka Input Penunjang ▼'"></span>
                        </button>
                        <div x-show="showLabSection" x-cloak class="p-3.5 pt-1 border-t border-[#E2E8F0] bg-white grid grid-cols-1 md:grid-cols-2 gap-3">
                            <div>
                                <label class="saas-label">1. Lab Darah &amp; Kimia <span class="text-[10px] font-normal text-slate-400">(Slide 6)</span></label>
                                <textarea name="lab_blood" id="field_lab_blood" rows="2" class="saas-input text-xs">{{ old('lab_blood', $detail?->lab_blood) }}</textarea>
                                <input type="file" name="lab_blood_image" x-ref="manualLabBlood" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-1 py-1">
                            </div>
                            <div>
                                <label class="saas-label">2. Lab Urinalisa <span class="text-[10px] font-normal text-slate-400">(Slide 7)</span></label>
                                <textarea name="lab_urine" id="field_lab_urine" rows="2" class="saas-input text-xs">{{ old('lab_urine', $detail?->lab_urine) }}</textarea>
                                <input type="file" name="lab_urine_image" x-ref="manualLabUrine" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-1 py-1">
                            </div>
                            <div x-show="hasFourExamSlots" x-cloak>
                                <label class="saas-label">3. EKG <span class="text-[10px] font-normal text-slate-400">(Slide 8)</span></label>
                                <textarea name="ekg_findings" id="field_ekg_findings" :disabled="!hasFourExamSlots" rows="2" class="saas-input text-xs">{{ old('ekg_findings', $detail?->ekg_findings) }}</textarea>
                                <input :disabled="!hasFourExamSlots" type="file" name="ekg_image" x-ref="manualEkg" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-1 py-1">
                            </div>
                            <div x-show="hasFourExamSlots" x-cloak>
                                <label class="saas-label">4. CXR / Rontgen Toraks <span class="text-[10px] font-normal text-slate-400">(Slide 9)</span></label>
                                <textarea name="cxr_findings" id="field_cxr_findings" :disabled="!hasFourExamSlots" rows="2" class="saas-input text-xs">{{ old('cxr_findings', $detail?->cxr_findings) }}</textarea>
                                <input :disabled="!hasFourExamSlots" type="file" name="cxr_image" x-ref="manualCxr" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="saas-input text-[11px] mt-1 py-1">
                            </div>
                            <div class="md:col-span-2">
                                <label class="saas-label">Penunjang Lainnya</label>
                                <input type="text" name="supporting_examination" id="field_supporting_examination" value="{{ old('supporting_examination', $detail?->supporting_examination) }}" class="saas-input text-xs">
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

        {{-- STEP 4: ASSESSMENT & PLANNING DIGABUNG RINGKAS --}}
        <div x-show="showAllSteps || activeStep === 'ap'" x-cloak>
            <x-card title="4. Assessment (A) & Planning (P)" subtitle="Diagnosis kerja dan rencana terapi utama">
                <div class="space-y-3.5">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label class="saas-label">Diagnosis Utama (Dx Utama)</label>
                            <textarea name="diagnosis" id="field_diagnosis" rows="2" class="saas-input text-xs font-medium" placeholder="Mis. CKD Stage V + Overload Cairan">{{ old('diagnosis', $detail?->diagnosis) }}</textarea>
                        </div>
                        <div>
                            <label class="saas-label">Diagnosis Sekunder (pisahkan baris/titik koma)</label>
                            <textarea name="secondary_diagnoses" id="field_secondary_diagnoses" rows="2" class="saas-input text-xs" placeholder="DM Tipe 2; Hipertensi">{{ old('secondary_diagnoses', $detail?->secondary_diagnoses) }}</textarea>
                        </div>
                        <div>
                            <label class="saas-label">Rencana Pemeriksaan (Pdx)</label>
                            <textarea name="diagnostic_plan" id="field_diagnostic_plan" rows="2" class="saas-input text-xs" placeholder="DL, Ureum/Kreatinin, Elektrolit, EKG, CXR...">{{ old('diagnostic_plan', $detail?->diagnostic_plan) }}</textarea>
                        </div>
                        <div>
                            <label class="saas-label">Terapi &amp; Tatalaksana (Ptx)</label>
                            <textarea name="therapy" id="field_therapy" rows="2" class="saas-input text-xs" placeholder="O2 nasal kanul, IVFD, injeksi/obat utama...">{{ old('therapy', $detail?->therapy) }}</textarea>
                        </div>
                        <div class="md:col-span-2">
                            <label class="saas-label">Obat / Resep Lanjutan (Opsional)</label>
                            <input type="text" name="medication_plan" id="field_medication_plan" value="{{ old('medication_plan', $detail?->medication_plan) }}" class="saas-input text-xs" placeholder="Rincian obat oral/pulang bila ada...">
                        </div>
                    </div>

                    {{-- Kolom Tambahan A & P dibuat lipat --}}
                    <div class="rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC]">
                        <button type="button" @click="showExtraAp = !showExtraAp"
                                class="w-full px-3.5 py-2 flex items-center justify-between text-xs font-semibold text-slate-600 cursor-pointer">
                            <span>Detail Tambahan: Komplikasi, DD, Problem List, Monitoring &amp; Edukasi (Opsional)</span>
                            <span class="text-[#2563EB]" x-text="showExtraAp ? 'Tutup ▲' : 'Buka ▼'"></span>
                        </button>
                        <div x-show="showExtraAp" x-cloak class="p-3.5 border-t border-[#E2E8F0] bg-white grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                            <div>
                                <label class="saas-label">Dx Komplikasi</label>
                                <input type="text" name="complication_diagnoses" id="field_complication_diagnoses" value="{{ old('complication_diagnoses', $detail?->complication_diagnoses) }}" class="saas-input text-xs">
                            </div>
                            <div>
                                <label class="saas-label">Diagnosis Banding</label>
                                <input type="text" name="differential_diagnosis" id="field_differential_diagnosis" value="{{ old('differential_diagnosis', $detail?->differential_diagnosis) }}" class="saas-input text-xs">
                            </div>
                            <div>
                                <label class="saas-label">Monitoring (Pmx)</label>
                                <input type="text" name="monitoring_plan" id="field_monitoring_plan" value="{{ old('monitoring_plan', $detail?->monitoring_plan) }}" class="saas-input text-xs" placeholder="TTV, balans cairan...">
                            </div>
                            <div>
                                <label class="saas-label">Temporary Problem List</label>
                                <input type="text" name="temporary_problem_list" id="field_temporary_problem_list" value="{{ old('temporary_problem_list', $detail?->temporary_problem_list) }}" class="saas-input text-xs">
                            </div>
                            <div>
                                <label class="saas-label">Permanent Problem List</label>
                                <input type="text" name="permanent_problem_list" id="field_permanent_problem_list" value="{{ old('permanent_problem_list', $detail?->permanent_problem_list) }}" class="saas-input text-xs">
                            </div>
                            <div>
                                <label class="saas-label">Edukasi &amp; Tindak Lanjut</label>
                                <input type="text" name="education" id="field_education" value="{{ old('education', $detail?->education) }}" class="saas-input text-xs" placeholder="Edukasi keluarga...">
                                <input type="hidden" name="follow_up_plan" id="field_follow_up_plan" value="{{ old('follow_up_plan', $detail?->follow_up_plan) }}">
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
        tab: config.initialTab || 'manual',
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
        showLabSection: !!config.hasLabInitial,
        showExtraAp: !!config.hasExtraApInitial,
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
                const positives = this.pe.headNeck.map(i => `${i} (+)`);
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
        loadSampleCaseText(key) {
            const sample = this.getSampleCases()[key];
            if (!sample) return;
            this.rawNotesText = sample.raw;
            this.notesParseMessage = 'Contoh dimuat. Klik "Masukkan ke Form" atau "Langsung Proses AI".';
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
                this.notesParseMessage = 'Silakan tempel teks catatan terlebih dahulu.';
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
                    if (anamnesisOverride && !fields.anamnesis_type) fields.anamnesis_type = anamnesisOverride;
                    if (genderOverride && !fields.gender) fields.gender = genderOverride;
                    this.populateFormFields(fields);
                    if (!document.getElementById('field_new_patient_mrn')?.value) this.generateAutoMrn();
                    if (!document.getElementById('field_new_patient_name')?.value) {
                        document.getElementById('field_new_patient_name').value = 'Pasien Anamnesis IPD';
                    }

                    this.tab = 'manual';
                    this.showAllSteps = true;
                    window.showToast?.({
                        type: 'success',
                        title: 'Catatan Masuk ke Form',
                        message: 'Silakan cek sekilas lalu klik Simpan & Proses Narasi AI.',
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
                    this.notesParseError = true;
                    this.notesParseMessage = 'Gagal menghubungi server.';
                });
        },
        handleFileSelect(e) {
            const files = Array.from(e.target.files || []);
            if (files.length > 0) this.addOcrFiles(files);
        },
        handleDrop(e) {
            this.dragging = false;
            const files = Array.from(e.dataTransfer.files || []);
            if (files.length > 0) this.addOcrFiles(files);
        },
        addOcrFiles(files) {
            const allowed = ['image/jpeg', 'image/png'];
            const maxBytes = config.maxUploadMb * 1024 * 1024;
            const maxFiles = 10;
            this.ocrError = false;
            this.ocrMessage = '';

            for (const file of files) {
                if (this.selectedFiles.length >= maxFiles) {
                    this.ocrError = true;
                    this.ocrMessage = `Maksimal ${maxFiles} foto SOAP per pengunggahan.`;
                    break;
                }
                const isAllowedMime = allowed.includes(file.type);
                const isAllowedExt = /\.(jpg|jpeg|png)$/i.test(file.name);
                if (!isAllowedMime && !isAllowedExt) {
                    this.ocrError = true;
                    this.ocrMessage = 'Hanya file foto JPG, JPEG, atau PNG yang didukung (PDF tidak diperbolehkan).';
                    continue;
                }
                if (file.size > maxBytes) {
                    this.ocrError = true;
                    this.ocrMessage = `Ukuran foto "${file.name}" melebihi batas ${config.maxUploadMb} MB.`;
                    continue;
                }
                const alreadyAdded = this.selectedFiles.some(
                    (item) => item.name === file.name && item.file.size === file.size && item.file.lastModified === file.lastModified
                );
                if (alreadyAdded) continue;

                const kb = Math.round(file.size / 1024);
                const sizeLabel = kb >= 1024 ? (kb / 1024).toFixed(1) + ' MB' : kb + ' KB';
                this.selectedFiles.push({
                    file,
                    url: URL.createObjectURL(file),
                    name: file.name,
                    sizeLabel,
                });
            }

            this.syncOcrInputFiles();
        },
        removeOcrFile(index) {
            const removed = this.selectedFiles.splice(index, 1)[0];
            if (removed?.url) URL.revokeObjectURL(removed.url);
            this.syncOcrInputFiles();
        },
        clearOcrFiles() {
            this.selectedFiles.forEach((item) => {
                if (item.url) URL.revokeObjectURL(item.url);
            });
            this.selectedFiles = [];
            this.ocrMessage = '';
            this.ocrError = false;
            this.syncOcrInputFiles();
        },
        syncOcrInputFiles() {
            if (typeof DataTransfer === 'undefined' || !this.$refs.ocrInput) return;
            const dt = new DataTransfer();
            this.selectedFiles.forEach((item) => dt.items.add(item.file));
            this.$refs.ocrInput.files = dt.files;
        },
        previewExamImage(key, e) {
            const file = e.target.files?.[0];
            if (this.examPreviews[key]) {
                URL.revokeObjectURL(this.examPreviews[key]);
                this.examPreviews[key] = null;
            }
            if (!file) return;
            if (!['image/jpeg', 'image/png'].includes(file.type) && !/\.(jpg|jpeg|png)$/i.test(file.name)) {
                this.ocrError = true;
                this.ocrMessage = 'Gambar pemeriksaan harus berupa foto JPG, JPEG, atau PNG.';
                e.target.value = '';
                return;
            }
            this.examPreviews[key] = URL.createObjectURL(file);
        },
        clearExamImage(key, refName) {
            if (this.examPreviews[key]) {
                URL.revokeObjectURL(this.examPreviews[key]);
                this.examPreviews[key] = null;
            }
            if (this.$refs[refName]) {
                this.$refs[refName].value = '';
            }
        },
        syncExamImagesToManualForm() {
            if (typeof DataTransfer === 'undefined') return;
            const pairs = [
                ['ocrLabBlood', 'manualLabBlood'],
                ['ocrLabUrine', 'manualLabUrine'],
                ['ocrEkg', 'manualEkg'],
                ['ocrCxr', 'manualCxr'],
            ];
            let hasAny = false;
            pairs.forEach(([srcRef, dstRef]) => {
                const src = this.$refs[srcRef];
                const dst = this.$refs[dstRef];
                if (!src || !dst || !src.files || src.files.length === 0) return;
                const dt = new DataTransfer();
                Array.from(src.files).forEach((f) => dt.items.add(f));
                dst.files = dt.files;
                hasAny = true;
            });
            if (hasAny) {
                this.showLabSection = true;
            }
        },
        switchToManualForm() {
            this.syncExamImagesToManualForm();
            this.tab = 'manual';
            this.showAllSteps = true;
        },
        extractOcrToForm() {
            if (this.selectedFiles.length === 0) {
                this.ocrError = true;
                this.ocrMessage = 'Pilih minimal satu foto SOAP terlebih dahulu.';
                return;
            }

            this.extractingOcr = true;
            this.ocrError = false;
            this.ocrMessage = '';

            const formData = new FormData();
            this.selectedFiles.forEach((item) => {
                formData.append('soap_documents[]', item.file);
            });

            window.showLoading?.({
                title: 'Mengekstrak Foto SOAP ke Form...',
                message: `Membaca ${this.selectedFiles.length} foto catatan SOAP agar siap diedit di formulir.`,
                steps: ['Mengunggah foto SOAP', 'Mengekstrak data klinis', 'Mengisi kolom formulir'],
            });

            fetch(config.extractUrl, {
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
                    this.extractingOcr = false;
                    window.hideLoading?.();

                    if (!ok || !data.ok) {
                        this.ocrError = true;
                        this.ocrMessage = data.message || 'Gagal mengekstrak foto SOAP.';
                        return;
                    }

                    const fields = data.fields || {};
                    this.populateFormFields(fields);
                    if (!document.getElementById('field_new_patient_mrn')?.value) this.generateAutoMrn();
                    if (!document.getElementById('field_new_patient_name')?.value) {
                        document.getElementById('field_new_patient_name').value = 'Pasien Formulir SOAP';
                    }

                    this.ocrAttachments = Array.isArray(data.attachments) ? data.attachments : [];
                    this.ocrMeta.raw_text = data.raw_text || '';
                    this.inputMethod = 'ocr';
                    this.syncExamImagesToManualForm();
                    this.tab = 'manual';
                    this.showAllSteps = true;

                    window.showToast?.({
                        type: 'success',
                        title: 'Foto Masuk ke Form',
                        message: data.message || 'Data dari foto SOAP berhasil dimasukkan ke form. Silakan periksa & edit.',
                    });
                })
                .catch(() => {
                    this.extractingOcr = false;
                    window.hideLoading?.();
                    this.ocrError = true;
                    this.ocrMessage = 'Gagal menghubungi server saat mengekstrak foto.';
                });
        },
        submitOcrAutoGenerate() {
            if (this.selectedFiles.length === 0 || !this.$refs.ocrAutoForm) {
                this.ocrError = true;
                this.ocrMessage = 'Pilih minimal satu foto SOAP terlebih dahulu.';
                return;
            }
            this.syncOcrInputFiles();
            this.uploading = true;
            window.showLoading?.({
                title: 'Mengekstrak & Menyusun Narasi AI...',
                message: `${this.selectedFiles.length} foto SOAP sedang dibaca dan disusun menjadi narasi Morning Report.`,
                steps: ['Membaca foto SOAP', 'Mengekstrak data klinis', 'Menyusun narasi AI'],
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
        }
    };
}
</script>
