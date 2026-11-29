import { Head, router, usePage } from '@inertiajs/react';
import AppLayout from '../../../layouts/AppLayout';
import ResourceFormDrawer, { useResourceDrawer } from '../../../components/ResourceFormDrawer';
import ResourceTable, { ActiveBadge } from '../../../components/ResourceTable';
import { processSegmentFields, processSegmentInitial, segmentTypeLabel } from './fields';
import { __ } from '../../../lib/i18n';

export default function ProcessSegmentsIndex() {
    const { workstationTypeNames = {}, formOptions } = usePage().props;
    const drawer = useResourceDrawer();

    const columns = [
        { key: 'code', label: __('Code'), className: 'font-mono text-om-muted', filter: 'text' },
        { key: 'name', label: __('Name'), className: 'font-medium text-om-ink', link: true },
        { key: 'segment_type', label: __('Type'), className: 'text-om-muted', value: (r) => segmentTypeLabel(r.segment_type), render: (r) => segmentTypeLabel(r.segment_type) },
        { key: 'wstype', label: __('Workstation Type'), className: 'text-om-muted', value: (r) => workstationTypeNames[r.workstation_type_id] ?? '—', render: (r) => workstationTypeNames[r.workstation_type_id] ?? '—' },
        { key: 'required_operators', label: __('Operators'), className: 'text-om-muted' },
        { key: 'is_active', label: __('Status'), value: (r) => __(r.is_active ? 'Active' : 'Inactive'), render: (r) => <ActiveBadge active={r.is_active} /> },
    ];

    const actions = (r) => [
        // A page, not the drawer: the synced row has no instruction or parameters,
        // so a form filled from it would blank both on save.
        { label: __('Edit'), icon: 'edit', href: `/admin/process-segments/${r.id}/edit` },
        {
            label: __('Delete'),
            icon: 'delete',
            variant: 'danger',
            confirm: {
                title: __('Delete process segment ":name"?', { name: r.name }),
                confirmLabel: __('Delete'),
            },
            onClick: () => router.delete(`/admin/process-segments/${r.id}`, { preserveScroll: true }),
        },
    ];

    return (
        <>
            <Head title={__('Process Segments')} />
            <ResourceTable
                shape="process_segments"
                detailHref={(r) => `/admin/process-segments/${r.id}`}
                title={__('Process Segments')}
                createHref="/admin/process-segments/create"
                onCreate={drawer.create}
                createLabel={__('New Segment')}
                columns={columns}
                orderBy="name"
                actions={actions}
                emptyText={__('No process segments yet.')}
            />

            <ResourceFormDrawer
                {...drawer.props}
                action="/admin/process-segments"
                fields={processSegmentFields(formOptions)}
                initial={processSegmentInitial}
                ensure={['formOptions']}
                ready={formOptions !== undefined}
                title={{ create: __('New Process Segment') }}
            />
        </>
    );
}

ProcessSegmentsIndex.layout = (page) => <AppLayout>{page}</AppLayout>;
