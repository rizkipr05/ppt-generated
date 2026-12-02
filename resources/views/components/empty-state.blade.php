@props([
    'icon' => 'inbox',
    'title' => 'Belum ada data',
    'description' => 'Data yang Anda cari belum tersedia.',
])

<div class="text-center py-10 px-4">
    <div class="w-11 h-11 rounded-full bg-slate-100 text-slate-400 flex items-center justify-center mx-auto mb-3">
        <i data-lucide="{{ $icon }}" class="w-5 h-5"></i>
    </div>
    <p class="text-sm font-semibold text-[#1E293B]">{{ $title }}</p>
    <p class="text-xs text-slate-500 mt-1 max-w-md mx-auto">{{ $description }}</p>
    @if($slot->isNotEmpty())
        <div class="mt-4">{{ $slot }}</div>
    @endif
</div>
