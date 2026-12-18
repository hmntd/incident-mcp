<script setup lang="ts">
import Dialog from 'primevue/dialog';
import Tab from 'primevue/tab';
import TabList from 'primevue/tablist';
import TabPanel from 'primevue/tabpanel';
import TabPanels from 'primevue/tabpanels';
import Tabs from 'primevue/tabs';
import Tag from 'primevue/tag';
import {
    GIT_WEBHOOK_SNIPPET,
    NOTIFY_ENV_SNIPPET,
    OTLP_ENV_SNIPPET,
    SIMULATOR_CMD,
} from '../../constants/onboardingSnippets';
import CopyButton from '../atoms/CopyButton.vue';
import OnboardingSnippetCard from '../molecules/OnboardingSnippetCard.vue';

defineProps<{
    visible: boolean;
    currentDriver: string | null;
}>();

const emit = defineEmits<{
    'update:visible': [value: boolean];
}>();

const localQwenCmd = `./scripts/add-local-llm.sh qwen --override
docker compose up -d --build`;

const localDeepseekCmd = `./scripts/add-local-llm.sh deepseek --override
docker compose up -d --build`;

const localOllamaCmd = `./scripts/add-local-llm.sh ollama --override
docker compose up -d --build`;

const removeLocalCmd = `./scripts/add-local-llm.sh --remove
docker compose up -d`;

const cloudEnvSnippet = `# Set one driver in root .env, then run: docker compose up -d
LLM_DRIVER=qwen           # or: deepseek | openai | anthropic | gemini
QWEN_API_KEY=your-key     # or DEEPSEEK_API_KEY / OPENAI_API_KEY / ANTHROPIC_API_KEY / GEMINI_API_KEY`;

const mcpConfigSnippet = `{
  "mcpServers": {
    "incident-mcp": {
      "url": "http://localhost:4319/mcp/sse"
    }
  }
}`;
</script>

