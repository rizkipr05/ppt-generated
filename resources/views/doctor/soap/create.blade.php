@php
    $pageSubtitle = $selectedTemplate
        ? 'Isi data SOAP per langkah atau tempel catatan langsung'
        : 'Pilih format slide PowerPoint terlebih dahulu';
@endphp

<x-layouts.app title="Buat SOAP Baru" :subtitle="$pageSubtitle">
    @if(! $selectedTemplate)
        <x-card title="Pilihan Template Morning Report Tersedia" subtitle="Pilih salah satu format slide untuk lanjut mengisi SOAP">
            @if($templates->isEmpty())
                <div class="py-8 text-center text-sm text-slate-500">
                    Belum ada template PowerPoint yang tersedia. Hubungi admin untuk mengaktifkan template.
                </div>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    @foreach($templates as $template)
                        @php
                            $selectParams = ['template_id' => $template->id];
                            if ($initialMethod === 'notes') {
                                $selectParams['method'] = 'notes';
                            }
                        @endphp
                        <div class="p-4 rounded-[12px] border {{ $template->is_active ? 'border-[#2563EB] bg-blue-50/30' : 'border-[#E2E8F0] bg-white' }} flex flex-col justify-between gap-3">
                            <div>
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="text-sm font-bold text-[#1E293B]">{{ $template->name }}</span>
                                    <div class="flex items-center gap-1.5">
                                        @if($template->is_active)
                                            <span class="badge bg-emerald-50 text-emerald-700 border border-emerald-200">Default</span>
                                        @endif
                                        <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px] font-semibold">{{ $template->slide_count }} slide</span>
                                        <span class="px-2 py-0.5 rounded bg-blue-50 text-[#2563EB] text-[11px] font-semibold">
                                            @if($template->slide_count === 24 || str_contains((string) $template->file_path, 'pediatri'))
                                                Pediatri + Kurva WHO
                                            @elseif($template->slide_count >= 15 || str_contains((string) $template->file_path, '15'))
                                                4 Upload Pemeriksaan
                                            @else
                                                2 Upload Pemeriksaan
                                            @endif
                                        </span>
                                    </div>
                                </div>
                                <p class="text-xs text-slate-600 mt-1.5 leading-relaxed">{{ $template->description ?: 'Template resmi rumah sakit' }}</p>
                            </div>
                            <div class="flex flex-wrap items-center justify-between gap-2 pt-2.5 border-t border-slate-100">
                                <a href="{{ route('doctor.soap.create', $selectParams) }}" class="btn-primary text-xs">
                                    <i data-lucide="arrow-right" class="w-4 h-4"></i> Pilih & Isi SOAP
                                </a>
                                <a href="{{ route('files.ppt-templates.preview', $template) }}" class="btn-secondary text-xs">
                                    <i data-lucide="eye" class="w-3.5 h-3.5"></i> Lihat Contoh
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>
    @else
        {{-- Compact Selected Template Pill Bar --}}
        <div class="mb-4 px-3.5 py-2.5 rounded-[10px] border border-[#E2E8F0] bg-white flex flex-wrap items-center justify-between gap-2 text-xs">
            <div class="flex items-center gap-2 min-w-0">
                <span class="px-2 py-0.5 rounded bg-blue-50 text-[#2563EB] font-semibold shrink-0">{{ $selectedTemplate->slide_count }} Slide</span>
                <span class="font-semibold text-[#1E293B] truncate">{{ $selectedTemplate->name }}</span>
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <a href="{{ route('files.ppt-templates.preview', $selectedTemplate) }}" target="_blank" class="text-[#2563EB] hover:underline font-medium">Lihat Contoh</a>
                <span class="text-slate-300">•</span>
                <a href="{{ route('doctor.soap.create', $initialMethod === 'notes' ? ['method' => 'notes'] : []) }}" class="text-slate-600 hover:text-[#1E293B] font-medium">Ganti Template</a>
            </div>
        </div>

        @include('doctor.soap._form', [
            'soapRecord' => null,
            'actionUrl' => route('doctor.soap.store'),
            'httpMethod' => 'POST',
        ])
    @endif
</x-layouts.app>
