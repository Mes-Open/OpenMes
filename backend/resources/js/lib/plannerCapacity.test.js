import { describe, expect, it } from 'vitest';
import { hourlyLanes, weeklyPlacements } from '../../../../packages/ui/src/lib/planner';

// A line's parallel-order limit: the board marks an overlap only when more
// orders than the limit share a moment on the line.
const day = '2026-09-16';
const at = (id, from, to, extra = {}) => ({
    id, line_id: 1, due_date: day, planned_start_at: `${day}T${from}:00`, planned_end_at: `${day}T${to}:00`,
    shift_number: null, end_date: null, end_shift_number: null, placements: [], ...extra,
});
const flagged = (items) => items.filter((i) => i.conflict).map((i) => i.wo.id).sort();

describe('hourly overlap marks honour the line limit', () => {
    it('keeps the old rule at a limit of one', () => {
        const items = hourlyLanes([at(1, '08:00', '10:00'), at(2, '09:00', '11:00')], 1, day).items;
        expect(flagged(items)).toEqual([1, 2]);
        expect(flagged(hourlyLanes([at(1, '08:00', '10:00'), at(2, '09:00', '11:00')], 1, day, [], 1).items)).toEqual([1, 2]);
    });

    it('lets two orders share a line that runs two', () => {
        expect(flagged(hourlyLanes([at(1, '08:00', '10:00'), at(2, '09:00', '11:00')], 1, day, [], 2).items)).toEqual([]);
    });

    it('marks every order that takes part in the moment past the limit', () => {
        // 1 and 2 overlap all morning; 3 joins at 10:00, so 10–11 runs three.
        // 4 starts at 12:00 when 1 and 2 have finished: two at a time, no mark.
        const orders = [at(1, '08:00', '12:00'), at(2, '08:00', '11:00'), at(3, '10:00', '13:00'), at(4, '12:00', '14:00')];
        expect(flagged(hourlyLanes(orders, 1, day, [], 2).items)).toEqual([1, 2, 3]);
    });

    it('does not add up orders that never run together', () => {
        const orders = [at(1, '08:00', '10:00'), at(2, '10:00', '12:00'), at(3, '09:00', '11:00')];
        expect(flagged(hourlyLanes(orders, 1, day, [], 2).items)).toEqual([]);
        expect(flagged(hourlyLanes(orders, 1, day, [], 1).items)).toEqual([1, 2, 3]);
    });

    it('treats a missing or nonsense limit as one', () => {
        const orders = [at(1, '08:00', '10:00'), at(2, '09:00', '11:00')];
        expect(flagged(hourlyLanes(orders, 1, day, [], 0).items)).toEqual([1, 2]);
        expect(flagged(hourlyLanes(orders, 1, day, [], undefined).items)).toEqual([1, 2]);
    });

    it('counts an order with two pieces on the line once', () => {
        // Order 1 has its minute plan 08–12 and an extra shift piece 06–14 on
        // the same line; with order 2 that is two orders, not three pieces.
        const shifts = [{ start_time: '06:00:00', end_time: '14:00:00' }];
        const piece = { id: 9, line_id: 1, due_date: day, shift_number: 1, end_date: day, end_shift_number: 1 };
        const orders = [at(1, '08:00', '12:00', { placements: [piece] }), at(2, '09:00', '11:00')];
        expect(flagged(hourlyLanes(orders, 1, day, shifts, 2).items)).toEqual([]);
        expect(flagged(hourlyLanes(orders, 1, day, shifts, 1).items)).toEqual([1, 1, 2]);
    });

    it('still ignores start-only placeholders', () => {
        const stub = at(3, '09:00', '10:00', { planned_end_at: null });
        expect(flagged(hourlyLanes([at(1, '08:00', '10:00'), at(2, '09:00', '11:00'), stub], 1, day, [], 2).items)).toEqual([]);
    });
});

describe('weekly overlap marks honour the line limit', () => {
    const days = [{ date: day }];
    it('passes the limit down to the daily check', () => {
        const orders = [at(1, '08:00', '12:00'), at(2, '09:00', '11:00'), at(3, '10:00', '13:00')];
        expect(weeklyPlacements(orders, days, 1, 1).items.every((i) => i.conflict)).toBe(true);
        expect(weeklyPlacements(orders, days, 1, 1, [], 3).items.some((i) => i.conflict)).toBe(false);
        expect(weeklyPlacements(orders, days, 1, 1, [], 2).items.every((i) => i.conflict)).toBe(true);
    });
});
