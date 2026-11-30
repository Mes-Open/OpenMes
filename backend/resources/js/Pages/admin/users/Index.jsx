import { Head, router, usePage } from '@inertiajs/react';
import ResourceFormDrawer, { useResourceDrawer } from '../../../components/ResourceFormDrawer';
import CreateUserForm from './CreateDrawer';
import { useEffect } from 'react';
import AppLayout from '../../../layouts/AppLayout';
import ResourceTable from '../../../components/ResourceTable';
import { __ } from '../../../lib/i18n';

export default function UsersIndex({ initiallyCreating = false }) {
    const { userRoles = {}, workstationNames = {}, workerCodes = {}, currentUserId, outOfReach = [], formOptions } = usePage().props;

    const drawer = useResourceDrawer();
    useEffect(() => { if (initiallyCreating) drawer.create(); }, [initiallyCreating]);

    const workerCode = (r) => (r.worker_id != null ? (workerCodes[r.worker_id] ?? '—') : '—');

    const columns = [
        { key: 'name', label: __('Name'), className: 'font-medium text-om-ink', filter: 'text' },
        { key: 'username', label: __('Username'), className: 'font-mono text-om-muted' },
        { key: 'email', label: __('Email'), className: 'text-om-muted' },
        {
            key: 'account_type',
            label: __('Type'),
            value: (r) => (r.account_type === 'workstation' ? __('Workstation') : __('User')),
           
            render: (r) => (
                <span className={`text-xs px-2 py-0.5 rounded font-medium ${r.account_type === 'workstation' ? 'bg-om-chip text-om-ink' : 'bg-om-chip text-om-accent'}`}>
                    {r.account_type === 'workstation' ? __('Workstation') : __('User')}
                </span>
            ),
        },
        {
            key: 'role',
            label: __('Role / Station'),
            className: 'text-om-muted',
            value: (r) => r.account_type === 'workstation'
                ? (workstationNames[r.workstation_id] ?? '—')
                : (userRoles[r.id] ?? '—'),
           
            render: (r) => r.account_type === 'workstation'
                ? (workstationNames[r.workstation_id] ?? '—')
                : (userRoles[r.id] ?? '—'),
        },
        {
            key: 'worker_id',
            label: __('Worker'),
            className: 'font-mono text-om-muted',
            value: workerCode,
            render: workerCode,
        },
        { key: 'last_login_at', filter: 'date', label: __('Last Login'), className: 'text-om-muted', render: (r) => (r.last_login_at ? r.last_login_at.slice(0, 16).replace('T', ' ') : __('never')) },
    ];

    const actions = (r) => {
        if (outOfReach.some((id) => String(id) === String(r.id))) return [];
        const acts = [{ label: __('Edit'), icon: 'edit', href: `/admin/users/${r.id}/edit` }];
        if (String(r.id) !== String(currentUserId)) {
            acts.push({
                label: __('Delete'),
                icon: 'delete',
                variant: 'danger',
                confirm: {
                    title: __('Delete account ":name"?', { name: r.name }),
                    confirmLabel: __('Delete account'),
                },
                onClick: () => router.delete(`/admin/users/${r.id}`, { preserveScroll: true }),
            });
        }
        return acts;
    };

    return (
        <>
            <Head title={__('Users')} />
            <ResourceTable
                shape="users"
                title={__('Users & Accounts')}
                onCreate={drawer.create}
                createLabel={__('New Account')}
                columns={columns}
                orderBy="name"
                actions={actions}
                emptyText={__('No accounts yet.')}
            />
            <ResourceFormDrawer {...drawer.props} width={640} title={{ create: __('New Account') }}
                ensure={['formOptions']} ready={!!formOptions}
                render={({ finish, dismiss }) => <CreateUserForm options={formOptions} finish={finish} dismiss={dismiss} />} />
        </>
    );
}

UsersIndex.layout = (page) => <AppLayout>{page}</AppLayout>;
