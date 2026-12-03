import Alpine from 'alpinejs';
import { createIcons, icons } from 'lucide';
import Chart from 'chart.js/auto';

window.Alpine = Alpine;
window.Chart = Chart;

window.refreshLucideIcons = () => {
    createIcons({ icons });
};

window.showToast = ({ type = 'info', title = '', message = '' }) => {
    window.dispatchEvent(new CustomEvent('app-toast', {
        detail: { type, title, message },
    }));
};

window.showLoading = (detail = {}) => {
    window.dispatchEvent(new CustomEvent('app-loading', { detail }));
};

window.hideLoading = () => {
    window.dispatchEvent(new CustomEvent('app-loading-stop'));
};

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;
    const trigger = submitter?.dataset.confirmMessage ? submitter : (form.dataset.confirmMessage ? form : null);

    if (trigger) {
        if (trigger.dataset.confirmed === 'true') {
            delete trigger.dataset.confirmed;
        } else {
            event.preventDefault();

            window.dispatchEvent(new CustomEvent('app-confirm', {
                detail: {
                    title: trigger.dataset.confirmTitle || 'Konfirmasi Tindakan',
                    message: trigger.dataset.confirmMessage,
                    confirmText: trigger.dataset.confirmButton || 'Ya, Lanjutkan',
                    cancelText: trigger.dataset.confirmCancel || 'Batal',
                    variant: trigger.dataset.confirmVariant || 'danger',
                    onConfirm: () => {
                        trigger.dataset.confirmed = 'true';
                        if (submitter && typeof form.requestSubmit === 'function') {
                            form.requestSubmit(submitter);
                        } else {
                            form.submit();
                        }
                    },
                },
            }));
            return;
        }
    }

    const loadingTrigger = submitter?.dataset.loadingTitle ? submitter : (form.dataset.loadingTitle ? form : null);
    if (loadingTrigger) {
        if (submitter) {
            submitter.classList.add('pointer-events-none', 'opacity-70');
        }
        window.showLoading({
            title: loadingTrigger.dataset.loadingTitle,
            message: loadingTrigger.dataset.loadingMessage || '',
            steps: loadingTrigger.dataset.loadingSteps || '',
        });
    }
});

window.refreshLucideIcons();
Alpine.start();

document.addEventListener('DOMContentLoaded', () => {
    window.refreshLucideIcons();
});
