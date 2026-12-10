import { beforeAll, describe, expect, it } from 'vitest';
import { loadLocale } from '../../../lib/i18n';
import { finishedStepTime, formatEstimate, formatStepTime, stepSeconds } from './stepTime';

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

describe('finishedStepTime', () => {
    beforeAll(() => loadLocale('en'));

    it('is null until the step has a duration', () => {
        expect(finishedStepTime({ started_at: START, completed_at: null, duration_minutes: null }, 5)).toBeNull();
    });

    it('reads a seconds-long step in seconds, not "0 min"', () => {
        expect(finishedStepTime({ ...after(7), duration_minutes: 0 }, 5)).toEqual({ label: '7 s / est. 5 min', overTime: false });
    });

    it('flags a step that ran past its estimate by seconds', () => {
        expect(finishedStepTime({ ...after(301), duration_minutes: 5 }, 5)).toEqual({ label: '5 min 1 s / est. 5 min', overTime: true });
    });

    it('falls back to the stored minutes without timestamps', () => {
        expect(finishedStepTime({ duration_minutes: 6 }, 5)).toEqual({ label: '6 min / est. 5 min', overTime: true });
    });

    it('treats a missing or zero estimate as none', () => {
        expect(finishedStepTime({ ...after(7), duration_minutes: 0 }, null)).toEqual({ label: '7 s', overTime: false });
        expect(finishedStepTime({ ...after(7), duration_minutes: 0 }, 0)).toEqual({ label: '7 s', overTime: false });
    });
});

describe('formatEstimate', () => {
    beforeAll(() => loadLocale('en'));

    it('reads in the same units as the step time', () => {
        expect(formatEstimate(5)).toBe('est. 5 min');
        expect(formatEstimate(65)).toBe('est. 1 h 5 min');
        expect(formatEstimate(1.5)).toBe('est. 1 min 30 s');
    });
});
