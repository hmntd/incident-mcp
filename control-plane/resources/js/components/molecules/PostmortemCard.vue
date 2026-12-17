<script setup lang="ts">
import Tag from 'primevue/tag';
import type { MatchedPostmortem } from '../../types/triage';

defineProps<{
    postmortem: MatchedPostmortem;
}>();
</script>

<template>
    <article class="rounded-lg border border-zinc-800/90 bg-black p-3.5">
        <div class="flex items-start justify-between gap-3">
            <h3 class="text-sm font-medium text-white">
                {{ postmortem.title }}
            </h3>
            <Tag v-if="postmortem.rrf_score !== undefined" :value="`RRF ${postmortem.rrf_score.toFixed(4)}`"
                severity="info" class="shrink-0 font-mono text-[11px]" />
        </div>

        <div class="mt-2 space-y-1.5 text-xs text-zinc-400">
            <p>
                <span class="font-mono text-zinc-500">symptoms:</span>
                {{ postmortem.symptoms }}
            </p>
            <p>
                <span class="font-mono text-zinc-500">root_cause:</span>
                {{ postmortem.root_cause }}
            </p>
            <p class="text-emerald-300/90">
                <span class="font-mono text-zinc-500">resolution:</span>
                {{ postmortem.resolution }}
            </p>
        </div>
    </article>
</template>
