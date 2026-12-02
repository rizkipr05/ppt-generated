@props([
    'label',
    'value',
    'icon' => 'activity',
    'hint' => null,
    'accent' => 'blue',
])

@php
    $accentStyles = match ($accent) {
        'emerald' => 'bg-emerald-50 text-emerald-600 border-emerald-100',
        'amber' => 'bg-amber-50 text-amber-600 border-amber-100',
        'indigo' => 'bg-indigo-50 text-indigo-600 border-indigo-100',
        'rose' => 'bg-rose-50 text-rose-600 border-rose-100',
        default => 'bg-blue-50 text-[#2563EB] border-blue-100',
    };
@endphp

<div class="saas-card p-5 flex items-start justify-between gap-4">
    <div class="min-w-0">
        <p class="text-xs font-medium text-slate-500 truncate">{{ $label }}</p>
        <p class="mt-2 text-2xl font-bold text-[#1E293B] tracking-tight">{{ $value }}</p>
        @if($hint)
            <p class="mt-1 text-xs text-slate-400 truncate">{{ $hint }}</p>
        @endif
    </div>
    <div class="w-10 h-10 rounded-[10px] border flex items-center justify-center shrink-0 {{ $accentStyles }}">
        <i data-lucide="{{ $icon }}" class="w-5 h-5"></i>
    </div>
</div>
