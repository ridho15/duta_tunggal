# Anti-slop rules (during-build) for Duta Tunggal screens

Condensed from github.com/miqdadbadjuber/anti-slop (skills/antislop, skills/antislop-ui), applied in **during** mode for
dashboards and reports. Run the Delivery Gate (bottom) before calling a screen done.

## Design read for this app (declare before building a screen)
- Page kind: internal ERP screen (dashboard / report / form). Audience: owner, managers, staff of a distribution business (Indonesian UI).
- Visual language: existing app tokens: green brand `#15803d` (hover `#166534`, active `#14532d`), neutrals gray-50…900, white cards
  `rounded-2xl border border-gray-200`, red for errors, amber for warnings. No new palette.
- Dials: ENERGY 1, RHYTHM 2 (sections vary by content), MOTION 1 (no decorative motion).

## Hard gate (any violation = FAIL)
- **Real data only.** No number, delta, name or event without a real source. If data is missing show no number and say why
  ("Belum ada jurnal kas pada periode ini"). Never fall back to mock values. A delta needs a real, named comparison period.
- **States.** Every data block has empty (cause + one action), loading (if async: says what loads) and error (what failed + next step).
  First run, filtered-to-nothing and no-permission are different messages.
- **No dead controls.** Every button/link works or is removed. Actions are `<button>`, navigation is `<a href>`.
- **Copy:** no em dash in UI text (use comma, colon, period, parentheses). No buzzwords ("powerful", "seamless"), no emoji decoration.
  CTAs use specific verbs ("Setujui", "Buka SO"), not "Lihat lebih lanjut" / "Explore".
- **Mobile:** no horizontal page overflow (tables scroll inside their container), text stays in its box, tap targets ≥ 44px.
- **Contrast** WCAG AA (4.5:1 text, 3:1 large text and chart segments). No light grey text on grey.
- **Keyboard:** visible focus ring (`focus-visible:ring-2`), tab order = visual order, accessible names on icon buttons, `<label>` on fields.
- `cursor-pointer` on enabled controls, `cursor-not-allowed` on disabled ones.

## Quality locks
- **Dashboard shell tell:** "four equal stat cards + a chart + a table". Instead: name the screen's job and the decision the user makes,
  build hierarchy around it. Owner dashboard: what needs my decision now, is cash OK, are we making money. One focal point.
- **Stat blocks:** real numbers or none; not four identical cards; vary size by importance.
- **Charts:** write the question the chart answers as its title ("Penjualan & laba kotor per bulan, 12 bulan terakhir").
  If a sentence answers it better, write the sentence instead.
- **Tables:** columns chosen from the decision made in the table; deciding field early; numbers right-aligned, `tabular-nums`.
- No identical card grids, no bento by default, no gradients/glow/glass, shadow only for elevation, one accent at the key moment,
  2-3 core colors + 1 accent. Wide-tracked uppercase labels and monospace-for-looks are out.
- Spacing scale with levels (not one gap everywhere); whitespace separates groups.
- Every major decision (layout, color, chart) has a one-line reason.

## Delivery gate (write PASS/FAIL with evidence)
1. Real data everywhere, no fallback numbers (evidence: code path + test).
2. Empty/error states present and worded with cause + action.
3. Every control clicked/tested (route test or browser check), no console errors.
4. Mobile 390px: no horizontal page scroll (browser check).
5. No em dash, no buzzwords in new copy (grep).
6. Contrast and focus visible.

## Copy rules for every screen (Ko Handy / owner feedback, 1 Des 2026: "deskripsi terlalu panjang, terasa seperti AI")
Reference example: `resources/views/penjualan/coretax/index.blade.php` and `resources/views/dashboard/executive.blade.php`.
- **Title only.** No subtitle paragraph under the H1 that explains what the page does. H1 = `text-xl font-semibold text-gray-900` (no extrabold / tracking-tight).
- **No system explanations.** Delete sentences that describe how the software works or reassure ("sistem tidak mengarang...", "data akuntansi tidak berubah",
  "Daftar ini hanya memuat...", "Angka dihitung ulang tiap...", "nilai sama dengan invoice"). The user sees the result; they do not need the mechanism.
- **Helper text: max one short line (about 60 characters), only where the user would otherwise make a mistake.** Prefer a clear label or placeholder instead.
- **Empty state: one sentence, what is empty + one action** (about 90 characters max), e.g. "Belum ada SO pada periode ini. Coba ubah tanggal."
- **Errors keep cause + fix** (No Happy Path rule) but short: "NPWP cabang belum diisi. Isi di Master Cabang."
- **Short labels and buttons.** "Kode satuan ongkir" not "Kode satuan Coretax untuk ongkir"; "Simpan" not "Simpan kode ongkir" when the context is clear.
- **Placeholder = the example value only** ("UM.0030"), not "Contoh: ..." and not instructions.
- **No:** "Silakan ...", "Anda dapat ...", "Pastikan ...", question headings ("Untung atau rugi?"), meta labels ("Informasi", "Catatan penting") wrapping one line,
  uppercase wide-tracked labels, decorative icons/emoji, badges/pills for counts (write "(14)"), em dash.
- **Keep:** one-sentence warnings in confirm modals for irreversible actions; legally required tax/accounting notes (shortened); real data, states and links.
- Out of scope: PDF/print documents, exports, emails (these are documents, not screens).
