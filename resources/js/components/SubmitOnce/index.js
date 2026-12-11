// Form POST hanya terkirim sekali per halaman (11 Des 2026: SO-00305/00306 terbentuk dua kali karena ketukan ganda di HP
// dengan sinyal lambat). Kiriman yang dibatalkan handler lain (validasi, fetch/AJAX) tidak mengunci form.
// Pengecualian per form: atribut data-allow-resubmit.
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || event.defaultPrevented) return;
    if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post' || form.hasAttribute('data-allow-resubmit')) return;

    if (form.dataset.submitted === '1') {
        event.preventDefault();
        return;
    }
    form.dataset.submitted = '1';
    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((b) => {
        b.setAttribute('aria-disabled', 'true');
        b.classList.add('opacity-60', 'cursor-wait');
    });
});

// Kembali lewat tombol Back (cache browser): form bisa dikirim lagi.
window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    document.querySelectorAll('form[data-submitted="1"]').forEach((form) => {
        delete form.dataset.submitted;
        form.querySelectorAll('[aria-disabled="true"]').forEach((b) => {
            b.removeAttribute('aria-disabled');
            b.classList.remove('opacity-60', 'cursor-wait');
        });
    });
});
