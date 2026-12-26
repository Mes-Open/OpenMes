import { useMemo } from 'react';
import { __, durationLabel, formatDate, formatNumber, formatTime } from '../../lib/i18n';
import { scopeFlow } from './productionFlowScope';

const DASH = '—';
const LIST_LIMIT = 5;
// Bar area of the output-per-shift chart, px.
const PLOT = 96;
// The shift still running: hatched, because its total is not final yet.
const CURRENT_FILL = 'repeating-linear-gradient(135deg, var(--om-accent) 0 6px, color-mix(in srgb, var(--om-accent) 55%, transparent) 6px 10px)';

// Measured quantities keep their decimals (scrap may be 0.25 kg); counts are whole.
const qty = (value) => formatNumber(Number(value) || 0, { maximumFractionDigits: 2 });
const count = (value) => formatNumber(Math.round(Number(value) || 0));
const pct = (value) => (value == null ? DASH : `${formatNumber(value, { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`);

/**
 * "Production flow" dashboard widget (#343): work in progress now, and quality
 * yield, output per shift and downtime over the 30-day window — four numbers
 * read as one set, each with its breakdown. Data: the `productionFlow` prop
 * (ProductionFlowService), narrowed to the dashboard's line filter here.
 */
export default function ProductionFlow({ flow, lineId, lines = [] }) {
    const lineNames = useMemo(() => new Map(lines.map((l) => [String(l.id), l.name])), [lines]);
    const data = useMemo(
        () => scopeFlow(flow, lineId, (id) => lineNames.get(String(id)) ?? __('Line :id', { id })),
        [flow, lineId, lineNames],
    );
    const { wip, yield: yld, throughput, downtime } = data;

    const blocked = (wip.byStatus.BLOCKED ?? 0) + (wip.byStatus.PAUSED ?? 0) + (wip.byStatus.CHANGE_HOLD ?? 0);

    return (
        <div className="bg-om-card border border-om-line rounded-om p-5" data-testid="production-flow">
            <div className="mb-3">
                <h2 className="text-[14px] font-semibold text-om-ink">{__('Production Flow')}</h2>
                <p className="text-xs text-om-muted mt-0.5">
                    {__('Work in progress now; yield, output and downtime over the last 30 days.')}
                </p>
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                <Figure
                    testId="flow-wip"
                    label={__('Work in progress')}
                    value={count(wip.orders)}
                    note={[
                        __(':count batches in progress', { count: count(wip.batches) }),
                        blocked > 0 && __(':count stopped', { count: count(blocked) }),
                    ].filter(Boolean).join(' · ')}
                    hint={__('Orders underway')}
                />
                <Figure
                    testId="flow-yield"
                    label={__('Quality yield')}
                    value={pct(yld.pct)}
                    note={yld.pct == null
                        ? __('No completed batches')
                        : [
                            __(':produced produced · :scrap scrap', { produced: qty(yld.produced), scrap: qty(yld.scrap) }),
                            // Scrap is dated when logged, output when the batch closed: in a
                            // window the two can disagree, and yield then goes below zero.
                            yld.scrap > yld.produced && __('More scrap than completed output'),
                        ].filter(Boolean).join(' · ')}
                    hint={__('(produced − scrap) ÷ produced')}
                />
                <Figure
                    testId="flow-throughput"
                    label={__('Output per shift')}
                    value={throughput.avgPerShift == null ? DASH : qty(throughput.avgPerShift)}
                    note={throughput.perHour == null
                        ? __('No finished shift yet')
                        : __(':qty pcs/h', { qty: formatNumber(throughput.perHour, { maximumFractionDigits: 1 }) })}
                    hint={__('Average of finished shifts')}
                />
                <Figure
                    testId="flow-downtime"
                    label={__('Downtime')}
                    value={durationLabel(downtime.lossMinutes)}
                    note={downtime.stops === 0
                        ? __('No stops')
                        : [
                            __(':count stops', { count: count(downtime.stops) }),
                            downtime.totalMinutes !== downtime.lossMinutes
                                && __(':time incl. planned', { time: durationLabel(downtime.totalMinutes) }),
                        ].filter(Boolean).join(' · ')}
                    hint={__('Lost line time')}
                />
            </div>

            <div className="mt-5 grid grid-cols-1 lg:grid-cols-2 gap-5">
                <Panel title={__('Work in progress by stage')}>
                    <Bars
                        empty={__('No batches in progress')}
                        rows={wip.stages.slice(0, LIST_LIMIT).map((s) => ({
                            key: `${s.waiting}|${s.stage}`,
                            label: s.stage == null
                                ? __('No open step')
                                : s.waiting ? __('Waiting for :step', { step: s.stage }) : s.stage,
                            value: s.batches,
                            text: __(':count batches', { count: count(s.batches) }),
                        }))}
                    />
                </Panel>

                <Panel title={__('Output per shift')}>
                    <ShiftBars throughput={throughput} />
                </Panel>

                <Panel title={__('Quality yield by line and product')}>
                    {yld.byLine.length === 0 ? (
                        <p className="text-sm text-om-faint">{__('No completed batches')}</p>
                    ) : (
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <YieldList title={__('Lines')} rows={yld.byLine} />
                            <YieldList
                                title={__('Products')}
                                rows={yld.byProduct.map((r) => ({ ...r, name: r.name ?? __('No product') }))}
                            />
                        </div>
                    )}
                </Panel>

                <Panel title={__('Downtime by reason')}>
                    <Bars
                        empty={__('No stops')}
                        rows={downtime.reasons.map((r) => ({
                            key: String(r.reason_id ?? 'unclassified'),
                            label: r.name,
                            value: r.minutes,
                            text: durationLabel(r.minutes),
                            muted: r.kind === 'planned',
                        }))}
                    />
                </Panel>
            </div>
        </div>
    );
}

