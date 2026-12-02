<x-layouts.app title="Template PowerPoint Resmi" subtitle="Kelola template PPTX rumah sakit untuk ekspor Morning Report">
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Upload Form --}}
        <x-card title="Upload Template PPTX Baru" subtitle="Gunakan template resmi rumah sakit (.pptx)">
            <form method="POST" action="{{ route('admin.ppt-templates.store') }}" enctype="multipart/form-data" class="space-y-4">
                @csrf
                <div>
                    <label class="saas-label">Nama Template *</label>
                    <input type="text" name="name" value="{{ old('name') }}" required placeholder="Template Morning Report 2026" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Nama Rumah Sakit / Unit</label>
                    <input type="text" name="hospital_name" value="{{ old('hospital_name', config('ai_soap.hospital.name')) }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Deskripsi</label>
                    <textarea name="description" rows="2" class="saas-input" placeholder="Keterangan pemakaian template...">{{ old('description') }}</textarea>
                </div>
                <div>
                    <label class="saas-label">File Template (.pptx) *</label>
                    <input type="file" name="template_file" accept=".pptx" required class="saas-input text-xs">
                    <p class="mt-1 text-[11px] text-slate-500">Mendukung template dengan placeholder <code>@{{patient_name}}</code> maupun template polos berlogo rumah sakit (sistem otomatis mempertahankan tema & logo).</p>
                </div>
                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="activate_now" value="1" checked class="rounded border-slate-300 text-[#2563EB]">
                    <span>Langsung jadikan template aktif</span>
                </label>

                <button type="submit" class="btn-primary w-full">
                    <i data-lucide="upload" class="w-4 h-4"></i> Upload & Analisis Template
                </button>
            </form>

            <div class="mt-5 pt-4 border-t border-[#E2E8F0] space-y-2">
                <a href="{{ route('files.ppt-templates.sample', ['variant' => 'complete15']) }}" class="btn-secondary w-full text-xs">
                    <i data-lucide="download" class="w-4 h-4"></i> Unduh Contoh Lengkap (15 Slide)
                </a>
                <a href="{{ route('files.ppt-templates.sample', ['variant' => 'standard12']) }}" class="btn-secondary w-full text-xs">
                    <i data-lucide="download" class="w-4 h-4"></i> Unduh Contoh Standar 2 (12 Slide)
                </a>
            </div>
        </x-card>

        {{-- Daftar Template --}}
        <div class="lg:col-span-2 space-y-6">
            <x-card title="Daftar Template PowerPoint">
                @if($templates->isEmpty())
                    <x-empty-state icon="presentation" title="Belum ada template PPTX" description="Silakan unggah template PowerPoint resmi rumah sakit." />
                @else
                    <div class="space-y-3">
                        @foreach($templates as $tpl)
                            <div class="p-4 rounded-[10px] border {{ $tpl->is_active ? 'border-[#2563EB] bg-blue-50/30' : 'border-[#E2E8F0] bg-white' }}">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2">
                                            <h3 class="font-bold text-[#1E293B] text-sm">{{ $tpl->name }}</h3>
                                            @if($tpl->is_active)
                                                <x-status-badge status="active" />
                                            @endif
                                            @if($tpl->is_default)
                                                <span class="px-2 py-0.5 rounded-full text-[11px] font-medium bg-slate-100 text-slate-600">Default</span>
                                            @endif
                                        </div>
                                        <p class="text-xs text-slate-500 mt-0.5">{{ $tpl->description ?: $tpl->file_name }}</p>
                                        <p class="text-xs text-slate-400 mt-1">
                                            {{ $tpl->slide_count }} slide • {{ number_format($tpl->file_size / 1024, 1) }} KB • Dipakai {{ $tpl->exports_count }}x
                                        </p>
                                        @if(!empty($tpl->detected_placeholders))
                                            <p class="text-[11px] text-[#2563EB] mt-1">
                                                Terdeteksi {{ count($tpl->detected_placeholders) }} placeholder dinamis
                                            </p>
                                        @else
                                            <p class="text-[11px] text-slate-500 mt-1">
                                                Mode Branding RS: tema & logo template dipertahankan untuk 8 slide Morning Report otomatis.
                                            </p>
                                        @endif
                                    </div>

                                    <div class="flex flex-wrap items-center gap-1.5">
                                        @if(! $tpl->is_active)
                                            <form method="POST" action="{{ route('admin.ppt-templates.activate', $tpl) }}">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="btn-primary py-1.5 px-2.5 text-xs">Aktifkan</button>
                                            </form>
                                        @endif
                                        <a href="{{ route('files.ppt-templates.preview', $tpl) }}" class="btn-secondary py-1.5 px-2.5 text-xs">
                                            <i data-lucide="eye" class="w-3.5 h-3.5"></i> Preview
                                        </a>
                                        <a href="{{ route('files.ppt-templates.download', $tpl) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Unduh</a>
                                        <a href="{{ route('admin.ppt-templates.edit', $tpl) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Edit</a>
                                        @if(! $tpl->is_active && $tpl->exports_count === 0)
                                            <form method="POST" action="{{ route('admin.ppt-templates.destroy', $tpl) }}"
                                                  data-confirm-title="Hapus Template PPTX?"
                                                  data-confirm-message="Template '{{ $tpl->name }}' akan dihapus permanen dari sistem."
                                                  data-confirm-button="Ya, Hapus"
                                                  data-confirm-variant="danger">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-icon-danger" title="Hapus">
                                                    <i data-lucide="trash-2" class="w-4 h-4"></i>
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-card>

            <x-card title="Referensi Placeholder Resmi" subtitle="Gunakan tag berikut di dalam slide PPTX jika ingin posisi kolom kustom">
                <div class="flex flex-wrap gap-1.5">
                    @foreach($supportedPlaceholders as $tag)
                        <code class="px-2 py-1 rounded bg-slate-100 text-slate-700 text-xs border border-slate-200">&#123;&#123;{{ $tag }}&#125;&#125;</code>
                    @endforeach
                </div>
            </x-card>
        </div>
    </div>
</x-layouts.app>
