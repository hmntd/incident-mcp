<script setup lang="ts">
defineProps<{
    value: string | number;
    tone?: 'default' | 'success' | 'danger' | 'warn';
}>();

function toneClass(tone?: 'default' | 'success' | 'danger' | 'warn'): string {
    switch (tone) {
        case 'success':
            return 'text-emerald-300';
        case 'danger':
            return 'text-rose-300';
        case 'warn':
            return 'text-amber-300';
        default:
            return 'text-white';
    }
}
</script>

<template>
    <span class="font-mono font-semibold tabular-nums" :class="toneClass(tone)">
        {{ value }}
    </span>
</template>
