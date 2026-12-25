// Minimal Tailwind configuration to ensure content paths include Blade and Livewire
// Project uses ESM (see package.json "type": "module") so export default is used.
import animate from 'tailwindcss-animate';
import plugin from 'tailwindcss/plugin';

export default {
    darkMode: 'class',
    content: [
        './resources/views/**/*.blade.php',
        './resources/js/**/*.{js,vue,ts,jsx,tsx}',
        './resources/css/**/*.css',
        './app/Http/Livewire/**/*.php',
        './app/Livewire/**/*.php',
    ],
    safelist: [
        {
            pattern: /^(bg|text|border|from|to|via)-primary-(50|100|200|300|400|500|600|700|800|900|950)$/,
        },
        {
            pattern: /^(bg|text|border|from|to|via)-primary-(50|100|200|300|400|500|600|700|800|900|950)\/(0|5|10|20|25|30|40|50|60|70|75|80|90|95|100)$/,
        },
    ],
    theme: {
        extend: {
            // Nama skala Tailwind v4 yang sudah dipakai di banyak view Blade; proyek ini memakai Tailwind v3,
            // jadi didefinisikan di sini (nilainya sama dengan default v4) agar kelasnya benar-benar terbentuk.
            boxShadow: {
                '2xs': '0 1px rgb(0 0 0 / 0.05)',
                xs: '0 1px 2px 0 rgb(0 0 0 / 0.05)',
            },
            backdropBlur: {
                xs: '4px',
            },
            spacing: {
                '0.2': '0.05rem',
                '4.5': '1.125rem',
            },
            borderWidth: {
                3: '3px',
            },
            fontFamily: {
                sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', '-apple-system', 'BlinkMacSystemFont', '"Segoe UI"', 'Roboto', 'sans-serif'],
                // Angka & kode memakai huruf aplikasi (angka berlebar sama lewat tabular-nums di app.css), bukan monospace:
                // monospace ~25% lebih lebar sehingga nominal & nomor dokumen patah baris / keluar kartu di iPad.
                mono: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', '-apple-system', 'BlinkMacSystemFont', '"Segoe UI"', 'Roboto', 'sans-serif'],
            },
            colors: {
                surface: '#f6f7f8',
                brand: {
                    50: '#f8fafc',
                    100: '#f1f5f9',
                    200: '#e2e8f0',
                    300: '#cbd5e1',
                    400: '#94a3b8',
                    500: '#64748b',
                    600: '#475569',
                    700: '#334155',
                    800: '#1e293b',
                    900: '#0f172a',
                    950: '#020617',
                },
                primary: {
                    50: '#f8fafc',
                    100: '#f1f5f9',
                    200: '#e2e8f0',
                    300: '#cbd5e1',
                    400: '#94a3b8',
                    500: '#64748b',
                    600: '#475569',
                    700: '#334155',
                    800: '#1e293b',
                    900: '#0f172a',
                    950: '#020617',
                },
            },
        },
    },
    plugins: [
        // animate-in / fade-in / zoom-in / slide-in-from-* (dipakai modal & panel; mengikuti konvensi shadcn/ui)
        animate,
        // Sembunyikan scrollbar pada bilah tab/filter yang bisa di-scroll horizontal (tetap bisa di-scroll)
        plugin(function ({ addUtilities }) {
            addUtilities({
                '.scrollbar-none, .no-scrollbar, .scrollbar-hide': {
                    '-ms-overflow-style': 'none',
                    'scrollbar-width': 'none',
                },
                '.scrollbar-none::-webkit-scrollbar, .no-scrollbar::-webkit-scrollbar, .scrollbar-hide::-webkit-scrollbar': {
                    display: 'none',
                },
            });
        }),
    ],
};
