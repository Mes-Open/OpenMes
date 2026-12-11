import { describe, expect, it } from 'vitest';
import { buildSummary } from './buildInfo';

describe('buildSummary', () => {
    it('names the version, the commit and the build date when they are known', () => {
        const line = buildSummary('v0.29.3', { commit: '8f90f8206d7f5b2b33668bbed99cc72866777d0a', built_at: '2026-12-11T15:34:33Z' });

        expect(line.startsWith('OpenMES v0.29.3 · commit 8f90f8206d7f5b2b33668bbed99cc72866777d0a · built ')).toBe(true);
    });

    it('is the version alone without them', () => {
        expect(buildSummary('v0.29.3', null)).toBe('OpenMES v0.29.3');
        expect(buildSummary('v0.29.3', { commit: null, built_at: null })).toBe('OpenMES v0.29.3');
    });

    it('keeps the date when only the commit is missing', () => {
        expect(buildSummary('v0.29.3', { commit: null, built_at: '2026-12-11T15:34:33Z' })).toMatch(/^OpenMES v0\.29\.3 · built \S/);
    });
});
