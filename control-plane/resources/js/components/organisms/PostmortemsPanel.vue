<script setup lang="ts">
import Panel from 'primevue/panel';
import type { MatchedPostmortem } from '../../types/triage';
import PostmortemCard from '../molecules/PostmortemCard.vue';

defineProps<{
    postmortems: MatchedPostmortem[];
}>();
</script>

<template>
    <Panel class="border border-zinc-800/90 bg-[#0A0A0A]">
        <template #header>
            <div class="flex w-full items-center justify-between gap-2">
                <span class="font-mono text-xs font-semibold uppercase tracking-wider text-zinc-300">
                    Matched Historical Postmortems (RRF)
                </span>
                <span class="font-mono text-xs text-zinc-500">
                    {{ postmortems.length }} matches
                </span>
            </div>
        </template>

        <div v-if="postmortems.length" class="space-y-3">
            <PostmortemCard v-for="pm in postmortems" :key="pm.id" :postmortem="pm" />
        </div>

        <div v-else class="py-8 text-center font-mono text-xs text-zinc-500">
            No historical postmortems matched during hybrid search.
        </div>
    </Panel>
</template>
