<script setup lang="ts">
import Tag from 'primevue/tag';
import { computed } from 'vue';

const props = defineProps<{
    value: string;
    kind?: 'status' | 'severity';
}>();

const severity = computed<'danger' | 'warn' | 'success' | 'secondary' | 'info'>(() => {
    const normalized = props.value.toLowerCase();

    if (props.kind === 'severity') {
        switch (normalized) {
            case 'fatal':
            case 'error':
                return 'danger';
            case 'latency_breach':
                return 'warn';
            default:
                return 'secondary';
        }
    }

    switch (normalized) {
        case 'open':
            return 'danger';
        case 'triaging':
            return 'warn';
        case 'mitigated':
            return 'success';
        case 'resolved':
            return 'secondary';
        default:
            return 'info';
    }
});

const icon = computed<string | undefined>(() => {
    const normalized = props.value.toLowerCase();
    if (normalized === 'triaging') {
        return 'pi pi-spin pi-spinner';
    }
    if (normalized === 'mitigated') {
        return 'pi pi-check-circle';
    }
    if (normalized === 'resolved') {
        return 'pi pi-verified';
    }
    if (normalized === 'open' || normalized === 'fatal' || normalized === 'error') {
        return 'pi pi-exclamation-circle';
    }
    if (normalized === 'latency_breach') {
        return 'pi pi-clock';
    }
    return undefined;
});
</script>

<template>
    <Tag
        :value="value.toUpperCase()"
        :severity="severity"
        :icon="icon"
        class="font-mono text-[11px] tracking-wider"
    />
</template>
