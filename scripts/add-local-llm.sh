#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

PROVIDER=""
OUTPUT_FILE="${ROOT_DIR}/docker-compose.llm.yml"
REMOVE_MODE=0

usage() {
    cat <<EOF
Usage:
  $(basename "$0") <qwen|deepseek|ollama> [--override] [--output <path>]
  $(basename "$0") --remove

Generates a Docker Compose overlay that adds a local LLM service to the stack
without modifying the base docker-compose.yml.

Providers:
  qwen      Adds local Qwen2.5-Coder (llama.cpp server) + 768-dim embedding server
  deepseek  Adds local DeepSeek-R1 (llama.cpp server) + 768-dim embedding server
  ollama    Adds local Ollama container + model puller (qwen2.5-coder + nomic-embed-text)

Options:
  --override        Write to docker-compose.override.yml (auto-loaded by 'docker compose up')
  --output <path>   Custom output compose file path (default: docker-compose.llm.yml)
  --remove          Remove generated docker-compose.llm.yml / docker-compose.override.yml
  --help            Show this help message
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        qwen|deepseek|ollama)
            PROVIDER="$1"
            shift
            ;;
        --override)
            OUTPUT_FILE="${ROOT_DIR}/docker-compose.override.yml"
            shift
            ;;
        --output)
            if [[ $# -lt 2 ]]; then
                echo "Missing value for --output" >&2
                exit 1
            fi
            OUTPUT_FILE="$2"
            shift 2
            ;;
        --remove)
            REMOVE_MODE=1
            shift
            ;;
        --help|-h)
            usage
            exit 0
            ;;
        *)
            echo "Unknown argument: $1" >&2
            usage
            exit 1
            ;;
    esac
done

if [[ "${REMOVE_MODE}" -eq 1 ]]; then
    rm -f "${ROOT_DIR}/docker-compose.llm.yml" "${ROOT_DIR}/docker-compose.override.yml"
    echo "Removed generated local LLM compose overlays."
    exit 0
fi

if [[ -z "${PROVIDER}" ]]; then
    echo "Please specify a provider: qwen, deepseek, or ollama." >&2
    usage
    exit 1
fi

write_qwen_compose() {
    cat <<'YAML'
services:
  qwen-llm:
    image: ghcr.io/ggml-org/llama.cpp:server
    container_name: incident-mcp-qwen
    restart: unless-stopped
    command:
      - -hf
      - ${QWEN_HF_REPO:-Qwen/Qwen2.5-Coder-7B-Instruct-GGUF:Q4_K_M}
      - --host
      - 0.0.0.0
      - --port
      - "8080"
      - --ctx-size
      - ${LLM_CTX_SIZE:-8192}
      - --alias
      - qwen2.5-coder
    ports:
      - "11435:8080"
    volumes:
      - llm_models:/root/.cache/huggingface

  embed-llm:
    image: ghcr.io/ggml-org/llama.cpp:server
    container_name: incident-mcp-embed
    restart: unless-stopped
    command:
      - -hf
      - ${EMBED_HF_REPO:-nomic-ai/nomic-embed-text-v1.5-GGUF:Q8_0}
      - --embedding
      - --host
      - 0.0.0.0
      - --port
      - "8080"
      - --alias
      - nomic-embed-text
    ports:
      - "11437:8080"
    volumes:
      - llm_models:/root/.cache/huggingface

  control-plane:
    environment:
      LLM_DRIVER: qwen
      QWEN_BASE_URL: http://qwen-llm:8080/v1
      QWEN_EMBED_BASE_URL: http://embed-llm:8080/v1
      QWEN_API_KEY: local
      QWEN_CHAT_MODEL: qwen2.5-coder
      QWEN_EMBED_MODEL: nomic-embed-text
    depends_on:
      qwen-llm:
        condition: service_started
      embed-llm:
        condition: service_started

  horizon:
    environment:
      LLM_DRIVER: qwen
      QWEN_BASE_URL: http://qwen-llm:8080/v1
      QWEN_EMBED_BASE_URL: http://embed-llm:8080/v1
      QWEN_API_KEY: local
      QWEN_CHAT_MODEL: qwen2.5-coder
      QWEN_EMBED_MODEL: nomic-embed-text
    depends_on:
      qwen-llm:
        condition: service_started
      embed-llm:
        condition: service_started

  triage-consumer:
    environment:
      LLM_DRIVER: qwen
      QWEN_BASE_URL: http://qwen-llm:8080/v1
      QWEN_EMBED_BASE_URL: http://embed-llm:8080/v1
      QWEN_API_KEY: local
      QWEN_CHAT_MODEL: qwen2.5-coder
      QWEN_EMBED_MODEL: nomic-embed-text

volumes:
  llm_models:
YAML
}

