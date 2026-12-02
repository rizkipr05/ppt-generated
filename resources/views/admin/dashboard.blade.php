<x-layouts.app title="Dashboard Admin" subtitle="Ringkasan operasional AI SOAP Generator rumah sakit">
    {{-- KPI Cards --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4">
        <x-stat-card label="Total Pengguna" :value="$stats['total_users']" icon="users" accent="blue" />
        <x-stat-card label="Dokter Aktif" :value="$stats['active_doctors']" icon="user-round-check" accent="emerald" />
        <x-stat-card label="Data Pasien" :value="$stats['total_patients']" icon="heart-pulse" accent="indigo" />
        <x-stat-card label="Total SOAP Dibuat" :value="$stats['total_soaps']" icon="file-text" accent="blue" />
        <x-stat-card label="PPT Berhasil Diekspor" :value="$stats['total_ppt_exports']" icon="presentation" accent="emerald" />
        <x-stat-card label="Menunggu Review" :value="$stats['waiting_review_soaps']" icon="clock" accent="amber" />
    </div>

    {{-- Charts --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <x-card title="Aktivitas Pembuatan SOAP (14 Hari Terakhir)" subtitle="Jumlah formulir SOAP yang dibuat setiap hari">
            <div class="h-64">
                <canvas id="soapDailyChart"></canvas>
            </div>
        </x-card>

        <x-card title="Penggunaan Sistem (6 Bulan Terakhir)" subtitle="Perbandingan SOAP dibuat dan PPTX yang dihasilkan">
            <div class="h-64">
                <canvas id="systemUsageChart"></canvas>
            </div>
        </x-card>
    </div>

    {{-- Bottom Row: Integration Status + Recent Activity --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <x-card title="Status Integrasi AI & OCR" subtitle="Kesiapan mesin pemrosesan medis">
            <div class="space-y-4 text-sm">
                <div class="p-3.5 rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC] flex items-center justify-between">
                    <div>
                        <p class="text-xs text-slate-500">Provider LLM</p>
                        <p class="font-semibold text-[#1E293B]">{{ strtoupper($integrationStatus['ai_provider']) }} ({{ $integrationStatus['ai_model'] }})</p>
                    </div>
                    <x-status-badge :status="$integrationStatus['ai_has_key'] ? 'active' : 'fallback'" />
                </div>

                <div class="p-3.5 rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC] flex items-center justify-between">
                    <div>
                        <p class="text-xs text-slate-500">Provider OCR / Vision</p>
                        <p class="font-semibold text-[#1E293B]">{{ strtoupper($integrationStatus['ocr_provider']) }}</p>
                    </div>
                    <x-status-badge :status="$integrationStatus['ocr_has_key'] ? 'active' : 'fallback'" />
                </div>

                <div class="p-3.5 rounded-[10px] border border-[#E2E8F0] bg-[#F8FAFC] flex items-center justify-between">
                    <div>
                        <p class="text-xs text-slate-500">Mode Fallback Tanpa API</p>
                        <p class="font-semibold text-[#1E293B]">{{ $integrationStatus['fallback_enabled'] ? 'Aktif (Siap Uji)' : 'Nonaktif' }}</p>
                    </div>
                    <x-status-badge :status="$integrationStatus['fallback_enabled'] ? 'active' : 'inactive'" />
                </div>

                @if($integrationStatus['last_ai_log'])
                    <div class="text-xs text-slate-500 pt-1">
                        Pemrosesan terakhir: <span class="font-medium text-slate-700">{{ $integrationStatus['last_ai_log']->created_at->diffForHumans() }}</span>
                        (<x-status-badge :status="$integrationStatus['last_ai_log']->status" />)
                    </div>
                @endif

                <a href="{{ route('admin.ai-settings.index') }}" class="btn-secondary w-full text-xs">
                    <i data-lucide="cpu" class="w-4 h-4"></i>
                    Kelola Pengaturan AI & OCR
                </a>
            </div>
        </x-card>

        <x-card title="Aktivitas Terbaru Pengguna" subtitle="Log audit operasional sistem" class="lg:col-span-2">
            @if($recentActivities->isEmpty())
                <x-empty-state icon="activity" title="Belum ada aktivitas tercatat" description="Aktivitas login, pembuatan SOAP, dan ekspor PPTX akan muncul di sini." />
            @else
                <div class="divide-y divide-[#E2E8F0]">
                    @foreach($recentActivities as $log)
                        <div class="py-3 flex items-start justify-between gap-4 text-sm">
                            <div class="min-w-0">
                                <p class="font-medium text-[#1E293B]">{{ $log->description }}</p>
                                <p class="text-xs text-slate-500 mt-0.5">
                                    {{ $log->user?->name ?? 'Sistem' }} • <code class="text-[11px]">{{ $log->action }}</code>
                                </p>
                            </div>
                            <span class="text-xs text-slate-400 whitespace-nowrap">{{ $log->created_at->diffForHumans() }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (!window.Chart) return;

            new window.Chart(document.getElementById('soapDailyChart'), {
                type: 'line',
                data: {
                    labels: @json($dailyLabels),
                    datasets: [{
                        label: 'SOAP Dibuat',
                        data: @json($dailyTotals),
                        borderColor: '#2563EB',
                        backgroundColor: 'rgba(37, 99, 235, 0.1)',
                        fill: true,
                        tension: 0.35,
                        borderWidth: 2,
                        pointRadius: 3
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
                }
            });

            new window.Chart(document.getElementById('systemUsageChart'), {
                type: 'bar',
                data: {
                    labels: @json($monthlyLabels),
                    datasets: [
                        { label: 'SOAP Dibuat', data: @json($monthlySoaps), backgroundColor: '#2563EB', borderRadius: 6 },
                        { label: 'PPTX Diekspor', data: @json($monthlyPpts), backgroundColor: '#10B981', borderRadius: 6 }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
                }
            });
        });
    </script>
</x-layouts.app>
