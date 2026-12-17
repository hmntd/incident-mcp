<script setup lang="ts">
import TopBar from '../organisms/TopBar.vue';

defineProps<{
    autoRefresh: boolean;
    loading: boolean;
    llmDriver?: string | null;
    llmConfigured?: boolean;
    lastUpdatedAt: string | null;
}>();

const emit = defineEmits<{
    navigateHome: [];
    toggleAutoRefresh: [];
    refresh: [];
    openLlmGuide: [];
}>();
</script>

<template>
    <div class="min-h-screen bg-black text-zinc-100">
        <TopBar
            :auto-refresh="autoRefresh"
            :loading="loading"
            :llm-driver="llmDriver"
            :llm-configured="llmConfigured"
            :last-updated-at="lastUpdatedAt"
            @navigate-home="emit('navigateHome')"
            @toggle-auto-refresh="emit('toggleAutoRefresh')"
            @refresh="emit('refresh')"
            @open-llm-guide="emit('openLlmGuide')"
        />

        <main class="mx-auto max-w-7xl px-4 py-6 sm:px-6">
            <slot />
        </main>
    </div>
</template>