<template>
    <Dialog
        :visible="visible"
        modal
        header="Setup & Integrations"
        :style="{ width: '50rem', maxWidth: '95vw' }"
        class="border border-zinc-800 bg-[#0A0A0A]"
        @update:visible="emit('update:visible', $event)"
    >
        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-zinc-800/90 bg-black px-3.5 py-2.5">
                <span class="text-xs text-zinc-400">
                    No server-side LLM is enabled by default. Choose how you want AI triage &amp; root-cause analysis to run:
                </span>
                <Tag
                    :value="currentDriver ? `active: ${currentDriver}` : 'not configured'"
                    :severity="currentDriver ? 'success' : 'warn'"
                    class="font-mono text-[11px]"
                />
            </div>

            <Tabs value="local">
                <TabList>
                    <Tab value="local" class="font-mono text-xs">
                        Local Docker LLM
                    </Tab>
                    <Tab value="cloud" class="font-mono text-xs">
                        Cloud API (.env)
                    </Tab>
                    <Tab value="mcp" class="font-mono text-xs">
                        BYO AI via MCP
                    </Tab>
                    <Tab value="connect" class="font-mono text-xs">
                        Connect App (OTLP &amp; Git)
                    </Tab>
                </TabList>

                <TabPanels>
                    <TabPanel value="local">
                        <div class="space-y-3 pt-2 text-xs text-zinc-300">
                            <p class="text-zinc-400">
                                Run a single command from the repository root to attach a local LLM container to
                                <code class="font-mono text-zinc-200">docker compose</code>:
                            </p>

                            <div class="space-y-2 rounded-lg border border-zinc-800 bg-black p-3">
                                <div class="flex items-center justify-between">
                                    <span class="font-mono text-[11px] font-semibold text-emerald-300">
                                        Option 1 · Qwen2.5-Coder + 768-dim Embeddings (llama.cpp)
                                    </span>
                                    <CopyButton :text="localQwenCmd" />
                                </div>
                                <pre class="overflow-x-auto font-mono text-[11px] leading-5 text-zinc-200">{{ localQwenCmd }}</pre>
                            </div>

                            <div class="space-y-2 rounded-lg border border-zinc-800 bg-black p-3">
                                <div class="flex items-center justify-between">
                                    <span class="font-mono text-[11px] font-semibold text-sky-300">
                                        Option 2 · DeepSeek-R1 + 768-dim Embeddings (llama.cpp)
                                    </span>
                                    <CopyButton :text="localDeepseekCmd" />
                                </div>
                                <pre class="overflow-x-auto font-mono text-[11px] leading-5 text-zinc-200">{{ localDeepseekCmd }}</pre>
                            </div>

                            <div class="space-y-2 rounded-lg border border-zinc-800 bg-black p-3">
                                <div class="flex items-center justify-between">
                                    <span class="font-mono text-[11px] font-semibold text-zinc-300">
                                        Option 3 · Ollama
                                    </span>
                                    <CopyButton :text="localOllamaCmd" />
                                </div>
                                <pre class="overflow-x-auto font-mono text-[11px] leading-5 text-zinc-200">{{ localOllamaCmd }}</pre>
                            </div>

                            <div class="flex items-center justify-between rounded border border-zinc-800/80 bg-zinc-950 px-3 py-2 font-mono text-[11px] text-zinc-400">
                                <span>Detach local LLM later: <code class="text-zinc-200">./scripts/add-local-llm.sh --remove</code></span>
                                <CopyButton :text="removeLocalCmd" label="Copy" />
                            </div>
                        </div>
                    </TabPanel>

                    <TabPanel value="cloud">
                        <div class="space-y-3 pt-2 text-xs text-zinc-300">
                            <p class="text-zinc-400">
                                Configure <code class="font-mono text-zinc-200">LLM_DRIVER</code> and your provider API key in the root
                                <code class="font-mono text-zinc-200">.env</code> file, then recreate the control-plane containers:
                            </p>

                            <div class="space-y-2 rounded-lg border border-zinc-800 bg-black p-3">
                                <div class="flex items-center justify-between">
                                    <span class="font-mono text-[11px] text-zinc-400">.env</span>
                                    <CopyButton :text="cloudEnvSnippet" />
                                </div>
                                <pre class="overflow-x-auto font-mono text-[11px] leading-5 text-zinc-200">{{ cloudEnvSnippet }}</pre>
                            </div>

                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                <div class="rounded border border-zinc-800 bg-black p-2.5 font-mono text-[11px]">
                                    <div class="text-emerald-300">qwen / deepseek / openai</div>
                                    <div class="mt-1 text-zinc-500">Chat + 768-dim embeddings via OpenAI-compatible API</div>
                                </div>
                                <div class="rounded border border-zinc-800 bg-black p-2.5 font-mono text-[11px]">
                                    <div class="text-sky-300">gemini / anthropic</div>
                                    <div class="mt-1 text-zinc-500">Cloud triage chat (set LLM_EMBED_DRIVER for vectors with Anthropic)</div>
                                </div>
                            </div>
                        </div>
                    </TabPanel>

                    <TabPanel value="mcp">
                        <div class="space-y-3 pt-2 text-xs text-zinc-300">
                            <p class="text-zinc-400">
                                You can skip autonomous background triage completely and let developers query live incidents, traces,
                                commits, and postmortems directly from Claude Desktop, Cursor, or any MCP client:
                            </p>

                            <div class="space-y-2 rounded-lg border border-zinc-800 bg-black p-3">
                                <div class="flex items-center justify-between">
                                    <span class="font-mono text-[11px] text-zinc-400">MCP SSE client config</span>
                                    <CopyButton :text="mcpConfigSnippet" />
                                </div>
                                <pre class="overflow-x-auto font-mono text-[11px] leading-5 text-zinc-200">{{ mcpConfigSnippet }}</pre>
                            </div>

                            <p class="font-mono text-[11px] text-zinc-500">
                                Available MCP tools: list_incident_episodes · inspect_trace_waterfall · find_suspect_commits · search_similar_incidents
                            </p>
                        </div>
                    </TabPanel>

                    <TabPanel value="connect">
                        <div class="space-y-3 pt-2 text-xs text-zinc-300">
                            <p class="text-zinc-400">
                                Point your service&apos;s OpenTelemetry exporter at <code class="font-mono text-zinc-200">:4317</code> (gRPC) or <code class="font-mono text-zinc-200">:4318</code> (HTTP protobuf/JSON), wire GitHub/GitLab push webhooks, and enable Slack/Discord/Teams/PagerDuty alerts:
                            </p>

                            <OnboardingSnippetCard
                                title="OpenTelemetry (gRPC & HTTP Protobuf/JSON)"
                                badge=":4317 gRPC · :4318 HTTP"
                                badge-severity="info"
                                description="Export application logs and spans to ingest-mcp:"
                                :code="OTLP_ENV_SNIPPET"
                            />

                            <OnboardingSnippetCard
                                title="Git Push & Deploy Webhooks"
                                badge="/api/webhooks/github · gitlab · git"
                                badge-severity="secondary"
                                description="Point GitHub (X-Hub-Signature-256), GitLab (X-Gitlab-Token), or CI scripts:"
                                :code="GIT_WEBHOOK_SNIPPET"
                            />

                            <OnboardingSnippetCard
                                title="Outbound Alert Channels"
                                badge="Slack · Discord · Teams · PagerDuty"
                                badge-severity="warn"
                                description="Notify teams when a new incident opens or a verified patch is ready:"
                                :code="NOTIFY_ENV_SNIPPET"
                            />

                            <div class="flex items-center justify-between rounded border border-zinc-800/80 bg-zinc-950 px-3 py-2 font-mono text-[11px] text-zinc-400">
                                <span>Test end-to-end with the built-in outage simulator: <code class="text-zinc-200">{{ SIMULATOR_CMD }}</code></span>
                                <CopyButton :text="SIMULATOR_CMD" label="Copy" />
                            </div>
                        </div>
                    </TabPanel>
                </TabPanels>
            </Tabs>
        </div>
    </Dialog>
</template>
