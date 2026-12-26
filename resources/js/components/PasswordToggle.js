const EYE_OPEN = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>`;
const EYE_OFF = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c6.5 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3.5 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>`;

function enhancePasswordInputs(root = document) {
    root.querySelectorAll('input[type="password"]').forEach((input) => {
        if (input.dataset.pwToggleInit === '1') return;
        if (input.closest('[data-flux-input]') || input.dataset.passwordToggle === 'off') return;

        input.dataset.pwToggleInit = '1';
        input.classList.add('pr-10');

        const wrapper = document.createElement('div');
        wrapper.className = 'relative w-full';
        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.dataset.pwToggle = '1';
        btn.setAttribute('aria-label', 'Tampilkan password');
        btn.setAttribute('aria-pressed', 'false');
        btn.title = 'Tampilkan password';
        btn.className = 'absolute inset-y-0 right-0 flex items-center justify-center w-10 text-gray-400 hover:text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 rounded-r-xl transition cursor-pointer';
        btn.innerHTML = EYE_OPEN;

        btn.addEventListener('click', () => {
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            const label = show ? 'Sembunyikan password' : 'Tampilkan password';
            btn.setAttribute('aria-label', label);
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.title = label;
            btn.innerHTML = show ? EYE_OFF : EYE_OPEN;
            input.focus();
        });

        wrapper.appendChild(btn);
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => enhancePasswordInputs());
} else {
    enhancePasswordInputs();
}
document.addEventListener('livewire:navigated', () => enhancePasswordInputs());
