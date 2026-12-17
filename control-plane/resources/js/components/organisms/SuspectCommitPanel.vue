<script setup lang="ts">
import Panel from 'primevue/panel';
import Tag from 'primevue/tag';
import type { CommitDiffDetail } from '../../types/triage';
import { shortSha } from '../../utils/formatters';
import DiffViewer from '../molecules/DiffViewer.vue';

defineProps<{
    suspectedCommit: string | null;
    commitDiff: CommitDiffDetail | null;
}>();
</script>

<template>
    <Panel class="border border-zinc-800/90 bg-[#0A0A0A]">
        <template #header>
            <div class="flex w-full items-center justify-between gap-2">
                <span class="font-mono text-xs font-semibold uppercase tracking-wider text-zinc-300">
                    Suspected Git Commit Diff
                </span>
                <Tag v-if="suspectedCommit" :value="shortSha(suspectedCommit)" severity="warn"
                    class="font-mono text-[11px]" />
            </div>
        </template>

        <div v-if="commitDiff" class="space-y-3">
            <div class="space-y-1">
                <div class="text-sm font-medium text-white">
                    {{ commitDiff.message }}
                </div>
                <div class="flex flex-wrap gap-x-4 gap-y-1 font-mono text-[11px] text-zinc-500">
                    <span>repo: {{ commitDiff.repo }}</span>
                    <span>author: {{ commitDiff.author }}</span>
                    <span>sha: {{ commitDiff.sha }}</span>
                </div>
            </div>

            <div v-if="commitDiff.changed_files?.length" class="flex flex-wrap gap-1.5">
                <Tag v-for="file in commitDiff.changed_files" :key="file" :value="file" severity="secondary"
                    class="font-mono text-[11px]" />
            </div>

            <DiffViewer :diff="commitDiff.diff_summary" title="commit_diff" />
        </div>

        <div v-else class="py-8 text-center font-mono text-xs text-zinc-500">
            No suspected commit correlated yet.
        </div>
    </Panel>
</template>
