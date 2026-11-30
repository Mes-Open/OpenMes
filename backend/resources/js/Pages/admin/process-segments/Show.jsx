import { useMemo } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Badge, Button, Icon } from '@openmes/ui';
import AppDataTable from '../../../components/AppDataTable';
import AppLayout from '../../../layouts/AppLayout';
import PageTrail from '../../../components/PageTrail';
import ResourceFormDrawer, { useResourceDrawer } from '../../../components/ResourceFormDrawer';
import { ActiveBadge } from '../../../components/ResourceTable';
import useConfirm from '../../../components/useConfirm';
import { processSegmentFields, processSegmentInitial, segmentTypeLabel } from './fields';
import { __, formatDate, formatDateTime } from '../../../lib/i18n';

const MICRO_LABEL = 'font-mono text-[9.5px] uppercase tracking-[0.1em] text-om-faint';

function Card({ title, count, subtitle, children, flush = false }) {
    return (
        <section className="min-w-0 overflow-hidden rounded-om border border-om-line bg-om-card">
            <div className="px-5 pt-4 pb-3">
                <h2 className="text-[15px] font-semibold text-om-ink">
                    {title}
                    {count != null && <span className="ml-2 font-mono text-[11px] font-normal text-om-faint">{count}</span>}
                </h2>
                {subtitle && <p className="mt-1 text-[12.5px] text-om-muted">{subtitle}</p>}
            </div>
            <div className={flush ? '' : 'px-5 pb-5'}>{children}</div>
        </section>
    );
}

function Fact({ icon, label, children }) {
    return (
        <div className="flex min-w-0 items-start gap-3 rounded-om border border-om-line bg-om-card px-[18px] py-4">
            <Icon name={icon} size={17} className="mt-0.5 shrink-0 text-om-faint" />
            <div className="min-w-0">
                <dt className={`${MICRO_LABEL} mb-1.5`}>{label}</dt>
                <dd className="text-[14px] font-medium text-om-ink break-words">{children}</dd>
            </div>
        </div>
    );
}

function Row({ label, mono = false, children }) {
    return (
        <div className="flex items-baseline justify-between gap-4 border-t border-om-line2 py-2.5 text-[13px] first:border-t-0 first:pt-0 last:pb-0">
            <dt className={`shrink-0 text-om-muted ${mono ? 'font-mono text-[12px]' : ''}`}>{label}</dt>
            <dd className={`min-w-0 text-right text-om-ink break-words ${mono ? 'font-mono text-[12px]' : ''}`}>{children}</dd>
        </div>
    );
}

const Nothing = () => <p className="text-[13px] text-om-faint">{__('— None —')}</p>;

const paramValue = (v) => (v !== null && typeof v === 'object' ? JSON.stringify(v) : String(v));

