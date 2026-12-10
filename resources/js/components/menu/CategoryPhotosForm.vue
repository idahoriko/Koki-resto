<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { shrinkPhoto } from '@/lib/photo';
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, reactive, ref } from 'vue';

/**
 * A category's photos on the guest menu, laid out like the printed e-menu: a large photo of one dish with its name
 * on a ribbon, a story box, and a small captioned photo. Photos are shrunk in the browser before upload.
 */
export type CategoryPhotos = {
    photo: string | null;
    side_photo: string | null;
    photo_title: string | null;
    photo_subtitle: string | null;
    story_title: string | null;
    story_text: string | null;
    side_caption: string | null;
};

const props = defineProps<{ categoryId: number; categoryName: string; photos: CategoryPhotos; dishes: string[] }>();
const emit = defineEmits<{ close: [] }>();

const form = reactive({
    photo_title: props.photos.photo_title ?? '',
    photo_subtitle: props.photos.photo_subtitle ?? '',
    story_title: props.photos.story_title ?? '',
    story_text: props.photos.story_text ?? '',
    side_caption: props.photos.side_caption ?? '',
});
const files = reactive<{ photo: File | null; side_photo: File | null }>({ photo: null, side_photo: null });
const previews = reactive<{ photo: string | null; side_photo: string | null }>({ photo: props.photos.photo, side_photo: props.photos.side_photo });
const remove = reactive({ photo: false, side_photo: false });
const busy = ref(false);
const preparing = ref(false);
const errors = ref<Record<string, string>>({});
const listId = `hidangan-${props.categoryId}`;

const MAX: Record<'photo' | 'side_photo', number> = { photo: 1600, side_photo: 1000 };
const blobs: string[] = [];

async function choose(slot: 'photo' | 'side_photo', event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    preparing.value = true;
    const small = await shrinkPhoto(file, MAX[slot], 0.82);
    preparing.value = false;
    files[slot] = small;
    remove[slot] = false;
    const url = URL.createObjectURL(small);
    blobs.push(url);
    previews[slot] = url;
}

function drop(slot: 'photo' | 'side_photo') {
    files[slot] = null;
    previews[slot] = null;
    remove[slot] = true;
}

function save() {
    busy.value = true;
    errors.value = {};
    router.post(
        route('menu.category-photo', props.categoryId),
        {
            ...form,
            ...(files.photo ? { photo: files.photo } : {}),
            ...(files.side_photo ? { side_photo: files.side_photo } : {}),
            remove_photo: remove.photo ? 1 : 0,
            remove_side_photo: remove.side_photo ? 1 : 0,
        },
        {
            forceFormData: true,
            preserveScroll: true,
            onError: (e) => (errors.value = e),
            onSuccess: () => emit('close'),
            onFinish: () => (busy.value = false),
        },
    );
}

onBeforeUnmount(() => blobs.forEach((u) => URL.revokeObjectURL(u)));
</script>

