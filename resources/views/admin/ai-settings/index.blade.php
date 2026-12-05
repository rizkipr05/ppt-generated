@php
    $currentProvider = old('ai_provider', $config['ai_provider']);
    $currentEndpoint = (string) old('ai_endpoint', $config['ai_endpoint']);
    $initialPreset = match (true) {
        $currentProvider === 'antigravity' => 'local',
        $currentProvider === 'gemini' => 'gemini',
        $currentProvider === 'custom' && str_contains(strtolower($currentEndpoint), 'groq.com') => 'groq',
        $currentProvider === 'openai' => 'openai',
        default => 'openai',
    };
@endphp

<x-layouts.app title="Pengaturan Layanan AI" subtitle="Pilih cara aplikasi menyusun narasi SOAP dan membaca foto catatan medis">
    <div x-data="aiSettingsHelper({
        initialPreset: @js($initialPreset),
        provider: @js($currentProvider),
        model: @js(old('ai_model', $config['ai_model'])),
        endpoint: @js($currentEndpoint),
        ocrProvider: @js(old('ocr_provider', $config['ocr_provider'])),
        ocrModel: @js(old('ocr_model', $config['ocr_model'])),
        ocrEndpoint: @js(old('ocr_endpoint', $config['ocr_endpoint'])),
        hasSavedKey: @js((bool) $aiKeyInfo['has_value']),
        antigravityAvailable: @js((bool) $antigravityAvailable),
        testUrl: @js(route('admin.ai-settings.test-connection')),
        csrfToken: @js(csrf_token())
    })" class="space-y-5">

        {{-- 1. Kartu Status Koneksi yang Mudah Dipahami --}}
        <div class="p-4 rounded-[12px] border flex flex-wrap items-center justify-between gap-4"
             :class="isReadyBanner ? 'bg-emerald-50/70 border-emerald-200' : 'bg-amber-50/70 border-amber-200'">
            <div class="flex items-start gap-3">
                <span class="w-9 h-9 rounded-[10px] flex items-center justify-center shrink-0 border"
                      :class="isReadyBanner ? 'bg-emerald-100 border-emerald-200 text-emerald-700' : 'bg-amber-100 border-amber-200 text-amber-700'">
                    <i data-lucide="sparkles" class="w-4 h-4"></i>
                </span>
                <div>
                    <p class="text-sm font-bold" :class="isReadyBanner ? 'text-emerald-950' : 'text-amber-950'" x-text="statusHeadline"></p>
                    <p class="text-xs mt-0.5" :class="isReadyBanner ? 'text-emerald-800' : 'text-amber-800'" x-text="statusSubtext"></p>
                </div>
            </div>

            <button type="button" @click="runConnectionTest()" :disabled="testing" class="btn-secondary text-xs bg-white shrink-0">
                <i data-lucide="wifi" class="w-3.5 h-3.5"></i>
                <span x-text="testing ? 'Sedang Mengecek...' : 'Cek Koneksi AI'"></span>
            </button>
        </div>

        <template x-if="testResult">
            <div class="rounded-[12px] border px-4 py-3 text-xs flex items-center gap-2.5"
                 :class="testResult.ok ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-amber-50 border-amber-200 text-amber-900'">
                <span class="font-bold" x-text="testResult.ok ? 'Berhasil:' : 'Info:'"></span>
                <span class="break-words [overflow-wrap:anywhere]" x-text="testResult.message"></span>
            </div>
        </template>

        {{-- 2. Form Utama yang Sederhana untuk Orang Awam --}}
        <form method="POST" action="{{ route('admin.ai-settings.update') }}" class="space-y-5">
            @csrf
            @method('PUT')

            <x-card title="Pilih Layanan AI yang Digunakan" subtitle="Klik salah satu pilihan di bawah sesuai tempat aplikasi dijalankan">
                <div class="space-y-5">
                    {{-- 4 Kartu Pilihan Mudah --}}
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        {{-- Opsi 1: AI Lokal --}}
                        <button type="button" @click="selectPreset('local')"
                                :class="preset === 'local' ? 'border-[#2563EB] bg-blue-50/50 ring-1 ring-[#2563EB]' : 'border-[#E2E8F0] bg-white hover:bg-slate-50'"
                                class="p-4 rounded-[12px] border text-left transition-all cursor-pointer">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-bold text-[#1E293B]">1. AI Lokal (Tanpa Kunci API)</span>
                                <span class="badge bg-slate-100 text-slate-700">Khusus Laptop/Lokal</span>
                            </div>
                            <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                                Langsung jalan gratis memakai Antigravity di komputer ini tanpa perlu mendaftar kunci apa pun.
                            </p>
                        </button>

                        {{-- Opsi 2: Google Gemini --}}
                        <button type="button" @click="selectPreset('gemini')"
                                :class="preset === 'gemini' ? 'border-[#2563EB] bg-blue-50/50 ring-1 ring-[#2563EB]' : 'border-[#E2E8F0] bg-white hover:bg-slate-50'"
                                class="p-4 rounded-[12px] border text-left transition-all cursor-pointer">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-bold text-[#1E293B]">2. Google Gemini</span>
                                <span class="badge bg-emerald-50 text-emerald-700 border border-emerald-200">Cocok untuk cPanel • Gratis</span>
                            </div>
                            <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                                Paling praktis saat sudah di-hosting (cPanel). Cukup 1 kunci gratis dari akun Gmail untuk narasi &amp; baca foto SOAP.
                            </p>
                        </button>

                        {{-- Opsi 3: Groq Cloud --}}
                        <button type="button" @click="selectPreset('groq')"
                                :class="preset === 'groq' ? 'border-[#2563EB] bg-blue-50/50 ring-1 ring-[#2563EB]' : 'border-[#E2E8F0] bg-white hover:bg-slate-50'"
                                class="p-4 rounded-[12px] border text-left transition-all cursor-pointer">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-bold text-[#1E293B]">3. Groq Cloud (Super Cepat)</span>
                                <span class="badge bg-blue-50 text-[#2563EB] border border-blue-200">Cocok untuk cPanel • Gratis</span>
                            </div>
                            <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                                Proses narasi sangat cepat (~1–2 detik) dan punya kuota harian gratis yang besar.
                            </p>
                        </button>

                        {{-- Opsi 4: OpenAI / Lainnya --}}
                        <button type="button" @click="selectPreset('openai')"
                                :class="preset === 'openai' ? 'border-[#2563EB] bg-blue-50/50 ring-1 ring-[#2563EB]' : 'border-[#E2E8F0] bg-white hover:bg-slate-50'"
                                class="p-4 rounded-[12px] border text-left transition-all cursor-pointer">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-bold text-[#1E293B]">4. OpenAI (ChatGPT) / Lainnya</span>
                                <span class="badge bg-slate-100 text-slate-600">Berbayar</span>
                            </div>
                            <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                                Gunakan jika rumah sakit memiliki langganan API Key resmi dari OpenAI atau penyedia lain.
                            </p>
                        </button>
                    </div>

                    {{-- Penjelasan / Input Kunci API (Hanya muncul jika BUKAN AI Lokal!) --}}
                    <div x-show="preset === 'local'" class="p-4 rounded-[10px] bg-slate-50 border border-[#E2E8F0] text-xs text-slate-600 space-y-1">
                        <p class="font-semibold text-[#1E293B]">Tidak ada kolom yang perlu diisi pada mode ini.</p>
                        <p>Semua proses penyusunan narasi SOAP dan pembacaan foto catatan otomatis ditangani oleh Antigravity di perangkat ini. Klik <strong>Simpan Pengaturan</strong> jika Anda baru saja berpindah ke mode ini.</p>
                    </div>

                    <div x-show="preset !== 'local'" x-cloak class="p-4 rounded-[12px] bg-[#F8FAFC] border border-[#E2E8F0] space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <label class="saas-label mb-0" x-text="apiKeyLabel"></label>
                            <a x-show="keyGuideUrl" :href="keyGuideUrl" target="_blank" rel="noopener"
                               class="text-xs font-semibold text-[#2563EB] hover:underline inline-flex items-center gap-1">
                                <span x-text="keyGuideLabel"></span> ↗
                            </a>
                        </div>

                        <input type="password" name="ai_api_key" autocomplete="new-password"
                               placeholder="Tempel kode Kunci API (API Key) di sini..." class="saas-input bg-white">

                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                            <span>
                                Status kunci tersimpan:
                                @if($aiKeyInfo['has_value'])
                                    <strong class="text-emerald-700">Sudah tersimpan ({{ $aiKeyInfo['masked'] }})</strong> — kosongkan kolom di atas jika tidak ingin mengganti.
                                @else
                                    <strong class="text-amber-700">Belum ada kunci tersimpan</strong> — silakan isi kolom di atas lalu klik Simpan.
                                @endif
                            </span>
                            @if($aiKeyInfo['source'] === 'database')
                                <label class="inline-flex items-center gap-1.5 text-rose-600 cursor-pointer font-medium">
                                    <input type="checkbox" name="clear_ai_api_key" value="1"> Hapus kunci tersimpan
                                </label>
                            @endif
                        </div>
                    </div>

                    {{-- Mode Cadangan Otomatis (Dijelaskan dengan Bahasa Sederhana) --}}
                    <label class="flex items-start gap-2.5 p-3.5 rounded-[10px] border border-[#E2E8F0] bg-white cursor-pointer">
                        <input type="checkbox" name="ai_fallback_enabled" value="1" @checked($config['ai_fallback_enabled']) class="mt-0.5 rounded border-slate-300 text-[#2563EB]">
                        <div class="text-xs">
                            <span class="font-semibold text-[#1E293B] block">Tetap jalankan penyusun otomatis lokal bila AI belum siap (Direkomendasikan)</span>
                            <span class="text-slate-500">Jika kunci AI belum diisi, dokter tetap bisa membuat SOAP dan mengunduh file PowerPoint tanpa hambatan.</span>
                        </div>
                    </label>

                    {{-- Nilai konfigurasi teknis dikirim otomatis sesuai kartu yang dipilih --}}
                    <input type="hidden" name="ai_provider" :value="provider">
                    <input type="hidden" name="ai_model" :value="model">
                    <input type="hidden" name="ai_endpoint" :value="endpoint">
                    <input type="hidden" name="ocr_provider" :value="ocrProvider">
                    <input type="hidden" name="ocr_model" :value="ocrModel">
                    <input type="hidden" name="ocr_endpoint" :value="ocrEndpoint">
                    <input type="hidden" name="ocr_api_key" value="">
                    <input type="hidden" name="soap_max_upload_mb" value="{{ old('soap_max_upload_mb', $config['soap_max_upload_mb']) }}">
                    <input type="hidden" name="ai_system_prompt" value="{{ old('ai_system_prompt', $config['ai_system_prompt']) }}">

                    <div class="pt-2 flex items-center justify-end gap-3">
                        <button type="submit" class="btn-primary">
                            <i data-lucide="save" class="w-4 h-4"></i> Simpan Pengaturan AI
                        </button>
                    </div>
                </div>
            </x-card>
        </form>

        {{-- 3. Riwayat Pemakaian AI (Dibuat Lipat & Bahasa Sederhana) --}}
        <details class="saas-card p-4">
            <summary class="text-sm font-bold text-[#1E293B] cursor-pointer flex items-center justify-between">
                <span>Riwayat Aktivitas AI Terbaru</span>
                <span class="text-xs font-normal text-[#2563EB]">Klik untuk lihat / sembunyikan</span>
            </summary>

            <div class="mt-4">
                @if($logs->isEmpty())
                    <p class="text-xs text-slate-500 py-4 text-center">Belum ada riwayat pemakaian AI.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-xs text-left">
                            <thead class="uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                                <tr>
                                    <th class="px-3 py-2.5">Waktu</th>
                                    <th class="px-3 py-2.5">Aktivitas</th>
                                    <th class="px-3 py-2.5">Layanan</th>
                                    <th class="px-3 py-2.5">Kode SOAP</th>
                                    <th class="px-3 py-2.5">Hasil</th>
                                    <th class="px-3 py-2.5">Waktu Proses</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#E2E8F0]">
                                @foreach($logs as $log)
                                    @php
                                        $friendlyType = match ($log->process_type) {
                                            'soap_generation' => 'Menyusun Narasi SOAP',
                                            'soap_regeneration' => 'Menyusun Ulang SOAP',
                                            'ocr_extraction' => 'Membaca Foto / Dokumen',
                                            default => $log->process_type,
                                        };
                                        $seconds = $log->duration_ms ? number_format($log->duration_ms / 1000, 1) . ' dtk' : '-';
                                    @endphp
                                    <tr>
                                        <td class="px-3 py-2.5 text-slate-500 whitespace-nowrap">{{ $log->created_at->format('d/m/Y H:i') }}</td>
                                        <td class="px-3 py-2.5 font-medium text-[#1E293B]">{{ $friendlyType }}</td>
                                        <td class="px-3 py-2.5 text-slate-600">{{ $log->provider === 'clinical-formatter-fallback' ? 'Mode Lokal Bawaan' : ucfirst($log->provider) }}</td>
                                        <td class="px-3 py-2.5 font-mono">{{ $log->soapRecord?->soap_code ?? '-' }}</td>
                                        <td class="px-3 py-2.5">
                                            <x-status-badge :status="$log->status" />
                                            @if($log->error_message)
                                                <p class="text-[11px] text-rose-600 mt-0.5 max-w-xs truncate" title="{{ $log->error_message }}">{{ $log->error_message }}</p>
                                            @endif
                                        </td>
                                        <td class="px-3 py-2.5 text-slate-500">{{ $seconds }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3">{{ $logs->links() }}</div>
                @endif
            </div>
        </details>
    </div>

    <script>
    function aiSettingsHelper(cfg) {
        return {
            preset: cfg.initialPreset || 'local',
            provider: cfg.provider,
            model: cfg.model,
            endpoint: cfg.endpoint,
            ocrProvider: cfg.ocrProvider,
            ocrModel: cfg.ocrModel,
            ocrEndpoint: cfg.ocrEndpoint,
            testing: false,
            testResult: null,

            get isReadyBanner() {
                if (this.preset === 'local') {
                    return cfg.antigravityAvailable;
                }
                return cfg.hasSavedKey;
            },
            get statusHeadline() {
                if (this.preset === 'local') {
                    return cfg.antigravityAvailable
                        ? 'AI Lokal Siap Digunakan (Tanpa Kunci API)'
                        : 'AI Lokal Belum Terdeteksi di Server Ini';
                }
                return cfg.hasSavedKey
                    ? 'Layanan AI Online Siap Digunakan'
                    : 'Tinggal Masukkan Kunci API (API Key) lalu Klik Simpan';
            },
            get statusSubtext() {
                if (this.preset === 'local') {
                    return cfg.antigravityAvailable
                        ? 'Dokter sudah bisa langsung membuat narasi SOAP dan membaca foto catatan secara otomatis.'
                        : 'Jika aplikasi ini sudah di-hosting di cPanel, silakan pilih Kartu 2 (Google Gemini) atau Kartu 3 (Groq) di bawah.';
                }
                return cfg.hasSavedKey
                    ? 'Kunci akses sudah tersimpan terenkripsi. Klik tombol "Cek Koneksi AI" di kanan jika ingin mengetes.'
                    : 'Klik link panduan biru di bawah untuk mengambil Kunci API gratis, tempel di kolom yang tersedia, lalu simpan.';
            },
            get apiKeyLabel() {
                if (this.preset === 'gemini') return 'Kunci API Google Gemini *';
                if (this.preset === 'groq') return 'Kunci API Groq Cloud *';
                return 'Kunci API (API Key) *';
            },
            get keyGuideLabel() {
                if (this.preset === 'gemini') return 'Cara ambil Kunci Gratis di Google AI Studio';
                if (this.preset === 'groq') return 'Cara ambil Kunci Gratis di Groq Console';
                if (this.preset === 'openai') return 'Buka halaman API Key OpenAI';
                return '';
            },
            get keyGuideUrl() {
                if (this.preset === 'gemini') return 'https://aistudio.google.com/app/apikey';
                if (this.preset === 'groq') return 'https://console.groq.com/keys';
                if (this.preset === 'openai') return 'https://platform.openai.com/api-keys';
                return '';
            },
            selectPreset(mode) {
                this.preset = mode;
                if (mode === 'local') {
                    this.provider = 'antigravity';
                    this.model = 'default';
                    this.endpoint = '';
                    this.ocrProvider = 'antigravity';
                    this.ocrModel = 'default';
                    this.ocrEndpoint = '';
                } else if (mode === 'gemini') {
                    this.provider = 'gemini';
                    this.model = 'gemini-2.5-flash';
                    this.endpoint = '';
                    this.ocrProvider = 'gemini_vision';
                    this.ocrModel = 'gemini-2.5-flash';
                    this.ocrEndpoint = '';
                } else if (mode === 'groq') {
                    this.provider = 'custom';
                    this.model = 'meta-llama/llama-4-scout-17b-16e-instruct';
                    this.endpoint = 'https://api.groq.com/openai/v1/chat/completions';
                    this.ocrProvider = 'ai_vision';
                    this.ocrModel = 'meta-llama/llama-4-scout-17b-16e-instruct';
                    this.ocrEndpoint = 'https://api.groq.com/openai/v1/chat/completions';
                } else if (mode === 'openai') {
                    this.provider = 'openai';
                    this.model = 'gpt-4o-mini';
                    this.endpoint = 'https://api.openai.com/v1/chat/completions';
                    this.ocrProvider = 'ai_vision';
                    this.ocrModel = 'gpt-4o-mini';
                    this.ocrEndpoint = '';
                }
            },
            runConnectionTest() {
                this.testing = true;
                this.testResult = null;
                fetch(cfg.testUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': cfg.csrfToken,
                        'Accept': 'application/json',
                    },
                })
                    .then(r => r.json())
                    .then(d => {
                        this.testResult = d;
                        this.testing = false;
                        window.showToast?.({
                            type: d.ok ? 'success' : 'warning',
                            title: d.ok ? 'Koneksi AI Berhasil' : 'Hasil Cek Koneksi',
                            message: d.message,
                        });
                    })
                    .catch(() => {
                        this.testResult = { ok: false, message: 'Gagal menghubungi server.' };
                        this.testing = false;
                    });
            }
        };
    }
    </script>
</x-layouts.app>
