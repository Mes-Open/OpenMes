/**
 * Narrows the "Production flow" payload (App\Services\Dashboard\ProductionFlowService)
 * to the dashboard's line filter and adds it up. Every row the server sends
 * carries its line_id, so switching the line needs no request.
 *
 * Definitions follow the server's: yield is quality yield, (produced − scrap)
 * ÷ produced, and the shift average and pcs/h count finished shifts only, since
 * the running one is not over yet.
 */

const sameLine = (lineId) => (row) => !lineId || String(row.line_id) === String(lineId);

const round = (value, digits = 2) => {
    const f = 10 ** digits;
    return Math.round(value * f) / f;
};

/**
 * Quality yield in %, or null with nothing produced. Not clamped: with more
 * scrap than output in the window it goes below 0, so yield + the Scrap
 * Reports rate still make 100 %.
 */
export function yieldPct(produced, scrap) {
    const p = Number(produced) || 0;
    if (p <= 0) return null;
    return round(((p - (Number(scrap) || 0)) / p) * 100, 1);
}

function sumBy(rows, key) {
    return rows.reduce((total, row) => total + (Number(row[key]) || 0), 0);
}

/** Group rows by `keyOf`, summing `fields`. */
function groupSum(rows, keyOf, fields, seed = () => ({})) {
    const map = new Map();
    rows.forEach((row) => {
        const key = keyOf(row);
        if (!map.has(key)) map.set(key, { ...seed(row), ...Object.fromEntries(fields.map((f) => [f, 0])) });
        const acc = map.get(key);
        fields.forEach((f) => { acc[f] += Number(row[f]) || 0; });
    });
    return [...map.values()];
}

export function scopeWip(wip, lineId) {
    const orders = (wip?.orders ?? []).filter(sameLine(lineId));
    const stages = groupSum(
        (wip?.stages ?? []).filter(sameLine(lineId)),
        (s) => `${s.waiting ? 'w' : 'a'}|${s.stage ?? ''}`,
        ['batches', 'units'],
        (s) => ({ stage: s.stage, waiting: Boolean(s.waiting) }),
    // Most batches first; on a tie, a step being worked on before one waited for.
    ).sort((a, b) => b.batches - a.batches || Number(a.waiting) - Number(b.waiting) || String(a.stage ?? '').localeCompare(String(b.stage ?? '')));

    const byStatus = {};
    orders.forEach((o) => { byStatus[o.status] = (byStatus[o.status] ?? 0) + (Number(o.orders) || 0); });

    return {
        orders: sumBy(orders, 'orders'),
        byStatus,
        batches: sumBy(stages, 'batches'),
        units: round(sumBy(stages, 'units')),
        stages: stages.map((s) => ({ ...s, units: round(s.units) })),
    };
}

export function scopeYield(data, lineId, lineName = (id) => `#${id}`) {
    const rows = (data?.rows ?? []).filter(sameLine(lineId));
    const products = data?.products ?? {};
    const produced = sumBy(rows, 'produced_qty');
    const scrap = sumBy(rows, 'scrap_qty');

    const withPct = (r) => ({ ...r, produced_qty: round(r.produced_qty), scrap_qty: round(r.scrap_qty), pct: yieldPct(r.produced_qty, r.scrap_qty) });
    // Most produced first: the rows that weigh most in the total.
    const order = (a, b) => b.produced_qty - a.produced_qty || b.scrap_qty - a.scrap_qty;

    const byLine = groupSum(rows, (r) => r.line_id, ['produced_qty', 'scrap_qty'], (r) => ({ line_id: r.line_id, name: lineName(r.line_id) }))
        .map(withPct)
        .sort(order);
    const byProduct = groupSum(rows, (r) => r.product_type_id ?? '', ['produced_qty', 'scrap_qty'], (r) => ({
        product_type_id: r.product_type_id ?? null,
        name: r.product_type_id != null ? (products[r.product_type_id] ?? `#${r.product_type_id}`) : null,
    }))
        .map(withPct)
        .sort(order);

    return { pct: yieldPct(produced, scrap), produced: round(produced), scrap: round(scrap), byLine, byProduct };
}

export function scopeThroughput(data, lineId) {
    const shifts = data?.shifts ?? [];
    const lines = (data?.lines ?? []).filter(sameLine(lineId));

    const bars = shifts.map((shift, i) => ({ ...shift, qty: round(lines.reduce((t, l) => t + (Number(l.per_shift?.[i]) || 0), 0)) }));
    const done = bars.filter((b) => !b.current);
    const doneQty = sumBy(done, 'qty');
    const doneHours = sumBy(done, 'hours');

    return {
        bars,
        total: round(sumBy(bars, 'qty')),
        avgPerShift: done.length > 0 ? round(doneQty / done.length, 1) : null,
        perHour: doneHours > 0 ? round(doneQty / doneHours, 1) : null,
        outside: round(sumBy(lines, 'outside_shifts')),
    };
}

export function scopeDowntime(data, lineId, limit = 4) {
    const lines = (data?.lines ?? []).filter(sameLine(lineId));
    const reasons = groupSum(
        (data?.reasons ?? []).filter(sameLine(lineId)),
        (r) => `${r.reason_id ?? ''}`,
        ['minutes'],
        (r) => ({ reason_id: r.reason_id ?? null, name: r.name, kind: r.kind }),
    ).sort((a, b) => b.minutes - a.minutes || String(a.name).localeCompare(String(b.name)));

    return {
        totalMinutes: sumBy(lines, 'total_minutes'),
        lossMinutes: sumBy(lines, 'loss_minutes'),
        stops: sumBy(lines, 'stops'),
        open: sumBy(lines, 'open'),
        reasons: reasons.slice(0, limit),
    };
}

/** The whole widget for one line, or all lines with an empty `lineId`. */
export function scopeFlow(flow, lineId, lineName) {
    return {
        wip: scopeWip(flow?.wip, lineId),
        yield: scopeYield(flow?.yield, lineId, lineName),
        throughput: scopeThroughput(flow?.throughput, lineId),
        downtime: scopeDowntime(flow?.downtime, lineId),
    };
}
