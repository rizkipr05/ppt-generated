<x-layouts.app title="Pengaturan AI & OCR" subtitle="Konfigurasi LLM, AI Vision OCR, prompt medis, dan log pemrosesan">
    <div x-data="{ testing: false, testResult: null }">
        <form method="POST" action="{{ route('admin.ai-settings.update') }}" class="space-y-6">
            @csrf
            @method('PUT')

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <x-card title="Konfigurasi LLM (AI SOAP Generator)" subtitle="API key tersimpan terenkripsi dan tidak pernah ditampilkan penuh">
                    <div class="space-y-4">
                        <div>
                            <label class="saas-label">Provider AI *</label>
                            <select name="ai_provider" class="saas-input">
                                <option value="antigravity" @selected($config['ai_provider'] === 'antigravity')>Antigravity AI (Lokal — Tanpa API Key)</option>
                                <option value="openai" @selected($config['ai_provider'] === 'openai')>OpenAI / Compatible</option>
                                <option value="gemini" @selected($config['ai_provider'] === 'gemini')>Google Gemini</option>
                                <option value="anthropic" @selected($config['ai_provider'] === 'anthropic')>Anthropic Claude</option>
                                <option value="custom" @selected($config['ai_provider'] === 'custom')>Custom LLM Endpoint</option>
                            </select>
                        </div>
                        <div>
                            <label class="saas-label">Model AI *</label>
                            <input type="text" name="ai_model" value="{{ old('ai_model', $config['ai_model']) }}" required class="saas-input">
                        </div>
                        <div>
                            <label class="saas-label">API Endpoint</label>
                            <input type="url" name="ai_endpoint" value="{{ old('ai_endpoint', $config['ai_endpoint']) }}" class="saas-input">
                        </div>
                        <div>
                            <label class="saas-label">API Key AI (Isi hanya jika ingin mengganti)</label>
                            <input type="password" name="ai_api_key" autocomplete="new-password" placeholder="Masukkan API key baru..." class="saas-input">
                            <div class="mt-1.5 flex items-center justify-between text-xs text-slate-500">
                                <span>Status saat ini: <code class="text-slate-700">{{ $aiKeyInfo['masked'] }}</code> ({{ $aiKeyInfo['source'] }})</span>
                                @if($aiKeyInfo['source'] === 'database')
                                    <label class="inline-flex items-center gap-1 text-rose-600 cursor-pointer">
                                        <input type="checkbox" name="clear_ai_api_key" value="1"> Hapus key DB
                                    </label>
                                @endif
                            </div>
                        </div>
                        <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="ai_fallback_enabled" value="1" @checked($config['ai_fallback_enabled']) class="rounded border-slate-300 text-[#2563EB]">
                            <span>Aktifkan mode penyusun klinis fallback jika API Key kosong</span>
                        </label>
                    </div>
                </x-card>
