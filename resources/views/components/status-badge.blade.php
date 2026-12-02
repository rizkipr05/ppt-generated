@props(['status'])

@php
    $map = [
        'draft' => ['label' => 'Draft', 'class' => 'bg-slate-100 text-slate-700 border-slate-200'],
        'processing' => ['label' => 'Processing', 'class' => 'bg-sky-50 text-sky-700 border-sky-200'],
        'waiting_review' => ['label' => 'Waiting for Review', 'class' => 'bg-amber-50 text-amber-700 border-amber-200'],
        'approved' => ['label' => 'Approved', 'class' => 'bg-emerald-50 text-emerald-700 border-emerald-200'],
        'ppt_generated' => ['label' => 'PPT Generated', 'class' => 'bg-blue-50 text-[#2563EB] border-blue-200'],
        'failed' => ['label' => 'Failed', 'class' => 'bg-rose-50 text-rose-700 border-rose-200'],
        'success' => ['label' => 'Success', 'class' => 'bg-emerald-50 text-emerald-700 border-emerald-200'],
        'fallback' => ['label' => 'Fallback', 'class' => 'bg-amber-50 text-amber-700 border-amber-200'],
        'active' => ['label' => 'Aktif', 'class' => 'bg-emerald-50 text-emerald-700 border-emerald-200'],
        'inactive' => ['label' => 'Nonaktif', 'class' => 'bg-slate-100 text-slate-600 border-slate-200'],
    ];

    $meta = $map[$status] ?? ['label' => ucfirst((string) $status), 'class' => 'bg-slate-100 text-slate-700 border-slate-200'];
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border ' . $meta['class']]) }}>
    {{ $meta['label'] }}
</span>
