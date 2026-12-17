<script setup lang="ts">
import Select from 'primevue/select';
import SelectButton from 'primevue/selectbutton';
import { computed } from 'vue';
import type { StatusFilter } from '../../types/triage';

const props = defineProps<{
    statusFilter: StatusFilter;
    serviceFilter: string;
    services: string[];
}>();

const emit = defineEmits<{
    'update:statusFilter': [value: StatusFilter];
    'update:serviceFilter': [value: string];
}>();

const statusOptions: { label: string; value: StatusFilter }[] = [
    { label: 'All', value: 'all' },
    { label: 'Active', value: 'active' },
    { label: 'Open', value: 'open' },
    { label: 'Triaging', value: 'triaging' },
    { label: 'Mitigated', value: 'mitigated' },
    { label: 'Resolved', value: 'resolved' },
];

const serviceOptions = computed<{ label: string; value: string }[]>(() => [
    { label: 'All services', value: '' },
    ...props.services.map((svc) => ({ label: svc, value: svc })),
]);
</script>

<template>
    <div
        class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-800/90 bg-[#0A0A0A] p-3">
        <SelectButton :model-value="statusFilter" :options="statusOptions" option-label="label" option-value="value"
            :allow-empty="false" size="small" class="font-mono text-xs"
            @update:model-value="emit('update:statusFilter', $event as StatusFilter)" />

        <div class="flex items-center gap-2">
            <span class="font-mono text-xs text-zinc-500">service:</span>
            <Select :model-value="serviceFilter" :options="serviceOptions" option-label="label" option-value="value"
                size="small" class="min-w-44 font-mono text-xs"
                @update:model-value="emit('update:serviceFilter', ($event as string) ?? '')" />
        </div>
    </div>
</template>