write_deepseek_compose() {
    cat <<'YAML'
services:
  deepseek-llm:
    image: ghcr.io/ggml-org/llama.cpp:server
    container_name: incident-mcp-deepseek
    restart: unless-stopped
    command:
      - -hf
      - ${DEEPSEEK_HF_REPO:-unsloth/DeepSeek-R1-Distill-Qwen-7B-GGUF:Q4_K_M}
      - --host
      - 0.0.0.0
      - --port
      - "8080"
      - --ctx-size
      - ${LLM_CTX_SIZE:-8192}
      - --alias
      - deepseek-r1
    ports:
      - "11436:8080"
    volumes:
      - llm_models:/root/.cache/huggingface

  embed-llm:
    image: ghcr.io/ggml-org/llama.cpp:server
    container_name: incident-mcp-embed
    restart: unless-stopped
    command:
      - -hf
      - ${EMBED_HF_REPO:-nomic-ai/nomic-embed-text-v1.5-GGUF:Q8_0}
      - --embedding
      - --host
      - 0.0.0.0
      - --port
      - "8080"
      - --alias
      - nomic-embed-text
    ports:
      - "11437:8080"
    volumes:
      - llm_models:/root/.cache/huggingface

  control-plane:
    environment:
      LLM_DRIVER: deepseek
      DEEPSEEK_BASE_URL: http://deepseek-llm:8080/v1
      DEEPSEEK_EMBED_BASE_URL: http://embed-llm:8080/v1
      DEEPSEEK_API_KEY: local
      DEEPSEEK_CHAT_MODEL: deepseek-r1
      DEEPSEEK_EMBED_MODEL: nomic-embed-text
    depends_on:
      deepseek-llm:
        condition: service_started
      embed-llm:
        condition: service_started

  horizon:
    environment:
      LLM_DRIVER: deepseek
      DEEPSEEK_BASE_URL: http://deepseek-llm:8080/v1
      DEEPSEEK_EMBED_BASE_URL: http://embed-llm:8080/v1
      DEEPSEEK_API_KEY: local
      DEEPSEEK_CHAT_MODEL: deepseek-r1
      DEEPSEEK_EMBED_MODEL: nomic-embed-text
    depends_on:
      deepseek-llm:
        condition: service_started
      embed-llm:
        condition: service_started

  triage-consumer:
    environment:
      LLM_DRIVER: deepseek
      DEEPSEEK_BASE_URL: http://deepseek-llm:8080/v1
      DEEPSEEK_EMBED_BASE_URL: http://embed-llm:8080/v1
      DEEPSEEK_API_KEY: local
      DEEPSEEK_CHAT_MODEL: deepseek-r1
      DEEPSEEK_EMBED_MODEL: nomic-embed-text

volumes:
  llm_models:
YAML
}

write_ollama_compose() {
    cat <<'YAML'
services:
  ollama:
    image: ollama/ollama:latest
    container_name: incident-mcp-ollama
    restart: unless-stopped
    ports:
      - "11434:11434"
    volumes:
      - ollama_data:/root/.ollama

  ollama-init:
    image: ollama/ollama:latest
    container_name: incident-mcp-ollama-init
    restart: "no"
    environment:
      OLLAMA_HOST: http://ollama:11434
    entrypoint:
      - /bin/sh
      - -c
      - |
        until ollama list >/dev/null 2>&1; do sleep 2; done
        ollama pull ${OLLAMA_CHAT_MODEL:-qwen2.5-coder}
        ollama pull ${OLLAMA_EMBED_MODEL:-nomic-embed-text}
    depends_on:
      ollama:
        condition: service_started

  control-plane:
    environment:
      LLM_DRIVER: ollama
      OLLAMA_BASE_URL: http://ollama:11434
    depends_on:
      ollama:
        condition: service_started

  horizon:
    environment:
      LLM_DRIVER: ollama
      OLLAMA_BASE_URL: http://ollama:11434
    depends_on:
      ollama:
        condition: service_started

  triage-consumer:
    environment:
      LLM_DRIVER: ollama
      OLLAMA_BASE_URL: http://ollama:11434

volumes:
  ollama_data:
YAML
}

case "${PROVIDER}" in
    qwen)     write_qwen_compose > "${OUTPUT_FILE}" ;;
    deepseek) write_deepseek_compose > "${OUTPUT_FILE}" ;;
    ollama)   write_ollama_compose > "${OUTPUT_FILE}" ;;
esac

if command -v docker >/dev/null 2>&1; then
    docker compose -f "${ROOT_DIR}/docker-compose.yml" -f "${OUTPUT_FILE}" config -q
fi

echo "Generated ${OUTPUT_FILE} for local LLM provider [${PROVIDER}]."
if [[ "$(basename "${OUTPUT_FILE}")" == "docker-compose.override.yml" ]]; then
    echo "Run: docker compose up -d --build"
else
    echo "Run: docker compose -f docker-compose.yml -f $(basename "${OUTPUT_FILE}") up -d --build"
fi
