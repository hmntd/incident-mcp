<script setup lang="ts">
import Tag from 'primevue/tag';

defineProps<{
    name: string;
}>();
</script>

<template>
    <Tag
        :value="name"
        severity="info"
        icon="pi pi-box"
        class="font-mono text-xs"
    />
</template>
