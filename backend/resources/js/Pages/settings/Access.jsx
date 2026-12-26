import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Button, Checkbox, InlineAlert } from '@openmes/ui';
import AppLayout from '../../layouts/AppLayout';
import { __ } from '../../lib/i18n';

/**
 * Role × tab access matrix. Rows are admin-panel tabs, columns are roles.
 * Backend (TabAccessMiddleware) enforces; this just edits the role permissions.
 * The Admin column is locked to full access (can never be revoked). Geist White.
 */
export default function Access() {
    const { tabs = [], roles = [], matrix = {}, grants = [], grantMatrix = {}, workOrderAbilities = [], workOrderAbilityMatrix = {}, lockedRole = 'Admin' } = usePage().props;

    // form.access = { roleName: [tabKey, ...] }, form.grants = { roleName: [permission, ...] }
    const initial = {};
    const initialGrants = {};
    roles.forEach((role) => {
        initial[role] = role === lockedRole ? tabs.map((t) => t.key) : (matrix[role] ?? []);
        initialGrants[role] = role === lockedRole ? grants.map((g) => g.key) : (grantMatrix[role] ?? []);
    });

    const form = useForm({ access: initial, grants: initialGrants });
    const { data, setData, processing, errors } = form;
    // A rejected save redirects back with errors; show them next to Save so it
    // never fails silently.
    const errorMessages = [...new Set(Object.values(errors))];

    const isChecked = (field, role, key) => role === lockedRole || (data[field][role] ?? []).includes(key);

    const toggle = (field, role, key) => {
        if (role === lockedRole) return;
        const current = data[field][role] ?? [];
        const next = current.includes(key) ? current.filter((k) => k !== key) : [...current, key];
        setData(field, { ...data[field], [role]: next });
    };

    const submit = (e) => {
        e.preventDefault();
        form.post('/settings/access', { preserveScroll: true });
    };

    return (
        <div className="max-w-5xl mx-auto">
            <Head title={__('Tab Access')} />

            <Link href="/settings" className="mb-4 flex items-center gap-2 text-[13px] text-om-muted transition-colors hover:text-om-ink">
                <svg className="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                </svg>
                {__('Settings')}
            </Link>
            <h1 className="mb-1 text-[26px] font-semibold tracking-[-0.02em] text-om-ink">{__('Tab Access')}</h1>
            <p className="mb-2 text-sm text-om-muted">
                {__('Grant each role access to individual admin-panel tabs. The Admin role always has full access.')}
            </p>
            {/* What the matrix does not do (#352): the boundaries admins otherwise assume. */}
            <ul className="mb-6 list-disc space-y-1 pl-5 text-[13px] text-om-muted">
                <li>
                    {__('The tab table covers only the admin panel. The Supervisor and Operator screens come with the role and the tabs do not change them — a supervisor keeps their own customers, import and shift screens even without those tabs here.')}
                </li>
                <li>
                    {__('A tab is not read-only. Whoever has it can do on that page everything their role allows, not only look.')}
                </li>
                <li>
                    {__('Creating and editing orders needs its own permission on top of the Orders tab (listed below the table).')}
                </li>
                <li>
                    {__('The quality permissions in the Quality table work without any tab: they give the operator screen its Inspections view, and with the disposition permission a person decides on lots there. Removing tabs does not restrict them.')}
                </li>
            </ul>

            <form onSubmit={submit} className="overflow-x-auto rounded-om border border-om-line bg-om-card p-5">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b border-om-line2 text-left">
                            <th className="py-2 pr-4 font-mono text-[9px] font-medium uppercase tracking-[0.1em] text-om-faint">
                                {__('Tab')}
                            </th>
                            {roles.map((role) => (
                                <th
                                    key={role}
                                    className="whitespace-nowrap px-3 py-2 text-center font-mono text-[9px] font-medium uppercase tracking-[0.1em] text-om-faint"
                                >
                                    {role}
                                    {role === lockedRole && (
                                        <span className="block text-[9px] font-normal normal-case tracking-normal text-om-faintest">
                                            {__('full')}
                                        </span>
                                    )}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {tabs.map((tab) => (
                            <tr key={tab.key} className="border-b border-om-line2 last:border-0">
                                <td className="py-2.5 pr-4 font-medium text-om-ink">{__(tab.label)}</td>
                                {roles.map((role) => (
                                    <td key={role} className="px-3 py-2.5 text-center">
                                        <span className="inline-flex justify-center">
                                            <Checkbox
                                                checked={isChecked('access', role, tab.key)}
                                                disabled={role === lockedRole}
                                                onChange={() => toggle('access', role, tab.key)}
                                            />
                                        </span>
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>

                {[
                    {
                        group: 'quality',
                        title: __('Quality'),
                        help: __('Who may carry out inbound inspections, and who may decide on the inspected lot. Individual people can also be granted these on their account.'),
                    },
                    {
                        group: 'recipe',
                        title: __('Recipe'),
                        help: __('Who may see the quantities and proportions of materials. Without it a role still runs the order: which material, at which step and from which lot, without the numbers.'),
                    },
                ].map(({ group, title, help }) => {
                    const rows = grants.filter((grant) => (grant.group ?? 'quality') === group);
                    if (rows.length === 0) return null;
                    return (
                        <div key={group}>
                            <h2 className="mt-6 text-sm font-semibold text-om-ink">{title}</h2>
                            <p className="mb-2 text-xs text-om-muted">{help}</p>
                            <table className="w-full text-sm">
                                <tbody>
                                    {rows.map((grant) => (
                                        <tr key={grant.key} className="border-b border-om-line2 last:border-0">
                                            <td className="py-2.5 pr-4">
                                                <span className="font-medium text-om-ink">{__(grant.label)}</span>
                                                <span className="block text-xs text-om-faint">{__(grant.description)}</span>
                                            </td>
                                            {roles.map((role) => (
                                                <td key={role} className="px-3 py-2.5 text-center">
                                                    <span className="inline-flex justify-center">
                                                        <Checkbox
                                                            checked={isChecked('grants', role, grant.key)}
                                                            disabled={role === lockedRole}
                                                            onChange={() => toggle('grants', role, grant.key)}
                                                            aria-label={`${__(grant.label)} — ${role}`}
                                                        />
                                                    </span>
                                                </td>
                                            ))}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    );
                })}

                {workOrderAbilities.length > 0 && (
                    <>
                        <h2 className="mt-6 text-sm font-semibold text-om-ink">{__('Work Orders')}</h2>
                        <p className="mb-2 text-xs text-om-muted">
                            {__('The Orders tab opens the work-order list. Creating and editing orders also needs these permissions, which come with the role (read-only here).')}
                        </p>
                        <table className="w-full text-sm">
                            <tbody>
                                {workOrderAbilities.map((ability) => (
                                    <tr key={ability.key} className="border-b border-om-line2 last:border-0">
                                        <td className="py-2.5 pr-4 font-medium text-om-ink">{__(ability.label)}</td>
                                        {roles.map((role) => {
                                            const held = (workOrderAbilityMatrix[role] ?? []).includes(ability.key);
                                            return (
                                                <td key={role} className="px-3 py-2.5 text-center">
                                                    <span className="inline-flex justify-center">
                                                        <Checkbox
                                                            checked={held}
                                                            disabled
                                                            onChange={() => {}}
                                                            aria-label={`${__(ability.label)} — ${role}`}
                                                        />
                                                    </span>
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </>
                )}

                {errorMessages.length > 0 && (
                    <div className="pt-4">
                        <InlineAlert severity="error" title={__('Could not save changes')}>
                            <ul className="list-disc pl-5">
                                {errorMessages.map((msg) => <li key={msg}>{msg}</li>)}
                            </ul>
                        </InlineAlert>
                    </div>
                )}

                <div className="flex items-center gap-3 pt-4">
                    <Button type="submit" variant="primary" loading={processing}>
                        {processing ? __('Saving…') : __('Save')}
                    </Button>
                    <Link href="/settings" className="text-sm text-om-muted hover:text-om-ink">
                        {__('Cancel')}
                    </Link>
                </div>
            </form>
        </div>
    );
}

Access.layout = (page) => <AppLayout>{page}</AppLayout>;
