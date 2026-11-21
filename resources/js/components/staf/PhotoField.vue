<script setup lang="ts">
import { shrinkPhoto } from '@/lib/photo';
import { onBeforeUnmount, ref, watch } from 'vue';

/**
 * Camera photo for a staff form (delivery note, waste). The photo is shrunk on the device before upload,
 * so it stays a few hundred KB on the outlet's mobile data; the server checks the file again.
 */
const props = defineProps<{
    id: string;
    /** Shown before a photo is taken, e.g. "Foto surat jalan / nota (wajib)". */
    label: string;
    /** Shown once a photo is attached, e.g. "Foto surat jalan terlampir". */
    doneLabel: string;
    maxKb: number;
    error?: string;
}>();

const photo = defineModel<File | null>({ required: true });
const preview = ref<string | null>(null);
const preparing = ref(false);
const photoError = ref<string | null>(null);

function setPreview(file: File | null) {
    if (preview.value) URL.revokeObjectURL(preview.value);
    preview.value = file ? URL.createObjectURL(file) : null;
}

async function choose(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;

    preparing.value = true;
    photoError.value = null;
    const small = await shrinkPhoto(file);
    preparing.value = false;

    if (small.size > props.maxKb * 1024) {
        photoError.value = 'Foto terlalu besar. Coba foto ulang.';
        return;
    }
    setPreview(small);
    photo.value = small;
}

// The form clears the photo after a save; drop the old preview with it.
watch(photo, (file) => {
    if (!file) setPreview(null);
});

onBeforeUnmount(() => setPreview(null));
</script>

<template>
    <label class="photo" :class="{ done: photo }" :for="id">
        <input :id="id" type="file" accept="image/*" capture="environment" @change="choose" />
        <img v-if="preview" :src="preview" :alt="doneLabel" />
        <span>{{ preparing ? 'Menyiapkan foto…' : photo ? `${doneLabel} ✓ (ketuk untuk ganti)` : label }}</span>
    </label>
    <span v-if="photoError || error" class="err">{{ photoError ?? error }}</span>
</template>

<style scoped>
.photo {
    display: grid;
    justify-items: center;
    gap: 8px;
    border: 2px dashed var(--line);
    border-radius: 14px;
    padding: 18px 12px;
    text-align: center;
    font-weight: 700;
    color: var(--muted);
    background: var(--surface);
    cursor: pointer;
}
.photo.done {
    border-style: solid;
    border-color: var(--ok);
    color: var(--ok);
}
.photo input {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
}
.photo img {
    max-height: 160px;
    border-radius: 8px;
}
</style>
