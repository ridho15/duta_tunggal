// Kotak cari di filter daftar (name="search" / "q" dalam form GET).
// Browser laptop tidak mengirim form lewat Enter bila form punya lebih dari satu kolom isian tanpa tombol submit,
// dan ikon kaca pembesar hanya hiasan. Di sini Enter dan klik ikon sama-sama menjalankan pencarian.
const SELECTOR = 'form input[name="search"], form input[name="q"]';

const isGetForm = (form) => form && (form.getAttribute('method') || 'get').toLowerCase() === 'get';

const submit = (form) => (form.requestSubmit ? form.requestSubmit() : form.submit());

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' || event.isComposing) return;
    const input = event.target.closest?.(SELECTOR);
    if (!input || !isGetForm(input.form)) return;
    event.preventDefault();
    submit(input.form);
});

const wireIcon = (input) => {
    if (!isGetForm(input.form) || input.dataset.searchWired) return;
    const holder = input.parentElement;
    const svg = holder?.querySelector(':scope > svg, :scope > span > svg, :scope > div.pointer-events-none > svg');
    if (!svg) return;
    const target = svg.parentElement === holder ? svg : svg.parentElement;
    input.dataset.searchWired = '1';
    target.classList.remove('pointer-events-none');
    target.classList.add('cursor-pointer');
    target.setAttribute('role', 'button');
    target.setAttribute('aria-label', 'Cari');
    target.setAttribute('title', 'Cari');
    target.addEventListener('click', (event) => {
        event.preventDefault();
        submit(input.form);
    });
};

const wireAll = () => document.querySelectorAll(SELECTOR).forEach(wireIcon);

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', wireAll);
} else {
    wireAll();
}
