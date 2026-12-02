<div
    x-data="{
        open: false,
        title: 'Sedang Memproses...',
        message: 'Mohon tunggu sebentar, sistem sedang bekerja.',
        steps: ['Membaca data SOAP', 'Menyusun narasi medis AI', 'Menyiapkan hasil review'],
        activeStep: 0,
        elapsed: 0,
        timer: null,
        start(detail) {
            this.stop();
            this.title = detail?.title || 'Sedang Menyusun Narasi AI...';
            this.message = detail?.message || 'AI sedang mengolah data klinis menjadi narasi Morning Report yang sistematis.';

            const rawSteps = detail?.steps;
            if (Array.isArray(rawSteps) && rawSteps.length > 0) {
                this.steps = rawSteps;
            } else if (typeof rawSteps === 'string' && rawSteps.trim() !== '') {
                this.steps = rawSteps.split('|').map(s => s.trim()).filter(Boolean);
            } else {
                this.steps = ['Membaca data SOAP', 'Menyusun narasi medis AI', 'Menyiapkan hasil review'];
            }

            this.activeStep = 0;
            this.elapsed = 0;
            this.open = true;

            this.timer = setInterval(() => {
                this.elapsed += 1;
                if (this.elapsed >= 6 && this.steps.length >= 3) {
                    this.activeStep = this.steps.length - 1;
                } else if (this.elapsed >= 2 && this.steps.length >= 2) {
                    this.activeStep = 1;
                }
            }, 1000);
        },
        stop() {
            this.open = false;
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
        }
    }"
    @app-loading.window="start($event.detail)"
    @app-loading-stop.window="stop()"
    @pageshow.window="if ($event.persisted) stop()"
    x-show="open"
    x-cloak
    x-transition:enter="transition ease-out duration-200"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-150"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    class="fixed inset-0 z-50 flex items-center justify-center saas-modal-backdrop p-4"
    role="status"
    aria-live="polite"
    aria-modal="true"
>
    <div x-show="open"
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="opacity-0 scale-95 translate-y-2"
         x-transition:enter-end="opacity-100 scale-100 translate-y-0"
         class="saas-modal-panel w-full max-w-md p-6 text-center space-y-5">
        <div class="w-14 h-14 mx-auto rounded-[14px] bg-blue-50 border border-blue-200 flex items-center justify-center">
            <svg class="w-7 h-7 text-[#2563EB] animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <circle class="opacity-20" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                <path class="opacity-95" fill="currentColor" d="M4 12a8 8 0 0 1 8-8V1C5.925 1 1 5.925 1 12h3z"></path>
            </svg>
        </div>

        <div class="space-y-1.5">
            <h3 class="text-base font-bold text-[#1E293B]" x-text="title"></h3>
            <p class="text-xs text-slate-500 leading-relaxed" x-text="message"></p>
        </div>

        <div class="w-full h-1.5 bg-slate-100 rounded-full overflow-hidden">
            <div class="saas-progress-bar"></div>
        </div>

        <div class="bg-[#F8FAFC] border border-[#E2E8F0] rounded-[12px] p-3.5 text-left space-y-2.5">
            <template x-for="(stepLabel, idx) in steps" :key="idx">
                <div class="flex items-center gap-2.5 text-xs">
                    <span class="w-5 h-5 rounded-full flex items-center justify-center shrink-0 border transition-colors"
                          :class="{
                              'bg-emerald-50 border-emerald-200 text-emerald-600': idx < activeStep,
                              'bg-blue-50 border-blue-200 text-[#2563EB]': idx === activeStep,
                              'bg-white border-slate-200 text-slate-400': idx > activeStep
                          }">
                        <svg x-show="idx < activeStep" class="w-3 h-3" viewBox="0 0 20 20" fill="currentColor">
                            <path fill-rule="evenodd" d="M16.704 5.29a1 1 0 0 1 .006 1.414l-7.25 7.3a1 1 0 0 1-1.42-.003l-3.75-3.75a1 1 0 1 1 1.414-1.414l3.04 3.04 6.543-6.587a1 1 0 0 1 1.417 0Z" clip-rule="evenodd" />
                        </svg>
                        <span x-show="idx === activeStep" class="w-2 h-2 rounded-full bg-[#2563EB] animate-pulse"></span>
                        <span x-show="idx > activeStep" class="w-1.5 h-1.5 rounded-full bg-slate-300"></span>
                    </span>
                    <span class="transition-colors"
                          :class="{
                              'text-emerald-700 font-medium': idx < activeStep,
                              'text-[#1E293B] font-semibold': idx === activeStep,
                              'text-slate-400': idx > activeStep
                          }"
                          x-text="stepLabel"></span>
                </div>
            </template>
        </div>

        <p class="text-[11px] text-slate-400">
            Mohon tunggu, jangan tutup atau muat ulang halaman • <span class="font-semibold text-slate-600" x-text="elapsed"></span> detik
        </p>
    </div>
</div>
