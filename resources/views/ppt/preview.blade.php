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
            scale: 1,
            updateScale() {
                if (this.$refs.stageHost) {
                    this.scale = Math.max(0.25, this.$refs.stageHost.clientWidth / 960);
                }
            },
            init() {
                this.$nextTick(() => this.updateScale());
                if (window.ResizeObserver && this.$refs.stageHost) {
                    const ro = new ResizeObserver(() => this.updateScale());
                    ro.observe(this.$refs.stageHost);
                }
                window.addEventListener('resize', () => this.updateScale());
            },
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

                    <div x-ref="stageHost"
                         class="w-full aspect-video relative rounded-[12px] border border-[#E2E8F0] shadow-sm overflow-hidden select-text bg-white">
                        @foreach($slides as $idx => $slide)
                            <div x-show="current === {{ $idx }}" x-cloak
                                 class="absolute top-0 left-0 origin-top-left overflow-hidden"
                                 :style="{ width: '960px', height: '540px', backgroundColor: '{{ $slide['bg'] }}', fontFamily: @js($slide['font_family'] ?? 'Arial, Helvetica, sans-serif'), transform: 'scale(' + scale + ')' }">

                                @foreach($slide['elements'] as $el)
                                    @if($el['type'] === 'shape')
                                        @php
                                            $boxW = max(40.0, ($el['width'] / 100) * 960);
                                            $boxH = max(20.0, ($el['height'] / 100) * 540);
                                            $estH = 10.0;
                                            $pCount = count($el['paragraphs']);
                                            foreach ($el['paragraphs'] as $pIdx => $p) {
                                                $sz = (float) ($p['size_pt'] ?? 14);
                                                $listOffset = ! empty($p['list_marker']) ? ((float) ($p['indent_left_pt'] ?? 0) + (float) ($p['marker_width_pt'] ?? 16)) : 0.0;
                                                $availW = max(30.0, $boxW - 14 - $listOffset);
                                                $charsPerLine = max(8, (int) floor($availW / ($sz * 0.54)));
                                                $rawText = (string) ($p['text'] ?? '');
                                                $lines = max(1, (int) ceil(max(1, mb_strlen($rawText)) / $charsPerLine));
                                                $spcBef = (float) ($p['space_before_pt'] ?? 0);
                                                $spcAft = $pIdx < $pCount - 1 ? (float) ($p['space_after_pt'] ?? 2) : 0.0;
                                                $estH += ($lines * $sz * 1.2) + $spcBef + $spcAft;
                                            }
                                            $fitScale = $estH > $boxH ? max(0.62, min(1.0, ($boxH - 6) / max(1.0, $estH))) : 1.0;
                                        @endphp
                                        <div class="absolute {{ $fitScale <= 0.63 ? 'overflow-y-auto' : 'overflow-hidden' }}"
                                             style="left: {{ $el['left'] }}%; top: {{ $el['top'] }}%; width: {{ $el['width'] }}%; height: {{ $el['height'] }}%; padding: 5px 7px; box-sizing: border-box; {{ ($el['valign'] ?? 'top') === 'middle' ? 'display: flex; flex-direction: column; justify-content: center;' : '' }} {{ $el['bg'] ? 'background-color:' . $el['bg'] . ';' : '' }} {{ $el['border'] ? 'border: 1px solid ' . $el['border'] . ';' : '' }}">
                                            @foreach($el['paragraphs'] as $pIdx => $p)
                                                @php
                                                    $alignClass = match ($p['align']) {
                                                        'ctr' => 'text-center',
                                                        'r' => 'text-right',
                                                        'just' => 'text-justify',
                                                        default => 'text-left',
                                                    };
                                                    $fontSizePx = round(($p['size_pt'] ?? 14) * $fitScale, 1);
                                                    $marginTopPx = round(($p['space_before_pt'] ?? 0) * $fitScale, 1);
                                                    $marginBottomPx = $pIdx < $pCount - 1 ? round(($p['space_after_pt'] ?? 2) * $fitScale, 1) : 0;
                                                    $displayRuns = $p['display_runs'] ?? $p['runs'] ?? [];
                                                @endphp
                                                @if(! empty($p['list_marker']))
                                                    @php
                                                        $indentLeftPx = round(($p['indent_left_pt'] ?? 0) * $fitScale, 1);
                                                        $markerWidthPx = round(($p['marker_width_pt'] ?? 16) * $fitScale, 1);
                                                    @endphp
                                                    <div style="display: flex; align-items: flex-start; padding-left: {{ $indentLeftPx }}px; font-size: {{ $fontSizePx }}px; line-height: 1.2; color: {{ $p['color'] }}; margin-top: {{ $marginTopPx }}px; margin-bottom: {{ $marginBottomPx }}px;"><?php
                                                        ?><span style="flex: 0 0 {{ $markerWidthPx }}px; width: {{ $markerWidthPx }}px; user-select: none;">{{ $p['list_marker'] }}</span><?php
                                                        ?><span class="{{ $alignClass }} {{ empty($displayRuns) && $p['bold'] ? 'font-bold' : '' }} {{ empty($displayRuns) && $p['italic'] ? 'italic' : '' }}" style="flex: 1 1 0%; min-width: 0; overflow-wrap: anywhere; word-break: break-word;"><?php
                                                            if (! empty($displayRuns) && trim($p['text']) !== '') {
                                                                foreach ($displayRuns as $run) {
                                                                    ?><span class="whitespace-pre-wrap {{ $run['bold'] ? 'font-bold' : '' }} {{ $run['italic'] ? 'italic' : '' }}">{{ $run['text'] }}</span><?php
                                                                }
                                                            } else {
                                                                ?><span class="whitespace-pre-wrap">{{ trim($p['text']) !== '' ? $p['text'] : "\u{00A0}" }}</span><?php
                                                            }
                                                        ?></span><?php
                                                    ?></div>
                                                @else
                                                    <p class="{{ $alignClass }} {{ empty($p['runs']) && $p['bold'] ? 'font-bold' : '' }} {{ empty($p['runs']) && $p['italic'] ? 'italic' : '' }}"
                                                       style="font-size: {{ $fontSizePx }}px; line-height: 1.2; color: {{ $p['color'] }}; margin-top: {{ $marginTopPx }}px; margin-bottom: {{ $marginBottomPx }}px; overflow-wrap: break-word;"><?php
                                                        if (! empty($p['runs']) && trim($p['text']) !== '') {
                                                            foreach ($p['runs'] as $run) {
                                                                ?><span class="whitespace-pre-wrap {{ $run['bold'] ? 'font-bold' : '' }} {{ $run['italic'] ? 'italic' : '' }}">{{ $run['text'] }}</span><?php
                                                            }
                                                        } else {
                                                            ?><span class="whitespace-pre-wrap">{{ trim($p['text']) !== '' ? $p['text'] : "\u{00A0}" }}</span><?php
                                                        }
                                                    ?></p>
                                                @endif
                                            @endforeach
                                        </div>
                                    @elseif($el['type'] === 'image')
                                        <div class="absolute flex items-center justify-center"
                                             style="left: {{ $el['left'] }}%; top: {{ $el['top'] }}%; width: {{ $el['width'] }}%; height: {{ $el['height'] }}%;">
                                            <img src="{{ $el['data_uri'] }}" alt="{{ $el['alt'] }}" class="max-w-full max-h-full object-contain">
                                        </div>
                                    @elseif($el['type'] === 'table')
                                        @php
                                            $tblW = max(100.0, ($el['width'] / 100) * 960);
                                            $tblH = max(60.0, ($el['height'] / 100) * 540);
                                            $isProblemTable = count($el['rows']) === 3 && count($el['cols'] ?? []) === 4;
                                            $cellPadding = $isProblemTable ? '6px 8px' : '4px 6px';
                                            $minRatio = 1.0;
                                            foreach ($el['rows'] as $rIdx => $row) {
                                                $rowHeightPct = (float) ($el['row_heights'][$rIdx] ?? 0);
                                                if ($rowHeightPct <= 0) {
                                                    continue;
                                                }
                                                $rowH = ($rowHeightPct / 100) * $tblH;
                                                $colIdx = 0;
                                                foreach ($row as $cell) {
                                                    $span = max(1, (int) ($cell['colspan'] ?? 1));
                                                    $cellW = 0.0;
                                                    for ($k = 0; $k < $span; $k++) {
                                                        $cellW += ((float) ($el['cols'][$colIdx + $k] ?? 20) / 100) * $tblW;
                                                    }
                                                    $colIdx += $span;
                                                    if ((int) ($cell['rowspan'] ?? 1) > 1) {
                                                        continue;
                                                    }
                                                    $cellEstH = $isProblemTable ? 12.0 : 8.0;
                                                    foreach ($cell['lines'] as $l) {
                                                        $sz = (float) ($l['size_pt'] ?? 11);
                                                        $listOffset = ! empty($l['list_marker']) ? ((float) ($l['indent_left_pt'] ?? 0) + (float) ($l['marker_width_pt'] ?? 14)) : 0.0;
                                                        $availCellW = max(24.0, $cellW - ($isProblemTable ? 16 : 12) - $listOffset);
                                                        $charsPerLine = max(8, (int) floor($availCellW / ($sz * 0.54)));
                                                        $linesCount = max(1, (int) ceil(max(1, mb_strlen((string) ($l['text'] ?? ''))) / $charsPerLine));
                                                        $cellEstH += ($linesCount * $sz * 1.18);
                                                    }
                                                    if ($cellEstH > $rowH && $rowH > 14) {
                                                        $minRatio = min($minRatio, ($rowH - 4) / $cellEstH);
                                                    }
                                                }
                                            }
                                            $tableFitScale = max(0.68, min(1.0, $minRatio));
                                        @endphp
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
                                                    @foreach($el['rows'] as $rIdx => $row)
                                                        @php
                                                            $rowHeightPct = $el['row_heights'][$rIdx] ?? null;
                                                        @endphp
                                                        <tr @if($rowHeightPct) style="height: {{ $rowHeightPct }}%;" @endif>
                                                            @foreach($row as $cell)
                                                                @php
                                                                    $valignClass = ($cell['valign'] ?? 'top') === 'middle' ? 'align-middle' : 'align-top';
                                                                    $borderClr = $cell['border_color'] ?? '#000000';
                                                                @endphp
                                                                <td colspan="{{ $cell['colspan'] }}"
                                                                    rowspan="{{ $cell['rowspan'] }}"
                                                                    class="{{ $valignClass }}"
                                                                    style="background-color: {{ $cell['bg'] }}; border: 1px solid {{ $borderClr }}; padding: {{ $cellPadding }}; overflow-wrap: anywhere; word-break: break-word;">
                                                                    @foreach($cell['lines'] as $line)
                                                                        @php
                                                                            $cAlign = match ($line['align']) {
                                                                                'ctr' => 'text-center',
                                                                                'r' => 'text-right',
                                                                                'just' => 'text-justify',
                                                                                default => 'text-left',
                                                                            };
                                                                            $cSizePx = round(($line['size_pt'] ?? 11) * $tableFitScale, 1);
                                                                            $lineDisplayRuns = $line['display_runs'] ?? $line['runs'] ?? [];
                                                                        @endphp
                                                                        @if(! empty($line['list_marker']))
                                                                            @php
                                                                                $lIndentPx = round(($line['indent_left_pt'] ?? 0) * $tableFitScale, 1);
                                                                                $lMarkerPx = round(($line['marker_width_pt'] ?? 14) * $tableFitScale, 1);
                                                                            @endphp
                                                                            <div style="display: flex; align-items: flex-start; padding-left: {{ $lIndentPx }}px; font-size: {{ $cSizePx }}px; line-height: 1.18; margin: 0;"><?php
                                                                                ?><span style="flex: 0 0 {{ $lMarkerPx }}px; width: {{ $lMarkerPx }}px; user-select: none;">{{ $line['list_marker'] }}</span><?php
                                                                                ?><span class="{{ $cAlign }} {{ empty($lineDisplayRuns) && $line['bold'] ? 'font-bold' : '' }} {{ empty($lineDisplayRuns) && $line['italic'] ? 'italic' : '' }}" style="flex: 1 1 0%; min-width: 0; overflow-wrap: anywhere; word-break: break-word;"><?php
                                                                                    if (! empty($lineDisplayRuns) && trim($line['text']) !== '') {
                                                                                        foreach ($lineDisplayRuns as $run) {
                                                                                            ?><span class="whitespace-pre-wrap {{ $run['bold'] ? 'font-bold' : '' }} {{ $run['italic'] ? 'italic' : '' }}">{{ $run['text'] }}</span><?php
                                                                                        }
                                                                                    } else {
                                                                                        ?><span class="whitespace-pre-wrap">{{ trim($line['text']) !== '' ? $line['text'] : "\u{00A0}" }}</span><?php
                                                                                    }
                                                                                ?></span><?php
                                                                            ?></div>
                                                                        @else
                                                                            <p class="{{ $cAlign }} {{ empty($line['runs']) && $line['bold'] ? 'font-bold' : '' }} {{ empty($line['runs']) && $line['italic'] ? 'italic' : '' }}"
                                                                               style="font-size: {{ $cSizePx }}px; line-height: 1.18; margin: 0;"><?php
                                                                                if (! empty($line['runs']) && trim($line['text']) !== '') {
                                                                                    foreach ($line['runs'] as $run) {
                                                                                        ?><span class="whitespace-pre-wrap {{ $run['bold'] ? 'font-bold' : '' }} {{ $run['italic'] ? 'italic' : '' }}">{{ $run['text'] }}</span><?php
                                                                                    }
                                                                                } else {
                                                                                    ?><span class="whitespace-pre-wrap">{{ trim($line['text']) !== '' ? $line['text'] : "\u{00A0}" }}</span><?php
                                                                                }
                                                                            ?></p>
                                                                        @endif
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
            </div>
        @endif
    </div>
</x-layouts.app>
