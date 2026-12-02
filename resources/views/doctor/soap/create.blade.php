@php
    $pageSubtitle = $selectedTemplate
        ? 'Langkah 2 dari 2: Isi formulir SOAP manual atau ekstrak otomatis dari dokumen'
        : 'Langkah 1 dari 2: Pilih Template 1 atau Template 2 sebelum mengisi formulir SOAP';
@endphp

<x-layouts.app title="Buat SOAP Baru" :subtitle="$pageSubtitle">
    {{-- Indikator 2 Langkah --}}
    <div class="mb-5 grid grid-cols-1 sm:grid-cols-2 gap-3">
        <a href="{{ route('doctor.soap.create', $initialMethod === 'ocr' ? ['method' => 'ocr'] : []) }}"
           class="flex items-center gap-3 p-3.5 rounded-[10px] border transition-colors {{ ! $selectedTemplate ? 'border-[#2563EB] bg-blue-50/50' : 'border-emerald-200 bg-emerald-50/40 hover:border-emerald-300' }}">
            <span class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold shrink-0 {{ ! $selectedTemplate ? 'bg-[#2563EB] text-white' : 'bg-emerald-600 text-white' }}">
                @if($selectedTemplate)
                    <i data-lucide="check" class="w-4 h-4"></i>
                @else
                    1
                @endif
            </span>
            <div class="min-w-0">
                <div class="text-xs font-semibold uppercase tracking-wide {{ ! $selectedTemplate ? 'text-[#2563EB]' : 'text-emerald-700' }}">
                    Langkah 1
                </div>
                <div class="text-sm font-semibold text-[#1E293B] truncate">
                    Pilih Template Morning Report (1 atau 2)
                </div>
            </div>
        </a>

        <div class="flex items-center gap-3 p-3.5 rounded-[10px] border {{ $selectedTemplate ? 'border-[#2563EB] bg-blue-50/50' : 'border-[#E2E8F0] bg-white opacity-75' }}">
            <span class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold shrink-0 {{ $selectedTemplate ? 'bg-[#2563EB] text-white' : 'bg-slate-200 text-slate-600' }}">
                2
            </span>
            <div class="min-w-0">
                <div class="text-xs font-semibold uppercase tracking-wide {{ $selectedTemplate ? 'text-[#2563EB]' : 'text-slate-500' }}">
                    Langkah 2
                </div>
                <div class="text-sm font-semibold text-[#1E293B] truncate">
                    Isi Formulir SOAP / Upload OCR
                </div>
            </div>
        </div>
    </div>

    @if(! $selectedTemplate)
        <x-card title="Pilihan Template Morning Report Tersedia" subtitle="Pilih Template 1 atau Template 2 terlebih dahulu untuk masuk ke form pengisian SOAP">
            @if($templates->isEmpty())
                <div class="py-8 text-center text-sm text-slate-500">
                    Belum ada template PowerPoint yang tersedia. Hubungi admin untuk mengaktifkan template.
                </div>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    @foreach($templates as $template)
                        @php
                            $selectParams = ['template_id' => $template->id];
                            if ($initialMethod === 'ocr') {
                                $selectParams['method'] = 'ocr';
                            }
                        @endphp
                        <div class="p-4 rounded-[12px] border {{ $template->is_active ? 'border-[#2563EB] bg-blue-50/30' : 'border-[#E2E8F0] bg-white' }} flex flex-col justify-between gap-4">
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-sm font-bold text-[#1E293B]">{{ $template->name }}</span>
                                    @if($template->is_active)
                                        <span class="badge bg-emerald-50 text-emerald-700 border border-emerald-200">Aktif</span>
                                    @endif
                                    <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px] font-semibold">{{ $template->slide_count }} slide</span>
                                </div>
                                <p class="text-xs text-slate-600 mt-2 leading-relaxed">{{ $template->description ?: 'Template resmi rumah sakit' }}</p>
                                <p class="text-[11px] text-slate-400 mt-1">{{ $template->hospital_name }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2 pt-2 border-t border-slate-100">
                                <a href="{{ route('doctor.soap.create', $selectParams) }}" class="btn-primary text-xs">
                                    <i data-lucide="arrow-right" class="w-4 h-4"></i>
                                    Pilih & Lanjut ke Form SOAP
                                </a>
                                <a href="{{ route('files.ppt-templates.preview', $template) }}" class="btn-secondary text-xs">
                                    <i data-lucide="eye" class="w-4 h-4"></i>
                                    Preview Contoh
                                </a>
                                <a href="{{ route('files.ppt-templates.download', $template) }}" class="btn-secondary text-xs">
                                    <i data-lucide="download" class="w-4 h-4"></i>
                                    Unduh .pptx
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>
    @else
        <div class="mb-5 p-4 rounded-[12px] border border-[#2563EB]/30 bg-blue-50/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-[#2563EB]">Template Dipilih</span>
                    <span class="px-2 py-0.5 rounded bg-white border border-[#E2E8F0] text-slate-700 text-[11px] font-semibold">{{ $selectedTemplate->slide_count }} slide</span>
                </div>
                <div class="text-sm font-bold text-[#1E293B] mt-0.5">{{ $selectedTemplate->name }}</div>
                @if($selectedTemplate->description)
                    <p class="text-xs text-slate-600 mt-0.5 line-clamp-2">{{ $selectedTemplate->description }}</p>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <a href="{{ route('files.ppt-templates.preview', $selectedTemplate) }}" target="_blank" class="btn-secondary text-xs">
                    <i data-lucide="eye" class="w-4 h-4"></i>
                    Preview Contoh
                </a>
                <a href="{{ route('doctor.soap.create', $initialMethod === 'ocr' ? ['method' => 'ocr'] : []) }}" class="btn-secondary text-xs">
                    <i data-lucide="repeat" class="w-4 h-4"></i>
                    Ganti Template
                </a>
            </div>
        </div>

        @include('doctor.soap._form', [
            'soapRecord' => null,
            'actionUrl' => route('doctor.soap.store'),
            'httpMethod' => 'POST',
        ])
    @endif
</x-layouts.app>
