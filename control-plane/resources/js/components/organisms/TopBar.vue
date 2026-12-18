<script setup lang="ts">
import Button from 'primevue/button';
import Tag from 'primevue/tag';

defineProps<{
    autoRefresh: boolean;
    loading: boolean;
    llmDriver?: string | null;
    llmConfigured?: boolean;
    lastUpdatedAt: string | null;
    authEnabled?: boolean;
    authenticated?: boolean;
    authMethod?: string | null;
    authIdentity?: string | null;
}>();

const emit = defineEmits<{
    navigateHome: [];
    toggleAutoRefresh: [];
    refresh: [];
    openLlmGuide: [];
    logout: [];
}>();
</script>

<template>
    <header class="sticky top-0 z-20 border-b border-zinc-800/90 bg-black/90 backdrop-blur">
        <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-4 py-3 sm:px-6">
            <button
                type="button"
                class="flex items-center gap-2.5 text-left transition hover:opacity-90"
                @click="emit('navigateHome')"
            >
                <span class="flex h-7 w-7 items-center justify-center rounded border border-emerald-500/40 bg-emerald-500/10 font-mono text-xs font-semibold text-emerald-400">
                    im
                </span>
                <div>
                    <div class="flex items-center gap-2">
                        <span class="font-mono text-sm font-semibold tracking-tight text-white">
                            incident-mcp
                        </span>
                        <Tag value="TRIAGE" severity="secondary" class="font-mono text-[10px]" />
                    </div>
                    <p class="text-[11px] text-zinc-500">
                        Autonomous Incident Triage &amp; Root-Cause Engine
                    </p>
                </div>
            </button>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-if="llmConfigured && llmDriver"
                    type="button"
                    :label="`llm:${llmDriver}`"
                    icon="pi pi-microchip-ai"
                    size="small"
                    severity="info"
                    outlined
                    class="font-mono text-[11px]"
                    @click="emit('openLlmGuide')"
                />

                <Button
                    v-else
                    type="button"
                    label="Connect LLM"
                    icon="pi pi-microchip-ai"
                    size="small"
                    severity="warn"
                    outlined
                    class="font-mono text-xs"
                    @click="emit('openLlmGuide')"
                />

                <span
                    v-if="lastUpdatedAt"
                    class="hidden font-mono text-[11px] text-zinc-500 md:inline"
                >
                    sync {{ lastUpdatedAt }}
                </span>

                <Button
                    type="button"
                    :label="autoRefresh ? 'Live 5s' : 'Paused'"
                    :icon="autoRefresh ? 'pi pi-spin pi-sync' : 'pi pi-pause'"
                    size="small"
                    :severity="autoRefresh ? 'success' : 'secondary'"
                    outlined
                    class="font-mono text-xs"
                    @click="emit('toggleAutoRefresh')"
                />

                <Button
                    type="button"
                    :label="loading ? 'Syncing' : 'Refresh'"
                    icon="pi pi-refresh"
                    size="small"
                    severity="secondary"
                    outlined
                    :loading="loading"
                    class="font-mono text-xs"
                    @click="emit('refresh')"
                />

                <Button
                    as="a"
                    href="/horizon"
                    target="_blank"
                    rel="noreferrer"
                    label="Horizon"
                    icon="pi pi-external-link"
                    icon-pos="right"
                    size="small"
                    severity="secondary"
                    outlined
                    class="font-mono text-xs no-underline"
                />

                <Tag
                    v-if="authEnabled && authenticated && authMethod === 'sso' && authIdentity"
                    :value="authIdentity"
                    severity="secondary"
                    icon="pi pi-shield"
                    class="font-mono text-[10px]"
                />

                <Button
                    v-if="authEnabled && authenticated && authMethod === 'cookie'"
                    type="button"
                    label="Sign Out"
                    icon="pi pi-sign-out"
                    size="small"
                    severity="secondary"
                    outlined
                    class="font-mono text-xs"
                    @click="emit('logout')"
                />
            </div>
        </div>
    </header>
</template>
