<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

type Staff = { id: number; name: string; role: string | null };

const props = defineProps<{
    device: { name: string; kind: 'phone' | 'tablet' | 'station' | 'kitchen' | 'bar' | 'barista' | 'pastry' | 'cashier' | 'pass' | 'printer'; outlet: string };
    staff: Staff[];
}>();

const ROLE: Record<string, string> = { kitchen: 'Dapur', warehouse: 'Gudang', bar: 'Bar', service: 'Pelayan', lead: 'Kepala outlet' };
const PIN_LENGTH = 4;

const WHO: Record<string, string> = {
    phone: 'Siapa yang memakai HP ini?',
    tablet: 'Siapa yang memakai tablet ini?',
    station: 'Siapa yang jaga service station?',
    kitchen: 'Siapa yang jaga layar dapur?',
    bar: 'Siapa yang jaga layar bar?',
};
const form = useForm({ staff_member_id: null as number | null, pin: '' });
const chosen = computed(() => props.staff.find((s) => s.id === form.staff_member_id));

const initials = (name: string) =>
    name
        .split(/\s+/)
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();

function choose(s: Staff) {
    form.staff_member_id = s.id;
    form.pin = '';
    form.clearErrors();
}

function press(d: string) {
    if (form.processing) return;
    if (d === 'del') {
        form.pin = form.pin.slice(0, -1);
        return;
    }
    if (form.pin.length >= PIN_LENGTH) return;
    form.pin += d;
    if (form.pin.length === PIN_LENGTH) {
        form.post(route('staf.login.store'), { onError: () => (form.pin = '') });
    }
}
</script>

<template>
    <StaffLayout :title="device.outlet" :outlet="device.name">
        <Head title="Masuk" />

        <section class="card">
            <p class="flabel">
                {{ WHO[device.kind] }}
            </p>
            <div class="people">
                <button v-for="s in staff" :key="s.id" type="button" class="person" :aria-pressed="s.id === form.staff_member_id" @click="choose(s)">
                    <i class="av">{{ initials(s.name) }}</i>
                    <span>
                        {{ s.name }}<small>{{ ROLE[s.role ?? ''] ?? s.role }}</small>
                    </span>
                </button>
            </div>
            <p v-if="!staff.length" class="hint">Belum ada staf aktif di outlet ini. Hubungi back office.</p>
            <p v-if="form.errors.staff_member_id" class="err">{{ form.errors.staff_member_id }}</p>
        </section>

        <section v-if="chosen" class="card pinbox">
            <p class="flabel">PIN {{ chosen.name }}</p>
            <div class="dots" :aria-label="`PIN ${form.pin.length} dari ${PIN_LENGTH} digit`">
                <i v-for="i in PIN_LENGTH" :key="i" :class="{ f: i <= form.pin.length }" />
            </div>
            <p v-if="form.errors.pin" class="err center">{{ form.errors.pin }}</p>
            <div class="keys">
                <button v-for="d in ['1', '2', '3', '4', '5', '6', '7', '8', '9']" :key="d" type="button" @click="press(d)">{{ d }}</button>
                <span />
                <button type="button" @click="press('0')">0</button>
                <button type="button" aria-label="Hapus" @click="press('del')">⌫</button>
            </div>
        </section>
        <p v-else class="hint">Ketuk nama Anda, lalu masukkan PIN 4 digit.</p>
    </StaffLayout>
</template>

<style scoped>
.people {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 8px;
    margin-top: 10px;
}
.person {
    display: flex;
    gap: 10px;
    align-items: center;
    padding: 10px;
    border-radius: 12px;
    border: 1px solid var(--line);
    text-align: left;
}
.person[aria-pressed='true'] {
    border-color: var(--api);
    background: var(--api-soft);
}
.person small {
    display: block;
    font-size: 12px;
    color: var(--muted);
}
.av {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: var(--api);
    color: #fff;
    display: grid;
    place-items: center;
    font-weight: 800;
    font-style: normal;
    flex: none;
}
.pinbox {
    display: grid;
    gap: 12px;
    justify-items: center;
}
.dots {
    display: flex;
    gap: 12px;
}
.dots i {
    width: 14px;
    height: 14px;
    border-radius: 50%;
    background: var(--line);
}
.dots i.f {
    background: var(--bara);
}
.keys {
    display: grid;
    grid-template-columns: repeat(3, 72px);
    gap: 10px;
}
.keys button {
    height: 60px;
    border-radius: 14px;
    background: var(--bg);
    font-size: 22px;
    font-weight: 700;
    font-family: ui-monospace, Menlo, monospace;
}
.keys button:active {
    background: var(--line);
}
.center {
    text-align: center;
}
</style>
