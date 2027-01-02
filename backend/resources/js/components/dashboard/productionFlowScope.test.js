import { describe, expect, it } from 'vitest';
import { scopeDowntime, scopeFlow, scopeThroughput, scopeWip, scopeYield, yieldPct } from './productionFlowScope';

describe('yieldPct', () => {
    it('is (produced − scrap) ÷ produced, in %', () => {
        expect(yieldPct(200, 10)).toBe(95);
    });

    it('is null with nothing produced', () => {
        expect(yieldPct(0, 5)).toBeNull();
    });

    it('goes below zero with more scrap than output, so it still adds up with the scrap rate', () => {
        // Scrap Reports: 30 ÷ 10 = 300 %.
        expect(yieldPct(10, 30)).toBe(-200);
    });
});

describe('scopeWip', () => {
    const wip = {
        orders: [
            { line_id: 1, status: 'IN_PROGRESS', orders: 2 },
            { line_id: 1, status: 'BLOCKED', orders: 1 },
            { line_id: 2, status: 'IN_PROGRESS', orders: 4 },
        ],
        stages: [
            { line_id: 1, stage: 'Weld', waiting: false, batches: 2, units: 20 },
            { line_id: 2, stage: 'Weld', waiting: false, batches: 1, units: 5 },
            { line_id: 2, stage: 'Paint', waiting: true, batches: 3, units: 9 },
        ],
    };

    it('adds the lines up and merges a stage across them', () => {
        const all = scopeWip(wip, '');
        expect(all.orders).toBe(7);
        expect(all.batches).toBe(6);
        expect(all.byStatus).toEqual({ IN_PROGRESS: 6, BLOCKED: 1 });
        expect(all.stages[0]).toMatchObject({ stage: 'Weld', waiting: false, batches: 3, units: 25 });
    });

    it('keeps one line when filtered', () => {
        const one = scopeWip(wip, '2');
        expect(one.orders).toBe(4);
        expect(one.stages.map((s) => s.stage)).toEqual(['Paint', 'Weld']);
    });
});

describe('scopeYield', () => {
    const data = {
        rows: [
            { line_id: 1, product_type_id: 7, produced_qty: 100, scrap_qty: 5 },
            { line_id: 2, product_type_id: 7, produced_qty: 50, scrap_qty: 10 },
            { line_id: 2, product_type_id: null, produced_qty: 10, scrap_qty: 0 },
        ],
        products: { 7: 'Bolt' },
    };

    it('totals produced and scrap before dividing', () => {
        const all = scopeYield(data, '', (id) => `L${id}`);
        expect(all.pct).toBe(90.6); // 145 / 160
        expect(all.byLine.map((l) => [l.name, l.pct])).toEqual([['L1', 95], ['L2', 83.3]]);
        expect(all.byProduct[0]).toMatchObject({ name: 'Bolt', produced_qty: 150, scrap_qty: 15, pct: 90 });
        expect(all.byProduct[1]).toMatchObject({ product_type_id: null, name: null });
    });

    it('has no yield when nothing was produced', () => {
        expect(scopeYield({ rows: [], products: {} }, '').pct).toBeNull();
    });
});

describe('scopeThroughput', () => {
    const data = {
        shifts: [
            { start: 'a', date: '2026-10-19', hours: 8, current: false },
            { start: 'b', date: '2026-10-19', hours: 8, current: false },
            { start: 'c', date: '2026-10-20', hours: 2, current: true },
        ],
        lines: [
            { line_id: 1, per_shift: [80, 40, 30], outside_shifts: 0 },
            { line_id: 2, per_shift: [0, 40, 10], outside_shifts: 6 },
        ],
    };

    it('averages finished shifts only', () => {
        const all = scopeThroughput(data, '');
        expect(all.bars.map((b) => b.qty)).toEqual([80, 80, 40]);
        expect(all.avgPerShift).toBe(80);
        expect(all.perHour).toBe(10);
        expect(all.outside).toBe(6);
    });

    it('has no average before a shift has finished', () => {
        const running = scopeThroughput({ shifts: [data.shifts[2]], lines: [{ line_id: 1, per_shift: [5], outside_shifts: 0 }] }, '');
        expect(running.avgPerShift).toBeNull();
        expect(running.perHour).toBeNull();
    });
});

describe('scopeDowntime', () => {
    it('sums lines and merges a reason across them, longest first', () => {
        const data = {
            lines: [
                { line_id: 1, total_minutes: 90, loss_minutes: 60, stops: 2, open: 0 },
                { line_id: 2, total_minutes: 30, loss_minutes: 30, stops: 1, open: 1 },
            ],
            reasons: [
                { line_id: 1, reason_id: 3, name: 'Break', kind: 'planned', minutes: 30 },
                { line_id: 1, reason_id: 4, name: 'Jam', kind: 'unplanned', minutes: 60 },
                { line_id: 2, reason_id: 4, name: 'Jam', kind: 'unplanned', minutes: 30 },
            ],
        };
        const all = scopeDowntime(data, '');
        expect(all).toMatchObject({ totalMinutes: 120, lossMinutes: 90, stops: 3, open: 1 });
        expect(all.reasons.map((r) => [r.name, r.minutes])).toEqual([['Jam', 90], ['Break', 30]]);
        expect(scopeDowntime(data, 2).lossMinutes).toBe(30);
    });
});

describe('scopeFlow', () => {
    it('copes with an empty payload', () => {
        const flow = scopeFlow(null, '');
        expect(flow.wip.orders).toBe(0);
        expect(flow.yield.pct).toBeNull();
        expect(flow.throughput.bars).toEqual([]);
        expect(flow.downtime.stops).toBe(0);
    });
});
