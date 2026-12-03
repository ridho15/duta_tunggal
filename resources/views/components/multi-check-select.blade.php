@props([
    'name',                 // nama field array, mis. extra_cabang_ids (dikirim sebagai name[])
    'label' => null,
    'options' => [],        // [['id' => 1, 'label' => '(KODE) Nama'], ...]
    'values' => [],
    'hint' => null,
    'placeholder' => 'Ketik untuk mencari...',
])

@php
    $selected = collect(old($name, $values))->map(fn ($v) => (string) $v)->values()->all();
    $items = collect($options)->map(fn ($o) => ['id' => (string) $o['id'], 'label' => (string) $o['label']])->values();
    $fieldId = 'mcs_' . $name;
@endphp

<div x-data="{ q: '', selected: @js($selected), items: @js($items),
        get shown() { const s = this.q.toLowerCase(); return s ? this.items.filter(i => i.label.toLowerCase().includes(s)) : this.items; },
        labelOf(id) { return (this.items.find(i => i.id === id) || {}).label || id; },
        toggle(id) { this.selected.includes(id) ? this.selected = this.selected.filter(x => x !== id) : this.selected.push(id); } }">
    @if ($label)
        <label for="{{ $fieldId }}" class="block text-xs font-semibold text-gray-700 mb-1">{{ $label }}</label>
    @endif

    {{-- Nilai terkirim walau Alpine belum jalan: checkbox di bawah adalah input sebenarnya. --}}
    <div class="rounded-xl border border-gray-200 bg-white">
        <div class="flex flex-wrap gap-1.5 p-2 border-b border-gray-100 min-h-10" x-show="selected.length" x-cloak>
            <template x-for="id in selected" :key="id">
                <button type="button" @click="toggle(id)"
                    class="inline-flex items-center gap-1 rounded-lg bg-green-50 border border-green-200 px-2 py-1 text-xs font-medium text-green-800 hover:bg-green-100 cursor-pointer"
                    :aria-label="'Hapus ' + labelOf(id)">
                    <span x-text="labelOf(id)"></span><span aria-hidden="true">&times;</span>
                </button>
            </template>
        </div>
        <div class="p-2">
            <input id="{{ $fieldId }}" type="search" x-model="q" placeholder="{{ $placeholder }}"
                class="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-1 focus:ring-[#15803d] focus:outline-none">
        </div>
        <ul class="max-h-48 overflow-y-auto px-2 pb-2 space-y-0.5" role="listbox" aria-multiselectable="true">
            @foreach ($items as $item)
                <li x-show="shown.some(i => i.id === @js($item['id']))">
                    <label class="flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-gray-800 hover:bg-gray-50 cursor-pointer">
                        <input type="checkbox" name="{{ $name }}[]" value="{{ $item['id'] }}"
                            class="rounded text-[#15803d] focus:ring-[#15803d]"
                            x-model="selected" @checked(in_array($item['id'], $selected, true))>
                        <span>{{ $item['label'] }}</span>
                    </label>
                </li>
            @endforeach
            <li x-show="shown.length === 0" x-cloak class="px-2 py-2 text-xs text-gray-500">Tidak ada yang cocok dengan pencarian.</li>
        </ul>
    </div>
    @if ($hint)
        <p class="text-xs text-gray-500 mt-1">{{ $hint }}</p>
    @endif
    @error($name)
        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
    @enderror
    @error($name . '.*')
        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
    @enderror
</div>