function Figure({ label, value, note, hint, testId }) {
    return (
        <div className="p-3 rounded-om-sm border border-om-line bg-om-panel" data-testid={testId} title={hint}>
            <p className="mb-1 font-mono text-[9.5px] uppercase tracking-[0.08em] text-om-faint">{label}</p>
            <p className="font-mono text-[22px] font-medium tracking-[-0.02em] text-om-ink">{value}</p>
            {note && <p className="text-[11px] text-om-muted mt-1">{note}</p>}
            {hint && <p className="text-[11px] text-om-faint">{hint}</p>}
        </div>
    );
}

function Panel({ title, children }) {
    return (
        <div className="min-w-0">
            <h3 className="mb-2 font-mono text-[9.5px] uppercase tracking-[0.08em] text-om-faint">{title}</h3>
            {children}
        </div>
    );
}

function Bars({ rows, empty }) {
    if (rows.length === 0) return <p className="text-sm text-om-faint">{empty}</p>;
    const max = Math.max(...rows.map((r) => r.value), 1);
    return (
        <ul className="space-y-2">
            {rows.map((r) => (
                <li key={r.key} className="flex items-center gap-2 text-xs">
                    <span className="w-40 shrink-0 truncate text-[12.5px] text-om-ink" title={r.label}>{r.label}</span>
                    <span className="h-[7px] flex-1 overflow-hidden rounded-[20px] bg-om-chip">
                        <span
                            className={`block h-[7px] rounded-[20px] ${r.muted ? 'bg-om-faintest' : 'bg-om-accent'}`}
                            style={{ width: `${(r.value / max) * 100}%` }}
                        />
                    </span>
                    <span className="w-20 shrink-0 text-right font-mono text-[12px] text-om-muted">{r.text}</span>
                </li>
            ))}
        </ul>
    );
}

function YieldList({ title, rows }) {
    return (
        <div className="min-w-0">
            <p className="mb-1 text-[12px] font-medium text-om-muted">{title}</p>
            <ul className="divide-y divide-om-line2">
                {rows.slice(0, LIST_LIMIT).map((r) => (
                    <li key={r.line_id ?? r.product_type_id ?? 'none'} className="flex items-center justify-between gap-2 py-1.5 text-[12.5px]">
                        <span className="truncate text-om-ink" title={r.name}>{r.name}</span>
                        <span className="shrink-0 font-mono text-om-muted">
                            {pct(r.pct)} <span className="text-om-faint">· {qty(r.produced_qty)}</span>
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function ShiftBars({ throughput }) {
    const { bars, outside } = throughput;
    const outsideNote = outside !== 0 && (
        <p className="mt-1 text-[11px] text-om-muted" data-testid="flow-outside-shifts">
            {__(':qty produced outside scheduled shifts', { qty: qty(outside) })}
        </p>
    );
    // No bar to draw — say why, and still show output no shift covered.
    if (bars.length === 0 || (bars.every((b) => b.qty === 0) && outside === 0)) {
        return (
            <div>
                <p className="text-sm text-om-faint">
                    {bars.length === 0 ? __('No shifts in the window') : __('No output recorded in these shifts')}
                </p>
                {outsideNote}
            </div>
        );
    }

    const peak = Math.max(...bars.map((b) => b.qty), 1);
    const label = bars
        .map((b) => `${formatDate(b.date)} ${formatTime(b.start)}: ${qty(b.qty)}`)
        .join(', ');

    return (
        <div>
            <div
                role="img"
                aria-label={`${__('Output per shift')}: ${label}`}
                className="flex items-end gap-px border-b border-om-line"
                style={{ height: PLOT }}
                data-testid="flow-shift-bars"
            >
                {bars.map((b, i) => (
                    <div
                        // Overlapping shifts may start together.
                        key={`${b.start}|${i}`}
                        className="min-w-[2px] flex-1 rounded-t-[2px]"
                        title={`${formatDate(b.date)} ${formatTime(b.start)}${b.name ? ` · ${b.name}` : ''}: ${qty(b.qty)}`}
                        style={{
                            height: b.qty > 0 ? Math.max((b.qty / peak) * PLOT, 2) : 0,
                            background: b.current ? CURRENT_FILL : 'var(--om-accent)',
                        }}
                    />
                ))}
            </div>
            <div className="mt-1 flex justify-between font-mono text-[11px] text-om-faint">
                <span>{formatDate(bars[0].date)}</span>
                <span>{formatDate(bars[bars.length - 1].date)}</span>
            </div>
            {outsideNote}
        </div>
    );
}
