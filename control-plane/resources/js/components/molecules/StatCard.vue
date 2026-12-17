<script setup lang="ts">
import Card from 'primevue/card';
import MetricValue from '../atoms/MetricValue.vue';

defineProps<{
    label: string;
    value: string | number;
    sublabel: string;
    icon: string;
    tone?: 'default' | 'success' | 'danger' | 'warn';
}>();
</script>

<template>
    <Card class="border border-zinc-800/90 bg-[#0A0A0A] shadow-none">
        <template #content>
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium uppercase tracking-wider text-zinc-500">
                    {{ label }}
                </span>
                <i :class="icon" class="text-xs text-zinc-500" />
            </div>
            <div class="mt-2 text-2xl">
                <MetricValue :value="value" :tone="tone" />
            </div>
            <div class="mt-1 font-mono text-[11px] text-zinc-500">
                {{ sublabel }}
            </div>
        </template>
    </Card>
</template>
