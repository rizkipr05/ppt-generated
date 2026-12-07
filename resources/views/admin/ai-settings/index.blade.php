<x-layouts.app title="Pengaturan AI & OCR" subtitle="Masukkan API Key Google Gemini untuk mengaktifkan AI narasi SOAP dan pembacaan foto/PDF (OCR)">
    <div x-data="geminiSettingsHelper({
        hasSavedKey: @js((bool) $aiKeyInfo['has_value']),
        testUrl: @js(route('admin.ai-settings.test-connection')),
        csrfToken: @js(csrf_token())
    })" class="space-y-5">

        {{-- Status Koneksi Singkat --}}
        <div class="p-4 rounded-[12px] border flex flex-wrap items-center justify-between gap-4"
             :class="isReady ? 'bg-emerald-50/70 border-emerald-200' : 'bg-amber-50/70 border-amber-200'">
            <div class="flex items-center gap-3">
                <span class="w-9 h-9 rounded-[10px] flex items-center justify-center shrink-0 border"
                      :class="isReady ? 'bg-emerald-100 border-emerald-200 text-emerald-700' : 'bg-amber-100 border-amber-200 text-amber-700'">
                    <i data-lucide="sparkles" class="w-4 h-4"></i>
                </span>
                <div>
                    <p class="text-sm font-bold" :class="isReady ? 'text-emerald-950' : 'text-amber-950'" x-text="statusHeadline"></p>
                    <p class="text-xs mt-0.5" :class="isReady ? 'text-emerald-800' : 'text-amber-800'" x-text="statusSubtext"></p>
                </div>
            </div>

            <button type="button" @click="runConnectionTest()" :disabled="testing" class="btn-secondary text-xs bg-white shrink-0">
                <i data-lucide="wifi" class="w-3.5 h-3.5"></i>
                <span x-text="testing ? 'Mengecek...' : 'Cek Koneksi'"></span>
            </button>
        </div>

        <template x-if="testResult">
            <div class="rounded-[12px] border px-4 py-3 text-xs flex items-center gap-2.5"
                 :class="testResult.ok ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-amber-50 border-amber-200 text-amber-900'">
                <span class="font-bold" x-text="testResult.ok ? 'Berhasil:' : 'Info:'"></span>
                <span class="break-words [overflow-wrap:anywhere]" x-text="testResult.message"></span>
            </div>
        </template>

        {{-- Form Tunggal API Key Gemini --}}
        <form method="POST" action="{{ route('admin.ai-settings.update') }}">
            @csrf
            @method('PUT')

            <x-card title="API Key Google Gemini" subtitle="Satu kunci untuk menyusun narasi SOAP dan membaca foto/PDF (OCR)">
                <div class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label for="ai_api_key_input" class="saas-label mb-0">Gemini API Key</label>
                    </div>

                    <div class="relative">
                        <input id="ai_api_key_input"
                               :type="showApiKey ? 'text' : 'password'"
                               name="ai_api_key"
                               x-model="apiKeyInput"
                               autocomplete="new-password"
                               placeholder="{{ $aiKeyInfo['has_value'] ? 'Biarkan kosong jika tetap memakai API Key yang tersimpan...' : 'Tempel Gemini API Key di sini...' }}"
                               class="saas-input bg-white pr-24">
                        <button type="button" @click="showApiKey = !showApiKey"
                                class="absolute right-2 top-1/2 -translate-y-1/2 px-2.5 py-1 text-[11px] font-medium text-slate-600 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 rounded-[6px] transition-colors">
                            <span x-text="showApiKey ? 'Sembunyikan' : 'Lihat'"></span>
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                        <span>
                            Status:
                            @if($aiKeyInfo['has_value'])
                                <strong class="text-emerald-700">Tersimpan ({{ $aiKeyInfo['masked'] }})</strong>
                            @else
                                <strong class="text-amber-700">Belum diisi</strong>
                            @endif
                        </span>
                        @if($aiKeyInfo['source'] === 'database')
                            <label class="inline-flex items-center gap-1.5 text-rose-600 cursor-pointer font-medium">
                                <input type="checkbox" name="clear_ai_api_key" value="1"> Hapus API Key tersimpan
                            </label>
                        @endif
                    </div>

                    <input type="hidden" name="ai_provider" value="gemini">
                    <input type="hidden" name="ai_model" value="gemini-3.5-flash-lite">
                    <input type="hidden" name="ai_endpoint" value="">
                    <input type="hidden" name="ocr_provider" value="gemini_vision">
                    <input type="hidden" name="ocr_model" value="gemini-3.5-flash-lite">
                    <input type="hidden" name="ocr_endpoint" value="">
                    <input type="hidden" name="ocr_api_key" value="">
                    <input type="hidden" name="ai_fallback_enabled" value="1">
                    <input type="hidden" name="soap_max_upload_mb" value="{{ old('soap_max_upload_mb', $config['soap_max_upload_mb']) }}">
                    <input type="hidden" name="ai_system_prompt" value="{{ old('ai_system_prompt', $config['ai_system_prompt']) }}">

                    <div class="pt-2 flex justify-end">
                        <button type="submit" class="btn-primary">
                            <i data-lucide="save" class="w-4 h-4"></i> Simpan API Key
                        </button>
                    </div>
                </div>
            </x-card>
        </form>

        {{-- Riwayat Pemakaian AI (Lipat) --}}
        <details class="saas-card p-4">
            <summary class="text-sm font-bold text-[#1E293B] cursor-pointer flex items-center justify-between">
                <span>Riwayat Aktivitas AI &amp; OCR Terbaru</span>
                <span class="text-xs font-normal text-[#2563EB]">Lihat / sembunyikan</span>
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
                                    <th class="px-3 py-2.5">Kode SOAP</th>
                                    <th class="px-3 py-2.5">Hasil</th>
                                    <th class="px-3 py-2.5">Durasi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#E2E8F0]">
                                @foreach($logs as $log)
                                    @php
                                        $friendlyType = match ($log->process_type) {
                                            'soap_generation' => 'Menyusun Narasi SOAP',
                                            'soap_regeneration' => 'Menyusun Ulang SOAP',
                                            'ocr_extraction' => 'Membaca Foto / PDF (OCR)',
                                            default => $log->process_type,
                                        };
                                        $seconds = $log->duration_ms ? number_format($log->duration_ms / 1000, 1) . ' dtk' : '-';
                                    @endphp
                                    <tr>
                                        <td class="px-3 py-2.5 text-slate-500 whitespace-nowrap">{{ $log->created_at->format('d/m/Y H:i') }}</td>
                                        <td class="px-3 py-2.5 font-medium text-[#1E293B]">{{ $friendlyType }}</td>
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
    function geminiSettingsHelper(cfg) {
        return {
            apiKeyInput: '',
            showApiKey: false,
            testing: false,
            testResult: null,

            get isReady() {
                return cfg.hasSavedKey || this.apiKeyInput.trim() !== '';
            },
            get statusHeadline() {
                if (this.apiKeyInput.trim() !== '') {
                    return 'API Key Baru Siap Diuji & Disimpan';
                }
                return cfg.hasSavedKey
                    ? 'Google Gemini AI & OCR Aktif'
                    : 'API Key Gemini Belum Diisi';
            },
            get statusSubtext() {
                if (this.apiKeyInput.trim() !== '') {
                    return 'Klik "Cek Koneksi" untuk mengetes atau langsung klik "Simpan API Key".';
                }
                return cfg.hasSavedKey
                    ? 'API Key tersimpan aman dan dipakai otomatis untuk narasi SOAP serta OCR.'
                    : 'Tempel API Key Gemini di form bawah lalu klik Simpan API Key.';
            },
            runConnectionTest() {
                this.testing = true;
                this.testResult = null;
                fetch(cfg.testUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': cfg.csrfToken,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        ai_provider: 'gemini',
                        ai_model: 'gemini-3.5-flash-lite',
                        ai_endpoint: '',
                        ai_api_key: this.apiKeyInput.trim(),
                    }),
                })
                    .then(r => r.json())
                    .then(d => {
                        this.testResult = d;
                        this.testing = false;
                        window.showToast?.({
                            type: d.ok ? 'success' : 'warning',
                            title: d.ok ? 'Koneksi Gemini Berhasil' : 'Hasil Cek Koneksi',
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
