export type DiffLineType = 'add' | 'remove' | 'hunk' | 'meta' | 'context';

export interface DiffLine {
    lineNumber: number;
    type: DiffLineType;
    text: string;
}

export function formatRelativeTime(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }

    const timestamp = Date.parse(iso);
    if (Number.isNaN(timestamp)) {
        return iso;
    }

    const diffSeconds = Math.max(0, Math.floor((Date.now() - timestamp) / 1000));
    if (diffSeconds < 10) {
        return 'just now';
    }
    if (diffSeconds < 60) {
        return `${diffSeconds}s ago`;
    }
    const diffMinutes = Math.floor(diffSeconds / 60);
    if (diffMinutes < 60) {
        return `${diffMinutes}m ago`;
    }
    const diffHours = Math.floor(diffMinutes / 60);
    if (diffHours < 24) {
        return `${diffHours}h ago`;
    }
    const diffDays = Math.floor(diffHours / 24);
    return `${diffDays}d ago`;
}

export function formatIsoTime(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return date.toISOString().replace('T', ' ').replace(/\.\d{3}Z$/, ' UTC');
}

export function formatTokens(tokens: number): string {
    if (tokens >= 1000) {
        return `${(tokens / 1000).toFixed(1)}k`;
    }
    return String(tokens);
}

export function shortSha(sha: string | null | undefined): string {
    if (!sha) {
        return '—';
    }
    return sha.slice(0, 8);
}

export function classifyDiffLines(rawDiff: string | null | undefined): DiffLine[] {
    if (!rawDiff) {
        return [];
    }

    return rawDiff.split('\n').map((text, index) => {
        let type: DiffLineType = 'context';

        if (text.startsWith('+++') || text.startsWith('---') || text.startsWith('diff ') || text.startsWith('index ')) {
            type = 'meta';
        } else if (text.startsWith('@@')) {
            type = 'hunk';
        } else if (text.startsWith('+')) {
            type = 'add';
        } else if (text.startsWith('-')) {
            type = 'remove';
        }

        return {
            lineNumber: index + 1,
            type,
            text,
        };
    });
}
