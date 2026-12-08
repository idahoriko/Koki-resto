<script setup lang="ts">
// The guest's details staff note at the table for CRM: age group, gender, kind of guest, notes.
// Tapping a chosen chip again clears it.
export type Choice = { value: string; label: string };
export type Profile = { age_group: string | null; gender: string | null; customer_type: string | null; notes: string | null };

defineProps<{ choices: { age_groups: Choice[]; genders: Choice[]; types: Choice[] } }>();
const model = defineModel<Profile>({ required: true });
const pick = (field: 'age_group' | 'gender' | 'customer_type', value: string) =>
    (model.value = { ...model.value, [field]: model.value[field] === value ? null : value });
</script>

<template>
    <div class="profile">
        <p class="flabel">Usia (perkiraan)</p>
        <div class="chips">
            <button
                v-for="c in choices.age_groups"
                :key="c.value"
                type="button"
                class="chip"
                :aria-pressed="model.age_group === c.value"
                @click="pick('age_group', c.value)"
            >
                {{ c.label }}
            </button>
        </div>
        <p class="flabel">Jenis kelamin</p>
        <div class="chips">
            <button
                v-for="c in choices.genders"
                :key="c.value"
                type="button"
                class="chip"
                :aria-pressed="model.gender === c.value"
                @click="pick('gender', c.value)"
            >
                {{ c.label }}
            </button>
        </div>
        <p class="flabel">Jenis tamu</p>
        <div class="chips">
            <button
                v-for="c in choices.types"
                :key="c.value"
                type="button"
                class="chip"
                :aria-pressed="model.customer_type === c.value"
                @click="pick('customer_type', c.value)"
            >
                {{ c.label }}
            </button>
        </div>
        <p class="flabel">Catatan tamu</p>
        <input
            :value="model.notes ?? ''"
            class="input"
            maxlength="300"
            placeholder="Mis. alergi kacang, suka meja dekat jendela, ulang tahun"
            @input="model = { ...model, notes: ($event.target as HTMLInputElement).value }"
        />
    </div>
</template>

<style scoped>
.profile {
    display: grid;
    gap: 6px;
}
.chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
</style>
