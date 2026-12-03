import { beforeAll, describe, expect, it } from 'vitest';
import { loadLocale } from '../../../lib/i18n';
import { formatStepTime, stepSeconds } from './stepTime';

const START = '2026-12-03T08:40:00.000000Z';
const after = (s) => ({ started_at: START, completed_at: new Date(Date.parse(START) + s * 1000).toISOString() });

describe('stepSeconds', () => {
    it('reads the seconds between start and completion', () => {
        expect(stepSeconds(after(5))).toBe(5);
        expect(stepSeconds(after(192))).toBe(192);
    });

    it('reads naive live-sync timestamps as UTC', () => {
        expect(stepSeconds({ started_at: '2026-12-03 08:40:00', completed_at: '2026-12-03 08:40:07' })).toBe(7);
    });

    it('is null when the step has not finished or a timestamp is unreadable', () => {
        expect(stepSeconds({ started_at: START, completed_at: null })).toBeNull();
        expect(stepSeconds({ started_at: null, completed_at: START })).toBeNull();
        expect(stepSeconds({ started_at: 'not a date', completed_at: START })).toBeNull();
        expect(stepSeconds(after(-5))).toBeNull();
    });
});

describe('formatStepTime', () => {
    beforeAll(() => loadLocale('en'));

    it.each([
        [0, '0 s'],
        [5, '5 s'],
        [59, '59 s'],
        [60, '1 min'],
        [192, '3 min 12 s'],
        [3599, '59 min 59 s'],
        [3600, '1 h'],
        [3900, '1 h 5 min'],
    ])('%i s reads "%s"', (seconds, text) => {
        expect(formatStepTime(seconds)).toBe(text);
    });
});
