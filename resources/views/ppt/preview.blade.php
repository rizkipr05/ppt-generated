@php
    $isTemplatePreview = isset($pptTemplate) && $pptTemplate !== null;
    $soap = $pptExport?->soapRecord;
    $slides = $preview['slides'] ?? [];
    $isRaw = $rawMode ?? false;

    if ($isTemplatePreview) {
        $pageTitle = 'Preview Contoh Template PPTX';
        $pageSubtitle = $pptTemplate->name . ' • ' . count($slides) . ' slide';
        $backUrl = auth()->user()->isAdmin()
            ? route('admin.ppt-templates.index')
            : route('doctor.soap.create');
        $downloadUrl = route('files.ppt-templates.download', $pptTemplate);
    } else {
        $pageTitle = 'Preview Presentasi PPTX';
        $pageSubtitle = $pptExport->file_name . ' • ' . count($slides) . ' slide';
        $backUrl = auth()->user()->isAdmin()
            ? route('admin.soap-records.show', $soap)
            : route('doctor.soap.review', $soap);
        $downloadUrl = route('files.ppt-exports.download', $pptExport);
    }
@endphp

<x-layouts.app :title="$pageTitle" :subtitle="$pageSubtitle">
    <div x-data="{
            current: 0,
            total: {{ count($slides) }},
            prev() { if (this.current > 0) this.current--; },
            next() { if (this.current < this.total - 1) this.current++; }
         }"
         @keydown.window.arrow-left="prev()"
         @keydown.window.arrow-right="next()"
         class="space-y-5">

        {{-- Top Action Bar --}}
        <div class="saas-card p-4 flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0">
                @if($isTemplatePreview)
                    <p class="text-sm font-bold text-[#1E293B] truncate">{{ $pptTemplate->name }}</p>
                    <p class="text-xs text-slate-500 mt-0.5">
                        Mode: <strong>{{ $isRaw ? 'Placeholder Asli' : 'Simulasi Contoh Data Klinis' }}</strong>
                        • {{ count($slides) }} Slide
                    </p>
                @else
                    <p class="text-sm font-bold text-[#1E293B] truncate">{{ $pptExport->file_name }}</p>
                    <p class="text-xs text-slate-500 mt-0.5">
                        Pasien: <strong>{{ $soap?->patient?->full_name }}</strong> ({{ $soap?->patient?->medical_record_number }})
                        • Template: {{ $pptExport->template?->name ?? 'Default' }}
                        • {{ count($slides) }} Slide
                    </p>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if($isTemplatePreview)
                    @if(auth()->user()->isAdmin())
                        <a href="{{ route('files.ppt-templates.preview', ['pptTemplate' => $pptTemplate, 'raw' => $isRaw ? 0 : 1]) }}"
                           class="btn-secondary text-xs">
                            <i data-lucide="repeat" class="w-4 h-4"></i>
                            {{ $isRaw ? 'Lihat Contoh Terisi Data' : 'Lihat Placeholder Asli' }}
                        </a>
                    @endif
                    @if(auth()->user()->isDoctor())
                        <a href="{{ route('doctor.soap.create', ['template_id' => $pptTemplate->id]) }}" class="btn-primary text-xs">
                            <i data-lucide="plus" class="w-4 h-4"></i> Gunakan Template Ini
                        </a>
                    @endif
                @endif
                <a href="{{ $backUrl }}" class="btn-secondary text-xs">
                    <i data-lucide="arrow-left" class="w-4 h-4"></i> Kembali
                </a>
                <a href="{{ $downloadUrl }}" class="{{ $isTemplatePreview ? 'btn-secondary' : 'btn-primary' }} text-xs">
                    <i data-lucide="download" class="w-4 h-4"></i> Unduh File .pptx
                </a>
            </div>
        </div>

        @if(count($slides) === 0)
            <x-card>
                <x-empty-state icon="presentation" title="Slide tidak ditemukan" description="Arsip PPTX tidak memiliki slide untuk dipreview." />
            </x-card>
        @else
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
                {{-- Slide List / Thumbnails --}}
                <div class="lg:col-span-3 saas-card p-3 space-y-1.5 max-h-[640px] overflow-y-auto">
                    <p class="px-2 py-1 text-[11px] font-bold uppercase tracking-wide text-slate-500">Daftar Slide ({{ count($slides) }})</p>
                    @foreach($slides as $idx => $slide)
                        <button type="button" @click="current = {{ $idx }}"
                                :class="current === {{ $idx }} ? 'bg-blue-50 border-[#2563EB] text-[#2563EB]' : 'bg-white border-[#E2E8F0] text-slate-700 hover:bg-slate-50'"
                                class="w-full text-left px-3 py-2.5 rounded-[10px] border text-xs transition-colors flex items-center gap-2.5">
                            <span class="w-6 h-6 rounded-md bg-slate-100 text-slate-700 font-bold flex items-center justify-center shrink-0 text-[11px]"
                                  :class="current === {{ $idx }} ? 'bg-[#2563EB] text-white' : ''">
                                {{ $slide['number'] }}
                            </span>
                            <span class="truncate font-medium">{{ $slide['label'] }}</span>
                        </button>
                    @endforeach
                </div>

                {{-- Main 16:9 Slide Stage --}}
                <div class="lg:col-span-9 space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold text-slate-600">
                            Menampilkan Slide <span x-text="current + 1"></span> dari {{ count($slides) }}
                            <span class="text-slate-400 font-normal hidden sm:inline">(Gunakan tombol panah ← / → untuk berpindah slide)</span>
                        </span>
                        <div class="flex items-center gap-2">
                            <button type="button" @click="prev()" :disabled="current === 0"
                                    class="btn-secondary py-1.5 px-3 text-xs disabled:opacity-40">
                                <i data-lucide="chevron-left" class="w-4 h-4"></i> Sebelumnya
                            </button>
                            <button type="button" @click="next()" :disabled="current === total - 1"
                                    class="btn-secondary py-1.5 px-3 text-xs disabled:opacity-40">
                                Berikutnya <i data-lucide="chevron-right" class="w-4 h-4"></i>
                            </button>
                        </div>
                    </div>

                    @foreach($slides as $idx => $slide)
                        <div x-show="current === {{ $idx }}" x-cloak
                             class="w-full aspect-video relative rounded-[12px] border border-[#E2E8F0] shadow-sm overflow-hidden select-text"
                             style="background-color: {{ $slide['bg'] }};">

                            @foreach($slide['elements'] as $el)
                                @if($el['type'] === 'shape')
                                    <div class="absolute overflow-y-auto px-1.5 py-1"
                                         style="left: {{ $el['left'] }}%; top: {{ $el['top'] }}%; width: {{ $el['width'] }}%; height: {{ $el['height'] }}%; {{ $el['bg'] ? 'background-color:' . $el['bg'] . ';' : '' }} {{ $el['border'] ? 'border: 1px solid ' . $el['border'] . ';' : '' }}">
                                        @foreach($el['paragraphs'] as $p)
                                            @php
                                                $alignClass = match ($p['align']) {
                                                    'ctr' => 'text-center',
                                                    'r' => 'text-right',
                                                    default => 'text-left',
                                                };
                                                $fontSizeRem = max(0.58, min(1.85, round(($p['size_pt'] ?? 14) / 21, 2)));
                                            @endphp
                                            <p class="leading-snug {{ $alignClass }} {{ $p['bold'] ? 'font-bold' : '' }} {{ $p['italic'] ? 'italic' : '' }}"
                                               style="font-size: {{ $fontSizeRem }}rem; color: {{ $p['color'] }}; margin-bottom: 0.25rem;">
                                                {{ $p['text'] !== '' ? $p['text'] : "\u{00A0}" }}
                                            </p>
                                        @endforeach
                                    </div>
                                @elseif($el['type'] === 'image')
                                    <div class="absolute flex items-center justify-center"
                                         style="left: {{ $el['left'] }}%; top: {{ $el['top'] }}%; width: {{ $el['width'] }}%; height: {{ $el['height'] }}%;">
                                        <img src="{{ $el['data_uri'] }}" alt="{{ $el['alt'] }}" class="max-w-full max-h-full object-contain">
                                    </div>
                                @elseif($el['type'] === 'table')
                                    <div class="absolute overflow-auto"
                                         style="left: {{ $el['left'] }}%; top: {{ $el['top'] }}%; width: {{ $el['width'] }}%; height: {{ $el['height'] }}%;">
                                        <table class="w-full h-full border-collapse table-fixed text-black bg-white">
                                            @if(!empty($el['cols']))
                                                <colgroup>
                                                    @foreach($el['cols'] as $colPct)
                                                        <col style="width: {{ $colPct }}%;">
                                                    @endforeach
                                                </colgroup>
                                            @endif
                                            <tbody>
                                                @foreach($el['rows'] as $row)
                                                    <tr>
                                                        @foreach($row as $cell)
                                                            <td colspan="{{ $cell['colspan'] }}"
                                                                rowspan="{{ $cell['rowspan'] }}"
                                                                class="border border-slate-900 p-1.5 align-top"
                                                                style="background-color: {{ $cell['bg'] }};">
                                                                @foreach($cell['lines'] as $line)
                                                                    @php
                                                                        $cAlign = match ($line['align']) {
                                                                            'ctr' => 'text-center',
                                                                            'r' => 'text-right',
                                                                            default => 'text-left',
                                                                        };
                                                                        $cSize = max(0.55, min(1.05, round(($line['size_pt'] ?? 12) / 18, 2)));
                                                                    @endphp
                                                                    <p class="leading-tight {{ $cAlign }} {{ $line['bold'] ? 'font-bold' : '' }} {{ $line['italic'] ? 'italic' : '' }}"
                                                                       style="font-size: {{ $cSize }}rem;">
                                                                        {{ $line['text'] !== '' ? $line['text'] : "\u{00A0}" }}
                                                                    </p>
                                                                @endforeach
                                                            </td>
                                                        @endforeach
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</x-layouts.app>