export default function ProcessSegmentShow({ segment, usingSteps = [], requiredSkills = [], formOptions }) {
    const { confirm, dialog } = useConfirm();
    const drawer = useResourceDrawer();

    const usageCount = usingSteps.length;
    const parameters = Object.entries(segment.parameters ?? {});

    const handleDelete = () => confirm(
        { title: __('Delete this process segment?'), confirmLabel: __('Delete') },
        () => router.delete(`/admin/process-segments/${segment.id}`),
    );

    const usageColumns = useMemo(() => [
        {
            accessorKey: 'template_name',
            header: __('Template'),
            cell: ({ row: { original: r } }) => (
                <span className="block min-w-0">
                    {r.template_url
                        ? <Link href={r.template_url} className="font-medium text-om-ink hover:underline">{r.template_name}</Link>
                        : <span className="font-medium text-om-ink">{r.template_name ?? '—'}</span>}
                    {r.product_type_name && <span className="block text-[12px] text-om-muted">{r.product_type_name}</span>}
                </span>
            ),
        },
        {
            accessorKey: 'step_number',
            header: __('Step #'),
            meta: { align: 'right' },
            cell: ({ row }) => <span className="font-mono text-om-muted">{row.original.step_number}</span>,
        },
        { accessorKey: 'name', header: __('Step name') },
        {
            accessorKey: 'workstation_name',
            header: __('Workstation'),
            cell: ({ row }) => <span className="text-om-muted">{row.original.workstation_name ?? '—'}</span>,
        },
    ], []);

    return (
        <>
            <Head title={`${__('Process Segment')} — ${segment.name}`} />
            <PageTrail append={segment.name} />

            <div className="w-full px-4 py-5 sm:px-6 sm:py-6">
                <header className="mb-5 flex flex-col justify-between gap-4 xl:flex-row">
                    <div className="min-w-0">
                        <h1 className="text-[26px] font-semibold tracking-[-0.02em] text-om-ink break-words">{segment.name}</h1>
                        <div className="mt-2 flex flex-wrap items-center gap-2">
                            <span className="rounded-[5px] border border-om-line px-2 py-0.5 font-mono text-[10.5px] tracking-[0.08em] text-om-muted">
                                {segment.code}
                            </span>
                            <Badge>{segmentTypeLabel(segment.segment_type)}</Badge>
                            <ActiveBadge active={segment.is_active} />
                        </div>
                        {segment.description && (
                            <p className="mt-3 max-w-3xl text-[13.5px] text-om-muted whitespace-pre-wrap">{segment.description}</p>
                        )}
                    </div>

                    <div className="shrink-0">
                        <div className="flex flex-wrap items-start gap-2 xl:justify-end">
                            <Link
                                href="/admin/process-segments"
                                className="inline-flex items-center justify-center gap-2 rounded-om-sm border border-om-line px-3 py-2 text-[12px] font-semibold text-om-ink transition-colors hover:bg-om-chip"
                            >
                                <Icon name="arrow-left" size={14} />
                                {__('Back')}
                            </Link>
                            <Button size="sm" variant="outline" leftIcon={<Icon name="pencil" size={14} />} onClick={() => drawer.edit(segment)}>
                                {__('Edit')}
                            </Button>
                            <Button
                                size="sm"
                                variant="danger"
                                leftIcon={<Icon name="trash-2" size={14} />}
                                onClick={handleDelete}
                                disabled={usageCount > 0}
                                aria-describedby={usageCount > 0 ? 'segment-delete-blocked' : undefined}
                            >
                                {__('Delete')}
                            </Button>
                        </div>
                        {usageCount > 0 && (
                            <p id="segment-delete-blocked" className="mt-2 text-[12px] text-om-muted xl:text-right">
                                {__('Cannot delete — used by :n template step(s).', { n: usageCount })}
                            </p>
                        )}
                    </div>
                </header>

                <dl className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <Fact icon="factory" label={__('Workstation type')}>{segment.workstation_type_name ?? '—'}</Fact>
                    <Fact icon="clock" label={__('Estimated duration')}>
                        {segment.estimated_duration_minutes != null ? `${segment.estimated_duration_minutes} ${__('min')}` : '—'}
                    </Fact>
                    <Fact icon="users" label={__('Required operators')}>{segment.required_operators}</Fact>
                </dl>

                <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-3">
                    <div className="min-w-0 space-y-4 lg:col-span-2">
                        <Card title={__('Standard instruction')}>
                            {segment.standard_instruction
                                ? <p className="max-w-3xl text-[13.5px] leading-relaxed text-om-ink whitespace-pre-wrap">{segment.standard_instruction}</p>
                                : <Nothing />}
                        </Card>

                        <Card title={__('Usage')} count={usageCount} subtitle={__('Template steps that reference this segment.')} flush>
                            <AppDataTable
                                data={usingSteps}
                                columns={usageColumns}
                                searchable={false}
                                columnToggle={false}
                                paginated={false}
                                bodyMaxHeight="none"
                                emptyLabel={__('Not used by any process template yet.')}
                            />
                        </Card>
                    </div>

                    <div className="min-w-0 space-y-4">
                        <Card title={__('Required skills')}>
                            {requiredSkills.length > 0 ? (
                                <div className="flex flex-wrap gap-1.5">
                                    {requiredSkills.map((skill) => <Badge key={skill.id}>{skill.name}</Badge>)}
                                </div>
                            ) : <Nothing />}
                        </Card>

                        <Card title={__('Parameters')}>
                            {parameters.length > 0 ? (
                                <dl>
                                    {parameters.map(([key, value]) => <Row key={key} label={key} mono>{paramValue(value)}</Row>)}
                                </dl>
                            ) : <Nothing />}
                        </Card>

                        <Card title={__('Details')}>
                            <dl>
                                <Row label={__('Created')}>{formatDate(segment.created_at)}</Row>
                                {segment.created_by_name && <Row label={__('Created by')}>{segment.created_by_name}</Row>}
                                <Row label={__('Updated')}>{formatDateTime(segment.updated_at)}</Row>
                            </dl>
                        </Card>
                    </div>
                </div>
            </div>

            <ResourceFormDrawer
                {...drawer.props}
                action="/admin/process-segments"
                fields={processSegmentFields(formOptions)}
                initial={processSegmentInitial}
                ensure={['formOptions']}
                ready={formOptions !== undefined}
                title={{ edit: __('Edit Process Segment') }}
            />
            {dialog}
        </>
    );
}

ProcessSegmentShow.layout = (page) => <AppLayout>{page}</AppLayout>;