<template>
    <form class="grid gap-4 border-b bg-muted/30 p-4" @submit.prevent="save">
        <div>
            <p class="font-medium">Foto {{ categoryName }} di menu tamu</p>
            <p class="text-sm text-muted-foreground">
                Seperti e-menu cetak: satu foto besar dengan nama menu di pita merah, cerita singkat, dan satu foto kecil berlabel. Daftar menunya
                tetap tulisan. Nama di pita yang sama dengan nama menu membuka menu itu saat diketuk tamu.
            </p>
        </div>

        <datalist :id="listId">
            <option v-for="d in dishes" :key="d" :value="d" />
        </datalist>

        <div class="grid gap-4 md:grid-cols-[2fr_1fr]">
            <fieldset class="grid content-start gap-3">
                <legend class="mb-2 text-sm font-medium">Foto utama</legend>
                <div class="relative aspect-[16/9] overflow-hidden rounded-lg border bg-background">
                    <img v-if="previews.photo" :src="previews.photo" alt="" class="h-full w-full object-cover" />
                    <span v-else class="grid h-full place-items-center text-sm text-muted-foreground">Belum ada foto</span>
                    <span
                        v-if="previews.photo && form.photo_title"
                        class="absolute left-3 top-3 max-w-[80%] bg-[#B83230] px-3 py-1 text-white shadow"
                    >
                        <strong class="block text-sm uppercase leading-tight">{{ form.photo_title }}</strong>
                        <small v-if="form.photo_subtitle" class="block text-xs uppercase opacity-90">{{ form.photo_subtitle }}</small>
                    </span>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button type="button" variant="outline" size="sm" as-child>
                        <label class="cursor-pointer">
                            {{ previews.photo ? 'Ganti foto' : 'Pilih foto' }}
                            <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="choose('photo', $event)" />
                        </label>
                    </Button>
                    <Button v-if="previews.photo" type="button" variant="ghost" size="sm" class="text-destructive" @click="drop('photo')">
                        Hapus foto
                    </Button>
                </div>
                <p v-if="errors.photo" class="text-sm text-destructive">{{ errors.photo }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="grid gap-1.5">
                        <Label :for="`pt-${categoryId}`">Nama di pita</Label>
                        <Input :id="`pt-${categoryId}`" v-model="form.photo_title" maxlength="60" :list="listId" placeholder="Mis. Sirloin Wagyu" />
                        <p v-if="errors.photo_title" class="text-sm text-destructive">{{ errors.photo_title }}</p>
                    </div>
                    <div class="grid gap-1.5">
                        <Label :for="`ps-${categoryId}`">Keterangan pita</Label>
                        <Input :id="`ps-${categoryId}`" v-model="form.photo_subtitle" maxlength="80" placeholder="Mis. with Mushroom ala Obonk" />
                        <p v-if="errors.photo_subtitle" class="text-sm text-destructive">{{ errors.photo_subtitle }}</p>
                    </div>
                </div>
            </fieldset>

            <fieldset class="grid content-start gap-3">
                <legend class="mb-2 text-sm font-medium">Foto kecil</legend>
                <div class="aspect-square max-w-56 overflow-hidden rounded-lg border bg-background">
                    <img v-if="previews.side_photo" :src="previews.side_photo" alt="" class="h-full w-full object-cover" />
                    <span v-else class="grid h-full place-items-center text-sm text-muted-foreground">Belum ada foto</span>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button type="button" variant="outline" size="sm" as-child>
                        <label class="cursor-pointer">
                            {{ previews.side_photo ? 'Ganti foto' : 'Pilih foto' }}
                            <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="choose('side_photo', $event)" />
                        </label>
                    </Button>
                    <Button v-if="previews.side_photo" type="button" variant="ghost" size="sm" class="text-destructive" @click="drop('side_photo')">
                        Hapus foto
                    </Button>
                </div>
                <p v-if="errors.side_photo" class="text-sm text-destructive">{{ errors.side_photo }}</p>
                <div class="grid gap-1.5">
                    <Label :for="`sc-${categoryId}`">Label foto kecil</Label>
                    <Input :id="`sc-${categoryId}`" v-model="form.side_caption" maxlength="60" :list="listId" placeholder="Mis. Steak Mushroom" />
                    <p v-if="errors.side_caption" class="text-sm text-destructive">{{ errors.side_caption }}</p>
                </div>
            </fieldset>
        </div>

        <fieldset class="grid gap-3">
            <legend class="mb-2 text-sm font-medium">Cerita singkat <span class="font-normal text-muted-foreground">(boleh kosong)</span></legend>
            <div class="grid gap-1.5 sm:max-w-sm">
                <Label :for="`st-${categoryId}`">Judul</Label>
                <Input :id="`st-${categoryId}`" v-model="form.story_title" maxlength="60" placeholder="Mis. Daging sapi wagyu" />
            </div>
            <div class="grid gap-1.5">
                <Label :for="`sx-${categoryId}`">Isi</Label>
                <textarea
                    :id="`sx-${categoryId}`"
                    v-model="form.story_text"
                    rows="3"
                    maxlength="400"
                    class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                />
                <p v-if="errors.story_text" class="text-sm text-destructive">{{ errors.story_text }}</p>
            </div>
        </fieldset>

        <div class="flex flex-wrap gap-2">
            <Button type="submit" :disabled="busy || preparing">{{ preparing ? 'Menyiapkan foto…' : 'Simpan foto' }}</Button>
            <Button type="button" variant="outline" :disabled="busy" @click="emit('close')">Batal</Button>
        </div>
    </form>
</template>
