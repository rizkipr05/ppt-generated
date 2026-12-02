<div
    x-data="{
        open: false,
        title: 'Konfirmasi Tindakan',
        message: '',
        confirmText: 'Ya, Lanjutkan',
        cancelText: 'Batal',
        variant: 'primary',
        onConfirm: null,
        openModal(detail) {
            this.title = detail?.title || 'Konfirmasi Tindakan';
            this.message = detail?.message || 'Apakah Anda yakin ingin melanjutkan tindakan ini?';
            this.confirmText = detail?.confirmText || 'Ya, Lanjutkan';
            this.cancelText = detail?.cancelText || 'Batal';
            this.variant = detail?.variant || 'primary';
            this.onConfirm = typeof detail?.onConfirm === 'function' ? detail.onConfirm : null;
            this.open = true;
            this.$nextTick(() => {
                window.refreshLucideIcons?.();
                this.$refs.cancelBtn?.focus();
            });
        },
        close() {
            this.open = false;
            this.onConfirm = null;
        },
        confirm() {
            const cb = this.onConfirm;
            this.open = false;
            this.onConfirm = null;
            if (cb) cb();
        }
    }"
    @app-confirm.window="openModal($event.detail)"
    @keydown.escape.window="if (open) close()"
    x-show="open"
    x-cloak
    x-transition:enter="transition ease-out duration-200"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    x-transition:leave="transition ease-in duration-150"
    x-transition:leave-start="opacity-100"
    x-transition:leave-end="opacity-0"
    class="fixed inset-0 z-50 flex items-center justify-center saas-modal-backdrop p-4"
    role="dialog"
    aria-modal="true"
>
    <div x-show="open"
         @click.away="close()"
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="opacity-0 scale-95 translate-y-2"
         x-transition:enter-end="opacity-100 scale-100 translate-y-0"
         x-transition:leave="transition ease-in duration-150"
         x-transition:leave-start="opacity-100 scale-100 translate-y-0"
         x-transition:leave-end="opacity-0 scale-95 translate-y-2"
         class="saas-modal-panel w-full max-w-md overflow-hidden">
        <div class="p-6 flex items-start gap-4">
            <span class="w-11 h-11 rounded-[12px] border flex items-center justify-center shrink-0"
                  :class="{
                      'bg-rose-50 border-rose-200 text-rose-600': variant === 'danger',
                      'bg-amber-50 border-amber-200 text-amber-600': variant === 'warning',
                      'bg-blue-50 border-blue-200 text-[#2563EB]': !['danger', 'warning'].includes(variant)
                  }">
                <i x-show="variant === 'danger'" data-lucide="trash-2" class="w-5 h-5"></i>
                <i x-show="variant === 'warning'" data-lucide="alert-triangle" class="w-5 h-5"></i>
                <i x-show="!['danger', 'warning'].includes(variant)" data-lucide="help-circle" class="w-5 h-5"></i>
            </span>

            <div class="flex-1 min-w-0">
                <div class="flex items-start justify-between gap-2">
                    <h3 class="text-base font-bold text-[#1E293B] leading-snug" x-text="title"></h3>
                    <button type="button" @click="close()"
                            class="p-1 rounded-[8px] text-slate-400 hover:text-slate-600 hover:bg-slate-100 cursor-pointer transition-colors"
                            aria-label="Tutup dialog">
                        <i data-lucide="x" class="w-4 h-4"></i>
                    </button>
                </div>
                <p class="text-sm text-slate-600 mt-1.5 leading-relaxed break-words [overflow-wrap:anywhere]" x-text="message"></p>
            </div>
        </div>

        <div class="bg-[#F8FAFC] border-t border-[#E2E8F0] px-6 py-3.5 rounded-b-[16px] flex items-center justify-end gap-2.5">
            <button type="button" x-ref="cancelBtn" @click="close()" class="btn-secondary text-xs sm:text-sm" x-text="cancelText"></button>
            <button type="button" @click="confirm()"
                    :class="variant === 'danger' ? 'btn-danger text-xs sm:text-sm' : 'btn-primary text-xs sm:text-sm'"
                    x-text="confirmText"></button>
        </div>
    </div>
</div>
