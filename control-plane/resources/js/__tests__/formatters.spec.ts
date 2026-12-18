import { describe, expect, it, vi } from 'vitest';
import {
    classifyDiffLines,
    formatIsoTime,
    formatRelativeTime,
    formatTokens,
    shortSha,
} from '../utils/formatters';

describe('formatters', () => {
    it('formats token counts compactly', () => {
        expect(formatTokens(0)).toBe('0');
        expect(formatTokens(850)).toBe('850');
        expect(formatTokens(1000)).toBe('1.0k');
        expect(formatTokens(15340)).toBe('15.3k');
    });

    it('truncates git SHAs to 8 chars and handles nullish values', () => {
        expect(shortSha(null)).toBe('—');
        expect(shortSha(undefined)).toBe('—');
        expect(shortSha('abcdef1234567890')).toBe('abcdef12');
    });

    it('formats ISO timestamps consistently', () => {
        expect(formatIsoTime(null)).toBe('—');
        expect(formatIsoTime('not-a-date')).toBe('not-a-date');
        expect(formatIsoTime('2026-12-18T10:15:30.000Z')).toBe('2026-12-18 10:15:30 UTC');
    });

    it('formats relative times across seconds, minutes, hours, and days', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-18T12:00:00Z'));

        expect(formatRelativeTime(null)).toBe('—');
        expect(formatRelativeTime('2026-12-18T11:59:55Z')).toBe('just now');
        expect(formatRelativeTime('2026-12-18T11:59:20Z')).toBe('40s ago');
        expect(formatRelativeTime('2026-12-18T11:45:00Z')).toBe('15m ago');
        expect(formatRelativeTime('2026-12-18T09:00:00Z')).toBe('3h ago');
        expect(formatRelativeTime('2026-12-16T12:00:00Z')).toBe('2d ago');

        vi.useRealTimers();
    });

    it('classifies unified diff lines accurately', () => {
        const diff = [
            '--- a/pool.php',
            '+++ b/pool.php',
            '@@ -1,3 +1,3 @@',
            ' function pool_max(): int {',
            '-    return 2;',
            '+    return 20;',
        ].join('\n');

        const lines = classifyDiffLines(diff);
        expect(lines.map((l) => l.type)).toEqual([
            'meta',
            'meta',
            'hunk',
            'context',
            'remove',
            'add',
        ]);
        expect(lines[4].lineNumber).toBe(5);
        expect(classifyDiffLines(null)).toEqual([]);
    });
});
