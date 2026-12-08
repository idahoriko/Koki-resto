<script setup lang="ts">
// The "Pilihan" part of a dish form, for back office (Menu) and the outlet manager (Kelola menu): groups from the shared
// list put on the dish, the values it offers, and each value's extra price as the menu shows it.
import { attach, copy, detach, ordered, setExtra, toggle, type LibraryGroup, type LibraryValue, type PickedGroup } from '@/lib/dishOptions';
import { computed } from 'vue';

const props = defineProps<{
    library: LibraryGroup[];
    variant: 'office' | 'staff';
    idPrefix: string;
    maxPrice: number;
    hint: string;
    copyFrom?: { id: number; name: string; option_groups: PickedGroup[] }[];
    disabled?: boolean;
    error?: string;
}>();
const model = defineModel<PickedGroup[]>({ required: true });

// The staff screens bring their own look (StaffLayout); back office uses Tailwind.
const c = computed(() =>
    props.variant === 'staff'
        ? { label: 'flabel', hint: 'hint', err: 'err', button: 'chip', select: 'input', input: 'input extra-input', group: 'group staff' }
        : {
              label: 'text-sm font-medium',
              hint: 'text-xs text-muted-foreground',
              err: 'text-sm text-destructive',
              button: 'rounded-md border px-3 py-1 text-sm hover:bg-muted disabled:opacity-50',
              select: 'h-9 rounded-md border border-input bg-background px-2 text-sm',
              input: 'extra-input h-8 rounded-md border border-input bg-background px-2 text-sm',
              group: 'group rounded-md border p-3',
          },
);

const groups = computed(() => new Map(props.library.map((g) => [g.id, g])));
const attached = computed(() =>
    ordered(model.value, props.library).map((pick) => ({ pick, group: groups.value.get(pick.group_id) as LibraryGroup })),
);
const free = computed(() => props.library.filter((g) => !model.value.some((p) => p.group_id === g.id)));
const picked = (pick: PickedGroup, value: LibraryValue) => pick.values.find((v) => v.value_id === value.id);
const kind = (g: LibraryGroup) => (g.multi ? 'boleh beberapa' : 'pilih satu');

const onAdd = (e: Event) => {
    const select = e.target as HTMLSelectElement;
    const group = groups.value.get(Number(select.value));
    if (group) model.value = attach(model.value, group);
    select.value = '';
};
const onCopy = (e: Event) => {
    const select = e.target as HTMLSelectElement;
    const source = props.copyFrom?.find((i) => i.id === Number(select.value));
    if (source) model.value = copy(source.option_groups);
    select.value = '';
};
const onExtra = (groupId: number, valueId: number, e: Event) =>
    (model.value = setExtra(model.value, groupId, valueId, Number((e.target as HTMLInputElement).value)));
</script>

<template>
    <div class="dish-options">
        <p :class="c.label">Pilihan untuk tamu</p>
        <p v-if="!attached.length" :class="c.hint">Belum ada pilihan. Tamu langsung memesan menu ini.</p>

        <div v-for="a in attached" :key="a.group.id" :class="c.group">
            <div class="head">
                <span
                    ><b>{{ a.group.name }}</b> <span :class="c.hint">· {{ kind(a.group) }}</span></span
                >
                <button type="button" :class="c.button" :disabled="disabled" @click="model = detach(model, a.group.id)">Lepas</button>
            </div>
            <ul class="values">
                <li v-for="v in a.group.values" :key="v.id">
                    <label class="check">
                        <input
                            type="checkbox"
                            :checked="!!picked(a.pick, v)"
                            :disabled="disabled"
                            @change="model = toggle(model, a.group.id, v.id)"
                        />
                        <span>{{ v.name }}</span>
                    </label>
                    <label v-if="picked(a.pick, v)" class="extra">
                        <span :class="c.hint">+Rp</span>
                        <input
                            :id="`${idPrefix}-x-${v.id}`"
                            type="number"
                            min="0"
                            :max="maxPrice"
                            step="1000"
                            inputmode="numeric"
                            :class="c.input"
                            :value="picked(a.pick, v)?.extra"
                            :disabled="disabled"
                            :aria-label="`Harga tambahan ${v.name}`"
                            @input="onExtra(a.group.id, v.id, $event)"
                        />
                    </label>
                </li>
            </ul>
            <p v-if="!a.pick.values.length" :class="c.err">Centang minimal satu, atau lepas {{ a.group.name }}.</p>
        </div>

        <div class="adders">
            <select v-if="free.length" :id="`${idPrefix}-add`" :class="c.select" :disabled="disabled" aria-label="Tambah pilihan" @change="onAdd">
                <option value="">+ Tambah pilihan…</option>
                <option v-for="g in free" :key="g.id" :value="g.id">{{ g.name }} ({{ kind(g) }})</option>
            </select>
            <select
                v-if="copyFrom?.length"
                :id="`${idPrefix}-copy`"
                :class="c.select"
                :disabled="disabled"
                aria-label="Salin pilihan dari menu lain"
                @change="onCopy"
            >
                <option value="">Salin pilihan dari menu…</option>
                <option v-for="i in copyFrom" :key="i.id" :value="i.id">{{ i.name }}</option>
            </select>
        </div>
        <p :class="c.hint">{{ hint }}</p>
        <p v-if="error" :class="c.err">{{ error }}</p>
    </div>
</template>

<style scoped>
.dish-options {
    display: grid;
    gap: 8px;
}
.head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.values {
    display: grid;
    gap: 4px;
    margin-top: 6px;
}
.values li {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    min-height: 36px;
}
.check {
    display: flex;
    align-items: center;
    gap: 8px;
}
.check input {
    width: 18px;
    height: 18px;
}
.extra {
    display: flex;
    align-items: center;
    gap: 6px;
}
.extra .extra-input {
    width: 7.5rem;
}
.group.staff {
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 10px 12px;
}
.group.staff .extra-input {
    padding: 8px 10px;
}
.adders {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.adders select {
    width: auto;
    min-width: 12rem;
}
</style>
