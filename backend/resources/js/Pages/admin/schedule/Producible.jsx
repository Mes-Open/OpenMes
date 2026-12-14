import { useMemo, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Button, Icon } from '@openmes/ui';
import AppLayout from '../../../layouts/AppLayout';
import AppDataTable from '../../../components/AppDataTable';
import PageTrail from '../../../components/PageTrail';
import { __, formatDateTime, formatNumber } from '../../../lib/i18n';

const NAV_LINK = 'inline-flex items-center gap-2 rounded-om-sm border border-om-line px-3 py-2 text-xs font-semibold text-om-ink hover:bg-om-chip';

/** A quantity with its unit, or a dash when there is nothing to work it out from. */
function Quantity({ value, unit, className = '' }) {
    if (value == null) return <span className="text-om-faint">—</span>;

    return (
        <span className={`whitespace-nowrap tabular-nums ${className}`}>
            {formatNumber(value)} <span className="text-[11px] font-normal text-om-muted">{__(unit)}</span>
        </span>
    );
}

/** Why a product has no figure. */
function reasonText(reason) {
    switch (reason) {
        case 'no_process': return __('No active process, so there is no bill of materials to check.');
        case 'deleted_material': return __('A material in its bill of materials has been deleted.');
        case 'only_products': return __('Its bill of materials names only other products.');
        default: return __('No materials in its bill of materials.');
    }
}

/** What stops the next one: the component that runs out first, or why there is no figure. */
const limitText = ({ limited_by: limit, reason }) => (limit ? limit.material_name || limit.material_code || '?' : reasonText(reason));

/** The parts that limit nothing, by name. */
const uncheckedText = ({ unchecked = [] }) => unchecked.map((name) => name ?? __('a deleted product')).join(', ');

function Limit({ row }) {
    const { limited_by: limit, unchecked = [] } = row;
    const unit = limit?.unit_of_measure ? __(limit.unit_of_measure) : '';

    return (
        <div className="text-[12px] text-om-muted">
            <div className={limit ? 'text-[13px] font-medium text-om-ink' : ''}>{limitText(row)}</div>
            {limit && (
                <div>
                    {limit.material_exists
                        ? __(':available :unit left, 1 :product_unit needs :per_unit :unit', {
                            available: formatNumber(limit.available_qty, { maximumFractionDigits: 4 }),
                            per_unit: formatNumber(limit.per_unit_qty, { maximumFractionDigits: 8 }),
                            product_unit: __(row.unit_of_measure),
                            unit,
                        })
                        : __('Not in the stock list')}
                </div>
            )}
            {unchecked.length > 0 && (
                <div className="mt-0.5 font-medium text-om-downtime">{__('Not checked: :products', { products: uncheckedText(row) })}</div>
            )}
        </div>
    );
}

export default function Producible() {
    const { products = [], calculatedAt } = usePage().props;
    const [refreshing, setRefreshing] = useState(false);

    const refresh = () => router.reload({
        only: ['products', 'calculatedAt'],
        onStart: () => setRefreshing(true),
        onFinish: () => setRefreshing(false),
    });

    const columns = useMemo(() => [
        { id: 'code', accessorFn: (r) => r.code ?? '', header: __('Code'), cell: ({ row }) => <span className="font-mono text-om-muted">{row.original.code ?? '—'}</span> },
        { id: 'name', accessorKey: 'name', header: __('Product'), cell: ({ row }) => <span className="font-medium text-om-ink">{row.original.name}</span> },
        {
            // Without a figure last, whichever way it is sorted.
            id: 'from_stock', accessorFn: (r) => r.from_stock ?? undefined, sortUndefined: 'last', header: __('From stock'),
            meta: { align: 'right' },
            cell: ({ row }) => <Quantity value={row.original.from_stock} unit={row.original.unit_of_measure} className="text-om-muted" />,
        },
        {
            id: 'quantity', accessorFn: (r) => r.quantity ?? undefined, sortUndefined: 'last', header: __('After planned orders'),
            meta: { align: 'right' },
            cell: ({ row }) => (
                <Quantity
                    value={row.original.quantity}
                    unit={row.original.unit_of_measure}
                    className={`font-semibold ${row.original.quantity > 0 ? 'text-om-ink' : 'text-om-blocked'}`}
                />
            ),
        },
        {
            id: 'limited_by', accessorFn: (r) => `${limitText(r)} ${uncheckedText(r)}`.trim(), header: __('Runs out first'),
            // A list of choices would split a material by the parts next to it.
            meta: { filter: 'text' },
            cell: ({ row }) => <Limit row={row.original} />,
        },
    ], []);

    const possible = products.filter((p) => p.quantity > 0).length;

    return (
        <>
            <Head title={__('What we can make')} />
            <PageTrail append={[{ label: __('What we can make') }]} />

            <div className="space-y-4 p-4 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <div className="mb-1.5 font-mono text-[10px] uppercase tracking-[0.1em] text-om-faint">
                            {__('Schedule')} · {__('material for :count of :total products', { count: possible, total: products.length })}
                        </div>
                        <h2 className="m-0 text-[24px] font-semibold tracking-[-0.022em] text-om-ink">{__('What we can make')}</h2>
                        <p className="mt-1 max-w-3xl text-sm text-om-muted">
                            {__('How much of each product there is material for. “From stock” uses all available stock, and “After planned orders” what those orders leave. Each product is counted on its own: products can share materials, so the quantities don\'t add up. A part kept as a material counts only as far as it is in stock. A part added as a product is checked only when a material has the same code. Otherwise the row names it.')}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Link href="/admin/schedule" className={NAV_LINK}><Icon name="calendar-range" size={14} />{__('Planner')}</Link>
                        <Link href="/admin/schedule/capacity" className={NAV_LINK}><Icon name="chart-no-axes-combined" size={14} />{__('Capacity')}</Link>
                        <Link href="/admin/schedule/auto" className={NAV_LINK}><Icon name="calendar-cog" size={14} />{__('Automatic scheduling')}</Link>
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-3">
                    <Button variant="outline" size="sm" onClick={refresh} disabled={refreshing} leftIcon={<Icon name="refresh-cw" size={14} />}>
                        {__('Refresh')}
                    </Button>
                    <span role="status" className="text-[12px] text-om-muted">
                        {refreshing ? __('Checking material…') : __('As of :time', { time: formatDateTime(calculatedAt) })}
                    </span>
                </div>

                <AppDataTable
                    data={products}
                    columns={columns}
                    searchable
                    columnToggle
                    paginated
                    pageSize={25}
                    emptyLabel={__('There are no active products yet. Add one under Production → Product Types.')}
                />
            </div>
        </>
    );
}

Producible.layout = (page) => <AppLayout>{page}</AppLayout>;
