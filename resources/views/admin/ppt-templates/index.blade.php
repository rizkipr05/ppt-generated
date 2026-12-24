<x-layouts.app title="Template PowerPoint Resmi" subtitle="Format standar Morning Report rumah sakit (15 Slide Lengkap &amp; 24 Slide Pediatri)">
    <x-card title="Format Template Morning Report" subtitle="Pilih template default aktif atau lihat preview struktur slide">
        @if($templates->isEmpty())
            <x-empty-state icon="presentation" title="Template belum tersedia" description="Jalankan seeder template untuk menyiapkan 2 format resmi Morning Report." />
        @else
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach($templates as $tpl)
                    <div class="p-5 rounded-[12px] border {{ $tpl->is_active ? 'border-[#2563EB] bg-blue-50/30' : 'border-[#E2E8F0] bg-white' }} flex flex-col justify-between gap-4">
                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="px-2.5 py-0.5 rounded-md bg-slate-100 text-slate-700 text-xs font-bold">
                                    {{ $tpl->slide_count }} Slide
                                </span>
                                <div class="flex items-center gap-1.5">
                                    @if($tpl->is_active)
                                        <x-status-badge status="active" />
                                    @else
                                        <span class="px-2 py-0.5 rounded-full text-[11px] font-medium bg-slate-100 text-slate-500">Tersedia</span>
                                    @endif
                                </div>
                            </div>

                            <h3 class="font-bold text-[#1E293B] text-sm sm:text-base mt-2.5">{{ $tpl->name }}</h3>
                            <p class="text-xs text-slate-600 mt-1.5 leading-relaxed">{{ $tpl->description ?: $tpl->file_name }}</p>

                            <p class="text-[11px] text-slate-400 mt-3">
                                {{ $tpl->hospital_name }} • Digunakan {{ $tpl->exports_count }}x ekspor
                            </p>
                        </div>

                        <div class="pt-3 border-t border-slate-200/70 flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <a href="{{ route('files.ppt-templates.preview', $tpl) }}" class="btn-secondary py-1.5 px-3 text-xs">
                                    <i data-lucide="eye" class="w-3.5 h-3.5"></i> Preview
                                </a>
                                <a href="{{ route('files.ppt-templates.download', $tpl) }}" class="btn-secondary py-1.5 px-3 text-xs">
                                    <i data-lucide="download" class="w-3.5 h-3.5"></i> Unduh .pptx
                                </a>
                                <a href="{{ route('admin.ppt-templates.edit', $tpl) }}" class="btn-secondary py-1.5 px-3 text-xs">
                                    Edit Info
                                </a>
                            </div>

                            @if(! $tpl->is_active)
                                <form method="POST" action="{{ route('admin.ppt-templates.activate', $tpl) }}">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit" class="btn-primary py-1.5 px-3 text-xs">
                                        Jadikan Default
                                    </button>
                                </form>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-card>
</x-layouts.app>
