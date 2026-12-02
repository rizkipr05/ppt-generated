<div
    x-data="{
        flashOpen: @js((bool) session('success')),
        toasts: [],
        init() {
            if (this.flashOpen) {
                setTimeout(() => { this.flashOpen = false; }, 5000);
            }
        },
        add(detail) {
            const id = Date.now() + Math.random();
            const toast = {
                id,
                type: detail?.type || 'info',
                title: detail?.title || (detail?.type === 'success' ? 'Berhasil' : (detail?.type === 'error' ? 'Terjadi Kesalahan' : (detail?.type === 'warning' ? 'Perhatian' : 'Informasi'))),
                message: detail?.message || '',
            };
            this.toasts.push(toast);
            this.$nextTick(() => window.refreshLucideIcons?.());
            setTimeout(() => this.dismiss(id), 5000);
        },
        dismiss(id) {
            this.toasts = this.toasts.filter(t => t.id !== id);
        }
    }"
    @app-toast.window="add($event.detail)"
    class="fixed top-20 right-4 sm:right-6 z-50 w-[calc(100vw-2rem)] max-w-sm space-y-2.5 pointer-events-none"
>
    @if(session('success'))
        <div x-show="flashOpen"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="opacity-0 translate-y-2 scale-95"
             x-transition:enter-end="opacity-100 translate-y-0 scale-100"
             x-transition:leave="transition ease-in duration-150"
             x-transition:leave-start="opacity-100 translate-y-0 scale-100"
             x-transition:leave-end="opacity-0 translate-y-1 scale-95"
             class="pointer-events-auto bg-white border border-emerald-200 rounded-[12px] shadow-lg p-3.5 flex items-start gap-3">
            <span class="w-8 h-8 rounded-[10px] bg-emerald-50 border border-emerald-200 text-emerald-600 flex items-center justify-center shrink-0">
                <i data-lucide="check-circle-2" class="w-4 h-4"></i>
            </span>
            <div class="flex-1 min-w-0">
                <p class="text-xs font-bold text-[#1E293B]">Berhasil</p>
                <p class="text-xs text-slate-600 mt-0.5 leading-relaxed break-words [overflow-wrap:anywhere]">{{ session('success') }}</p>
            </div>
            <button type="button" @click="flashOpen = false"
                    class="p-1 rounded-[8px] text-slate-400 hover:text-slate-600 hover:bg-slate-100 shrink-0 cursor-pointer transition-colors"
                    aria-label="Tutup notifikasi">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>
    @endif

    <template x-for="toast in toasts" :key="toast.id">
        <div x-show="true"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="opacity-0 translate-y-2 scale-95"
             x-transition:enter-end="opacity-100 translate-y-0 scale-100"
             class="pointer-events-auto bg-white rounded-[12px] shadow-lg p-3.5 flex items-start gap-3 border"
             :class="{
                 'border-emerald-200': toast.type === 'success',
                 'border-rose-200': toast.type === 'error',
                 'border-amber-200': toast.type === 'warning',
                 'border-[#E2E8F0]': !['success', 'error', 'warning'].includes(toast.type)
             }">
            <span class="w-8 h-8 rounded-[10px] border flex items-center justify-center shrink-0"
                  :class="{
                      'bg-emerald-50 border-emerald-200 text-emerald-600': toast.type === 'success',
                      'bg-rose-50 border-rose-200 text-rose-600': toast.type === 'error',
                      'bg-amber-50 border-amber-200 text-amber-600': toast.type === 'warning',
                      'bg-blue-50 border-blue-200 text-[#2563EB]': !['success', 'error', 'warning'].includes(toast.type)
                  }">
                <i x-show="toast.type === 'success'" data-lucide="check-circle-2" class="w-4 h-4"></i>
                <i x-show="toast.type === 'error'" data-lucide="alert-circle" class="w-4 h-4"></i>
                <i x-show="toast.type === 'warning'" data-lucide="alert-triangle" class="w-4 h-4"></i>
                <i x-show="!['success', 'error', 'warning'].includes(toast.type)" data-lucide="info" class="w-4 h-4"></i>
            </span>
            <div class="flex-1 min-w-0">
                <p class="text-xs font-bold text-[#1E293B]" x-text="toast.title"></p>
                <p class="text-xs text-slate-600 mt-0.5 leading-relaxed break-words [overflow-wrap:anywhere]" x-text="toast.message"></p>
            </div>
            <button type="button" @click="dismiss(toast.id)"
                    class="p-1 rounded-[8px] text-slate-400 hover:text-slate-600 hover:bg-slate-100 shrink-0 cursor-pointer transition-colors"
                    aria-label="Tutup notifikasi">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>
    </template>
</div>
