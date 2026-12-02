@props([
    'type' => 'info',
    'message',
    'title' => null,
    'dismissible' => false,
])

@php
    $styles = match ($type) {
        'success' => 'bg-emerald-50/70 border-emerald-200 text-emerald-900',
        'error' => 'bg-rose-50/70 border-rose-200 text-rose-900',
        'warning' => 'bg-amber-50/70 border-amber-200 text-amber-900',
        default => 'bg-blue-50/70 border-blue-200 text-slate-800',
    };
    $iconWrap = match ($type) {
        'success' => 'bg-emerald-100 text-emerald-700 border-emerald-200',
        'error' => 'bg-rose-100 text-rose-700 border-rose-200',
        'warning' => 'bg-amber-100 text-amber-700 border-amber-200',
        default => 'bg-blue-100 text-[#2563EB] border-blue-200',
    };
    $closeBtn = match ($type) {
        'success' => 'text-emerald-600 hover:bg-emerald-100',
        'error' => 'text-rose-600 hover:bg-rose-100',
        'warning' => 'text-amber-600 hover:bg-amber-100',
        default => 'text-blue-600 hover:bg-blue-100',
    };
    $icon = match ($type) {
        'success' => 'check-circle-2',
        'error' => 'alert-circle',
        'warning' => 'alert-triangle',
        default => 'info',
    };
@endphp

<div @if($dismissible) x-data="{ visible: true }" x-show="visible" x-transition.opacity.duration.200ms @endif
     class="rounded-[12px] border px-4 py-3.5 text-sm flex items-start gap-3 min-w-0 overflow-hidden shadow-xs {{ $styles }}">
    <span class="w-8 h-8 rounded-[10px] border flex items-center justify-center shrink-0 {{ $iconWrap }}">
        <i data-lucide="{{ $icon }}" class="w-4 h-4"></i>
    </span>
    <div class="flex-1 min-w-0 pt-0.5">
        @if($title)
            <p class="text-xs font-bold uppercase tracking-wide mb-0.5">{{ $title }}</p>
        @endif
        <p class="font-medium leading-relaxed break-words [overflow-wrap:anywhere]">{{ $message }}</p>
        {{ $slot }}
    </div>
    @if($dismissible)
        <button type="button" @click="visible = false"
                class="p-1.5 rounded-[8px] shrink-0 transition-colors cursor-pointer {{ $closeBtn }}"
                aria-label="Tutup notifikasi">
            <i data-lucide="x" class="w-4 h-4"></i>
        </button>
    @endif
</div>
