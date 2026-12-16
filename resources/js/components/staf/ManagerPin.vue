<script setup lang="ts">
// The outlet's manager (staff role lead) approves an action with their PIN: who, then the PIN.
defineProps<{ managers: { id: number; name: string }[]; errors: Record<string, string> }>();
const managerId = defineModel<number | null>('managerId', { required: true });
const pin = defineModel<string>('pin', { required: true });
</script>

<template>
    <template v-if="managers.length">
        <label class="field">
            <span class="flabel">Manager yang menyetujui</span>
            <select v-model="managerId" class="input">
                <option :value="null" disabled>Pilih manager</option>
                <option v-for="m in managers" :key="m.id" :value="m.id">{{ m.name }}</option>
            </select>
        </label>
        <p v-if="errors.manager_id" class="err">{{ errors.manager_id }}</p>
        <label class="field">
            <span class="flabel">PIN manager</span>
            <input v-model="pin" class="input" type="password" inputmode="numeric" autocomplete="off" maxlength="12" />
        </label>
        <p v-if="errors.pin" class="err" role="alert">{{ errors.pin }}</p>
    </template>
    <p v-else class="note-fail">Belum ada manager (staf peran lead) di outlet ini. Minta back office menambahkannya.</p>
</template>
