<script setup lang="ts">
import { computed } from 'vue';
import { classifyDiffLines, type DiffLineType } from '../../utils/formatters';
import CopyButton from '../atoms/CopyButton.vue';

const props = defineProps<{
    diff: string;
    title?: string;
}>();

const lines = computed(() => classifyDiffLines(props.diff));

function lineStyle(type: DiffLineType): string {
    switch (type) {
        case 'add':
            return 'bg-emerald-500/10 text-emerald-300';
        case 'remove':
            return 'bg-rose-500/10 text-rose-300';
        case 'hunk':
            return 'bg-sky-500/10 text-sky-300';
        case 'meta':
            return 'text-zinc-500';
        default:
            return 'text-zinc-300';
    }
}
</script>

<template>
    <div class="overflow-hidden rounded-lg border border-zinc-800/90 bg-[#050505]">
        <div v-if="title" class="flex items-center justify-between border-b border-zinc-800/90 bg-[#0A0A0A] px-3 py-2">
            <span class="font-mono text-xs text-zinc-400">{{ title }}</span>
            <CopyButton :text="diff" label="Copy diff" />
        </div>

        <div class="overflow-x-auto py-2 font-mono text-xs leading-5">
            <div v-for="line in lines" :key="line.lineNumber" class="flex px-3 whitespace-pre"
                :class="lineStyle(line.type)">
                <span class="mr-3 w-8 shrink-0 select-none text-right text-zinc-600">
                    {{ line.lineNumber }}
                </span>
                <span class="flex-1">{{ line.text === '' ? ' ' : line.text }}</span>
            </div>
        </div>
    </div>
</template>
