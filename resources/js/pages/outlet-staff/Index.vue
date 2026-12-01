<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Staff = {
    id: number;
    name: string;
    role: string;
    outlet_id: number;
    outlet: string | null;
    active: boolean;
    pin_changed: string | null;
    last_input: string | null;
};

const props = defineProps<{
    outlets: { id: number; name: string }[];
    roles: { value: string; label: string }[];
    staff: Staff[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Staf', href: '/staf-outlet' }];
const page = usePage<SharedData>();
const pin = computed(() => page.props.flash?.pin);
const notice = computed(() => page.props.flash?.notice);
const roleLabel = (value: string) => props.roles.find((r) => r.value === value)?.label ?? value;

const outletFilter = ref<number | 'all'>('all');
const shown = computed(() => props.staff.filter((s) => outletFilter.value === 'all' || s.outlet_id === outletFilter.value));
const activeCount = computed(() => shown.value.filter((s) => s.active).length);

const form = useForm({ name: '', role: 'kitchen', outlet_id: props.outlets[0]?.id ?? null });
const add = () => form.post(route('outlet-staff.store'), { preserveScroll: true, onSuccess: () => form.reset('name') });

const editing = ref<number | null>(null);
const edit = useForm({ name: '', role: '', outlet_id: 0, active: true as boolean });
function startEdit(s: Staff) {
    editing.value = s.id;
    edit.clearErrors();
    edit.name = s.name;
    edit.role = s.role;
    edit.outlet_id = s.outlet_id;
    edit.active = s.active;
}
const save = (s: Staff) => edit.put(route('outlet-staff.update', s.id), { preserveScroll: true, onSuccess: () => (editing.value = null) });

function newPin(s: Staff) {
    if (confirm(`Buat PIN baru untuk ${s.name}? PIN lama langsung tidak berlaku dan ${s.name} keluar dari semua HP dan tablet.`)) {
        router.post(route('outlet-staff.pin', s.id), {}, { preserveScroll: true });
    }
}

function setActive(s: Staff, active: boolean) {
    if (active || confirm(`Nonaktifkan ${s.name}? ${s.name} tidak bisa masuk lagi. Catatan yang sudah dibuat tetap tersimpan.`)) {
        router.put(route('outlet-staff.update', s.id), { name: s.name, role: s.role, outlet_id: s.outlet_id, active }, { preserveScroll: true });
    }
}
</script>

<template>
    <Head title="Staf" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid max-w-3xl gap-6 p-4">
            <div>
                <h1 class="text-xl font-semibold">Staf outlet</h1>
                <p class="text-sm text-muted-foreground">
                    Staf masuk di HP atau tablet outlet dengan memilih nama lalu mengetik PIN 4 digit. PIN dibuat acak dan hanya ditampilkan sekali.
                </p>
            </div>

            <div v-if="pin" class="rounded-xl border-2 border-[#E04E1B] bg-[#E04E1B]/5 p-4" role="status">
                <p class="text-sm">
                    PIN untuk <b>{{ pin.staff }}</b> ({{ pin.outlet }}):
                </p>
                <p class="my-2 font-mono text-4xl font-bold tracking-[0.3em]">{{ pin.pin }}</p>
                <p class="text-xs text-muted-foreground">
                    Berikan langsung ke {{ pin.staff }}, jangan lewat grup chat. PIN ini tidak bisa dilihat lagi; bila lupa, buat PIN baru.
                </p>
            </div>
            <p v-else-if="notice" class="text-sm" role="status">{{ notice }}</p>

            <form class="grid gap-4 rounded-xl border p-4 sm:grid-cols-[1fr_auto_1fr_auto] sm:items-end" @submit.prevent="add">
                <div class="grid gap-2">
                    <Label for="name">Nama</Label>
                    <Input id="name" v-model="form.name" placeholder="Nama panggilan" maxlength="40" required />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="role">Peran</Label>
                    <select id="role" v-model="form.role" class="h-9 rounded-md border bg-transparent px-3 text-sm">
                        <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
                    </select>
                    <InputError :message="form.errors.role" />
                </div>
                <div class="grid gap-2">
                    <Label for="outlet">Outlet</Label>
                    <select id="outlet" v-model="form.outlet_id" class="h-9 rounded-md border bg-transparent px-3 text-sm">
                        <option v-for="o in outlets" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                    <InputError :message="form.errors.outlet_id" />
                </div>
                <Button type="submit" :disabled="form.processing">Tambah</Button>
            </form>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-muted-foreground">{{ activeCount }} staf aktif</p>
                <select v-model="outletFilter" aria-label="Saring per outlet" class="h-9 rounded-md border bg-transparent px-3 text-sm">
                    <option value="all">Semua outlet</option>
                    <option v-for="o in outlets" :key="o.id" :value="o.id">{{ o.name }}</option>
                </select>
            </div>

            <ul class="divide-y rounded-xl border">
                <li v-for="s in shown" :key="s.id" class="p-4" :class="{ 'bg-muted/40': !s.active }">
                    <form v-if="editing === s.id" class="grid gap-3 sm:grid-cols-[1fr_auto_1fr] sm:items-end" @submit.prevent="save(s)">
                        <div class="grid gap-2">
                            <Label :for="`name-${s.id}`">Nama</Label>
                            <Input :id="`name-${s.id}`" v-model="edit.name" maxlength="40" required />
                        </div>
                        <div class="grid gap-2">
                            <Label :for="`role-${s.id}`">Peran</Label>
                            <select :id="`role-${s.id}`" v-model="edit.role" class="h-9 rounded-md border bg-transparent px-3 text-sm">
                                <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
                            </select>
                        </div>
                        <div class="grid gap-2">
                            <Label :for="`outlet-${s.id}`">Outlet</Label>
                            <select :id="`outlet-${s.id}`" v-model="edit.outlet_id" class="h-9 rounded-md border bg-transparent px-3 text-sm">
                                <option v-for="o in outlets" :key="o.id" :value="o.id">{{ o.name }}</option>
                            </select>
                        </div>
                        <div class="sm:col-span-3">
                            <InputError :message="edit.errors.name ?? edit.errors.role ?? edit.errors.outlet_id" />
                            <p v-if="edit.outlet_id !== s.outlet_id" class="text-xs text-muted-foreground">
                                Pindah outlet: {{ s.name }} keluar dari perangkat outlet lama.
                            </p>
                        </div>
                        <div class="flex gap-2 sm:col-span-3">
                            <Button type="submit" size="sm" :disabled="edit.processing">Simpan</Button>
                            <Button type="button" variant="ghost" size="sm" @click="editing = null">Batal</Button>
                        </div>
                    </form>

                    <div v-else class="flex flex-wrap items-center gap-3">
                        <div class="min-w-0 flex-1 basis-full sm:basis-auto">
                            <p class="font-medium">
                                {{ s.name }}
                                <span v-if="!s.active" class="ml-1 rounded-full bg-muted px-2 py-0.5 text-xs font-normal text-muted-foreground"
                                    >Nonaktif</span
                                >
                            </p>
                            <p class="text-sm text-muted-foreground">
                                {{ roleLabel(s.role) }} · {{ s.outlet }}
                                <template v-if="s.last_input"> · terakhir mencatat {{ s.last_input }}</template>
                                <template v-if="s.pin_changed"> · PIN dibuat {{ s.pin_changed }}</template>
                            </p>
                        </div>
                        <template v-if="s.active">
                            <Button variant="outline" size="sm" @click="startEdit(s)">Ubah</Button>
                            <Button variant="outline" size="sm" @click="newPin(s)">PIN baru</Button>
                            <Button variant="ghost" size="sm" @click="setActive(s, false)">Nonaktifkan</Button>
                        </template>
                        <Button v-else variant="outline" size="sm" @click="setActive(s, true)">Aktifkan</Button>
                    </div>
                </li>
                <li v-if="!shown.length" class="p-4 text-sm text-muted-foreground">Belum ada staf.</li>
            </ul>
        </div>
    </AppLayout>
</template>