Solusinya sangat mudah (tanpa ubah kode): Saat di lokal/laptop Anda bebas pakai Antigravity AI (agy), lalu begitu naik ke cPanel tinggal buka menu Admin → Pengaturan AI & OCR (index.blade.php) dan ubah provider ke Google Gemini (bisa ambil API Key gratis dari Google AI Studio), OpenAI, atau Custom Endpoint (Groq/OpenRouter). Pemanggilan API memakai HTTPS biasa (cURL), sehingga 100% jalan lancar di semua paket cPanel dan jauh lebih cepat (~2–5 detik per SOAP).
                <x-card title="Konfigurasi OCR & Upload Dokumen" subtitle="Pembacaan formulir SOAP scan (JPG, PNG, PDF)">
                    <div class="space-y-4">
                        <div>
                            <label class="saas-label">Provider OCR *</label>
                            <select name="ocr_provider" class="saas-input">
                                <option value="antigravity" @selected($config['ocr_provider'] === 'antigravity')>Antigravity AI (Lokal — Tanpa API Key)</option>
                                <option value="ai_vision" @selected($config['ocr_provider'] === 'ai_vision')>AI Vision (OpenAI Compatible)</option>
                                <option value="gemini_vision" @selected($config['ocr_provider'] === 'gemini_vision')>Google Gemini Vision</option>
                                <option value="custom_ocr" @selected($config['ocr_provider'] === 'custom_ocr')>Custom OCR REST API</option>
                            </select>
                        </div>
                        <div>
                            <label class="saas-label">Model OCR / Vision *</label>
                            <input type="text" name="ocr_model" value="{{ old('ocr_model', $config['ocr_model']) }}" required class="saas-input">
                        </div>
                        <div>
                            <label class="saas-label">API Endpoint OCR (Opsional)</label>
                            <input type="url" name="ocr_endpoint" value="{{ old('ocr_endpoint', $config['ocr_endpoint']) }}" class="saas-input" placeholder="Kosongkan untuk mengikuti endpoint AI">
                        </div>
                        <div>
                            <label class="saas-label">API Key OCR (Opsional, default mengikuti AI Key)</label>
                            <input type="password" name="ocr_api_key" autocomplete="new-password" placeholder="Masukkan OCR API key baru..." class="saas-input">
                            <div class="mt-1.5 flex items-center justify-between text-xs text-slate-500">
                                <span>Status saat ini: <code class="text-slate-700">{{ $ocrKeyInfo['masked'] }}</code> ({{ $ocrKeyInfo['source'] }})</span>
                                @if($ocrKeyInfo['source'] === 'database')
                                    <label class="inline-flex items-center gap-1 text-rose-600 cursor-pointer">
                                        <input type="checkbox" name="clear_ocr_api_key" value="1"> Hapus key DB
                                    </label>
                                @endif
                            </div>
                        </div>
                        <div>
                            <label class="saas-label">Batas Ukuran Upload Formulir (MB) *</label>
                            <input type="number" name="soap_max_upload_mb" min="1" max="50" value="{{ old('soap_max_upload_mb', $config['soap_max_upload_mb']) }}" required class="saas-input max-w-[160px]">
                        </div>
                    </div>
                </x-card>
            </div>

            <x-card title="System Prompt AI Klinis" subtitle="Aturan ketat: dilarang mengarang hasil, dilarang mengubah vital sign">
                <textarea name="ai_system_prompt" rows="8" required class="saas-input font-mono text-xs">{{ old('ai_system_prompt', $config['ai_system_prompt']) }}</textarea>

                <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <button type="button"
                            @click="testing = true; testResult = null; fetch('{{ route('admin.ai-settings.test-connection') }}', { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } }).then(r => r.json()).then(d => { testResult = d; testing = false; window.showToast?.({ type: d.ok ? 'success' : 'warning', title: d.ok ? 'Koneksi API Berhasil' : 'Pengujian Koneksi', message: d.message }); $nextTick(() => window.refreshLucideIcons?.()); }).catch(() => { testResult = { ok: false, message: 'Gagal menghubungi server.' }; testing = false; window.showToast?.({ type: 'error', title: 'Koneksi Gagal', message: 'Gagal menghubungi server.' }); $nextTick(() => window.refreshLucideIcons?.()); })"
                            :disabled="testing"
                            class="btn-secondary">
                        <i data-lucide="wifi" class="w-4 h-4"></i>
                        <span x-text="testing ? 'Menguji Koneksi...' : 'Test Koneksi API'"></span>
                    </button>

                    <button type="submit" class="btn-primary">
                        <i data-lucide="save" class="w-4 h-4"></i> Simpan Konfigurasi AI & OCR
                    </button>
                </div>

                <template x-if="testResult">
                    <div class="mt-4 rounded-[12px] border px-4 py-3 text-xs flex items-start gap-3"
                         :class="testResult.ok ? 'bg-emerald-50/70 border-emerald-200 text-emerald-900' : 'bg-amber-50/70 border-amber-200 text-amber-900'">
                        <span class="w-7 h-7 rounded-[8px] border flex items-center justify-center shrink-0"
                              :class="testResult.ok ? 'bg-emerald-100 border-emerald-200 text-emerald-700' : 'bg-amber-100 border-amber-200 text-amber-700'">
                            <i x-show="testResult.ok" data-lucide="check-circle-2" class="w-4 h-4"></i>
                            <i x-show="!testResult.ok" data-lucide="alert-triangle" class="w-4 h-4"></i>
                        </span>
                        <div class="min-w-0 pt-1">
                            <span class="font-medium break-words [overflow-wrap:anywhere]" x-text="testResult.message"></span>
                        </div>
                    </div>
                </template>
            </x-card>
        </form>

        <x-card title="Log Pemrosesan AI & OCR" subtitle="Audit pemanggilan API, token, latensi, dan error" class="mt-6">
            @if($logs->isEmpty())
                <x-empty-state icon="cpu" title="Belum ada log pemrosesan AI" description="Log akan tercatat otomatis saat dokter mengekstrak formulir atau memproses SOAP." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-xs text-left">
                        <thead class="uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                            <tr>
                                <th class="px-3 py-2.5">Waktu</th>
                                <th class="px-3 py-2.5">Proses</th>
                                <th class="px-3 py-2.5">Provider / Model</th>
                                <th class="px-3 py-2.5">SOAP</th>
                                <th class="px-3 py-2.5">Status</th>
                                <th class="px-3 py-2.5">Durasi</th>
                                <th class="px-3 py-2.5">Catatan / Error</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#E2E8F0]">
                            @foreach($logs as $log)
                                <tr>
                                    <td class="px-3 py-2.5 text-slate-500 whitespace-nowrap">{{ $log->created_at->format('d/m/Y H:i') }}</td>
                                    <td class="px-3 py-2.5 font-medium">{{ $log->process_type }}</td>
                                    <td class="px-3 py-2.5">{{ $log->provider }} ({{ $log->model }})</td>
                                    <td class="px-3 py-2.5 font-mono">{{ $log->soapRecord?->soap_code ?? '-' }}</td>
                                    <td class="px-3 py-2.5"><x-status-badge :status="$log->status" /></td>
                                    <td class="px-3 py-2.5">{{ $log->duration_ms ? $log->duration_ms . ' ms' : '-' }}</td>
                                    <td class="px-3 py-2.5 text-rose-600 max-w-xs truncate">{{ $log->error_message ?: '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $logs->links() }}</div>
            @endif
        </x-card>
    </div>
</x-layouts.app>
