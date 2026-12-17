<script setup lang="ts">
import Tag from 'primevue/tag';
import CopyButton from '../atoms/CopyButton.vue';

defineProps<{
    title: string;
    badge?: string;
    badgeSeverity?: 'info' | 'success' | 'warn' | 'secondary';
    description: string;
    code: string;
}>();
</script>

<template>
    <div class="flex flex-col justify-between space-y-2.5 rounded-lg border border-zinc-800/90 bg-black p-3.5 text-left">
        <div class="space-y-1">
            <div class="flex items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-mono text-xs font-semibold text-zinc-100">
                        {{ title }}
                    </span>
                    <Tag
                        v-if="badge"
                        :value="badge"
                        :severity="badgeSeverity ?? 'secondary'"
                        class="font-mono text-[10px]"
                    />
                </div>
                <CopyButton :text="code" />
            </div>
            <p class="text-[11px] leading-relaxed text-zinc-400">
                {{ description }}
            </p>
        </div>

        <pre class="overflow-x-auto rounded border border-zinc-900 bg-zinc-950 p-2.5 font-mono text-[11px] leading-5 text-zinc-200">{{ code }}</pre>
    </div>
</template>
