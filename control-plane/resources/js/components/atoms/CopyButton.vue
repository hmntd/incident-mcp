<script setup lang="ts">
import Button from 'primevue/button';
import { ref } from 'vue';

const props = defineProps<{
    text: string;
    label?: string;
}>();

const copied = ref(false);

async function copy(): Promise<void> {
    try {
        await navigator.clipboard.writeText(props.text);
        copied.value = true;
        window.setTimeout(() => {
            copied.value = false;
        }, 1500);
    } catch {
        // clipboard unavailable in insecure context
    }
}
</script>

<template>
    <Button
        type="button"
        :label="copied ? 'Copied' : (label ?? 'Copy')"
        :icon="copied ? 'pi pi-check' : 'pi pi-copy'"
        size="small"
        severity="secondary"
        outlined
        class="font-mono text-[11px]"
        @click="copy"
    />
</template>
