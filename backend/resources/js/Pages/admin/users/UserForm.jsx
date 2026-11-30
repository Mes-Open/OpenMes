import { Link, router } from '@inertiajs/react';
import { __ } from '../../../lib/i18n';
import { Button, Checkbox, Dropdown, RadioGroup } from '@openmes/ui';
import { cloneElement, isValidElement, useId, useState } from 'react';
import { nameControl } from '../../../lib/fieldName';
import ModuleFields from '../../../components/ModuleFields';
import useConfirm from '../../../components/useConfirm';

/**
 * Bespoke create/edit form for user accounts. Conditional on `account_type`:
 *  - 'user'        → role select + optional worker profile (crew/wage-group/skills matrix)
 *  - 'workstation' → workstation select (role auto-assigned Operator server-side)
 *
 * The worker profile is either created here (`worker_code` and friends) or an
 * existing HR worker without an account is linked (`worker_id`). An account
 * that already has one shows it with an Unlink action instead of the chooser.
 *
 * `form` is an Inertia useForm() instance. Non-optimistic write-through; the
 * password is confirmed (password + password_confirmation). On edit, leaving
 * password blank keeps the current one.
 */
export default function UserForm({ form, roles = [], workstations = [], crews = [], wageGroups = [], skills = [], grantablePermissions = [], rolePermissions = {}, hooks, isEdit, onSubmit, bare = false, onCancel, linkableWorkers = [], linkedWorker = null, userId = null, currentRole = null, otherRoles = [], roleLocked = false }) {
    const { data, setData, errors, processing } = form;
    const isUser = data.account_type === 'user';
    const { confirm, dialog } = useConfirm();

    // 'create' a new worker profile or 'link' an existing one. Local only —
    // the server tells the two apart by which of worker_code / worker_id is set.
    const [workerMode, setWorkerMode] = useState(() => (data.worker_id ? 'link' : 'create'));
    const chooseWorkerMode = (mode) => {
        setWorkerMode(mode);
        if (mode === 'link') {
            setData((d) => ({ ...d, worker_code: '', worker_phone: '', worker_crew_id: '', worker_wage_group_id: '', skills: [] }));
        } else {
            setData('worker_id', '');
        }
    };

    const unlinkWorker = () => confirm(
        {
            title: __('Unlink the worker profile from this account? The worker record stays in HR.'),
            confirmLabel: __('Unlink worker profile'),
        },
        () => router.delete(`/admin/users/${userId}/worker`, { preserveScroll: true }),
    );

    // Worker profile is optional and only relevant for shop-floor staff, so it
    // starts collapsed to keep the form focused — auto-expanded when editing an
    // account that already has a worker profile.
    const [showWorker, setShowWorker] = useState(() => isEdit && (!!data.worker_code || !!linkedWorker));

    const selectedSkills = new Map((data.skills ?? []).map((s) => [String(s.id), s.level ?? 1]));

    const toggleSkill = (id, on) => {
        const next = new Map(selectedSkills);
        if (on) next.set(String(id), 1);
        else next.delete(String(id));
        setData('skills', [...next].map(([sid, level]) => ({ id: Number(sid), level })));
    };
    // The form sets one role. Left as it was, the account keeps its other ones.
    const keepsOtherRoles = data.role === currentRole;
    const effectiveRoles = isUser ? [data.role, ...(keepsOtherRoles ? otherRoles : [])] : ['Operator'];
    // Per-person quality permissions. One a role already carries is shown ticked
    // and locked — granting it again to the person changes nothing.
    const granted = data.permissions ?? [];
    // The server reports a refused permission under its place in the list ("permissions.0").
    const permissionErrors = [...new Set(Object.entries(errors).filter(([key]) => key.split('.')[0] === 'permissions').map(([, message]) => message))];
    const togglePermission = (key, on) => {
        setData('permissions', on ? [...new Set([...granted, key])] : granted.filter((k) => k !== key));
    };

    const setSkillLevel = (id, level) => {
        const next = new Map(selectedSkills);
        next.set(String(id), Number(level));
        setData('skills', [...next].map(([sid, lvl]) => ({ id: Number(sid), level: lvl })));
    };

    return (
        <form onSubmit={onSubmit} className={bare ? "space-y-5" : "bg-om-card rounded-om-sm shadow-sm p-6 max-w-3xl space-y-5"}>
            {/* Account type */}
            <div>
                {/* A <label> naming a radiogroup names nothing — `for` can't point
                    at a group. The caption is plain text and the group carries it. */}
                <div className="block text-sm font-medium text-om-muted mb-1">{__("Account Type")}</div>
                <RadioGroup
                    label={__('Account Type')}
                    options={[
                        { value: 'user', label: __('Personal user') },
                        { value: 'workstation', label: __('Workstation') },
                    ]}
                    value={data.account_type}
                    onChange={(v) => setData((d) => ({ ...d, account_type: v, ...(v === 'workstation' ? { permissions: [] } : {}) }))}
                />
                {errors.account_type && <p className="mt-1 text-xs text-om-blocked">{errors.account_type}</p>}
            </div>

            <Field label={__("Name")} error={errors.name} required>
                <input type="text" value={data.name} onChange={(e) => setData('name', e.target.value)} className="form-input w-full" />
            </Field>
            <Field label={__("Username")} error={errors.username} required>
                <input type="text" value={data.username} onChange={(e) => setData('username', e.target.value)} className="form-input w-full" />
            </Field>
            <Field label={__("Email")} error={errors.email} required>
                <input type="email" value={data.email} onChange={(e) => setData('email', e.target.value)} className="form-input w-full" />
            </Field>

            <div className="grid grid-cols-2 gap-4">
                <Field label={isEdit ? __("Password (blank = keep)") : __("Password")} error={errors.password} required={!isEdit}>
                    <input type="password" value={data.password} onChange={(e) => setData('password', e.target.value)} className="form-input w-full" autoComplete="new-password" />
                </Field>
                <Field label={__("Confirm Password")}>
                    <input type="password" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} className="form-input w-full" autoComplete="new-password" />
                </Field>
            </div>

            <Checkbox
                checked={!!data.force_password_change}
                onChange={(next) => setData('force_password_change', next)}
                label={__("Require password change at next login")}
            />

            {isUser ? (
                <Field label={__("Role")} error={errors.role} required>
                    <Dropdown
                        options={roles.map((r) => ({ value: String(r), label: r }))}
                        value={data.role == null ? '' : String(data.role)}
                        onChange={(v) => setData('role', v)}
                        placeholder={__("— Select role —")}
                        disabled={roleLocked}
                        className="w-full"
                    />
                    {roleLocked && (
                        <p className="mt-1 text-xs text-om-muted">{__('Only an administrator can change your roles.')}</p>
                    )}
                    {otherRoles.length > 0 && !roleLocked && (
                        <p className="mt-1 text-xs text-om-muted">
                            {keepsOtherRoles
                                ? __('This account also has: :roles. These stay unless you choose a different role.', { roles: otherRoles.join(', ') })
                                : __('Saving replaces all current roles (:roles) with :role.', { roles: [currentRole, ...otherRoles].join(', '), role: data.role })}
                        </p>
                    )}
                </Field>
            ) : (
                <Field label={__("Workstation")} error={errors.workstation_id} required>
                    <Dropdown
                        options={workstations.map((w) => ({ value: String(w.id), label: w.name }))}
                        value={data.workstation_id == null ? '' : String(data.workstation_id)}
                        onChange={(v) => setData('workstation_id', v)}
                        placeholder={__("— Select workstation —")}
                        className="w-full"
                    />
                </Field>
            )}

            {/* Optional worker profile — personal users only, collapsed by default */}
            {isUser && (
                <div className="border border-om-line2 rounded-om-sm">
                    <button
                        type="button"
                        onClick={() => setShowWorker((v) => !v)}
                        className="w-full flex items-center justify-between px-4 py-3 text-sm font-medium text-om-muted hover:bg-om-bg rounded-om-sm"
                    >
                        <span>
                            {__('Worker profile')}{' '}
                            <span className="font-normal text-om-faint">— {__('optional, only for shop-floor staff')}</span>
                        </span>
                        <span className="text-om-faint">{showWorker ? '▲' : '▼'}</span>
                    </button>
                    {showWorker && (
                <div className="border-t border-om-line2 p-4 space-y-4">
                    {linkedWorker ? (
                        <div className="flex flex-wrap items-center gap-3">
                            <p className="text-sm text-om-ink">
                                {__('Linked worker profile')}: <span className="font-medium">{linkedWorker.code} — {linkedWorker.name}</span>
                            </p>
                            <Link href={`/admin/workers/${linkedWorker.id}`} className="text-sm underline text-om-accent">{__('Open in HR')}</Link>
                            <Button type="button" variant="outline" onClick={unlinkWorker}>{__('Unlink worker profile')}</Button>
                        </div>
                    ) : (
                        <div>
                            {/* The section bar above already captions this; the
                                group keeps an aria label of its own. */}
                            <RadioGroup
                                label={__('Worker profile')}
                                options={[
                                    { value: 'create', label: __('Create new profile') },
                                    { value: 'link', label: __('Link existing worker') },
                                ]}
                                value={workerMode}
                                onChange={chooseWorkerMode}
                            />
                        </div>
                    )}
                    {!linkedWorker && workerMode === 'link' ? (
                        <>
                            <p className="text-xs text-om-faint">{__('Only workers without a user account are listed. Linking does not change the worker record.')}</p>
                            {linkableWorkers.length === 0 ? (
                                <p className="text-sm text-om-faint">{__('No workers without an account.')}</p>
                            ) : (
                                <Field label={__('Worker')} error={errors.worker_id}>
                                    <Dropdown
                                        options={linkableWorkers.map((w) => ({ value: String(w.id), label: `${w.code} — ${w.name}` }))}
                                        value={data.worker_id == null ? '' : String(data.worker_id)}
                                        onChange={(v) => setData('worker_id', v)}
                                        placeholder={__('— Select worker —')}
                                        searchable
                                        searchPlaceholder={__('Search…')}
                                        noResultsLabel={__('No workers without an account.')}
                                        className="w-full"
                                    />
                                </Field>
                            )}
                        </>
                    ) : (
                    <>
                    {errors.worker_id && <p className="text-xs text-om-blocked">{errors.worker_id}</p>}
                    <p className="text-xs text-om-faint">{__('Fill in a worker code to link/create a shop-floor worker profile for this account. Leave this collapsed for office/admin accounts.')}</p>
                    <div className="grid grid-cols-2 gap-4">
                        <Field
                            label={__('Worker Code')}
                            error={errors.worker_code}
                            help={__('Unique identifier of the worker profile linked to this account, e.g. W-201. Saving creates the profile with this code (or updates the linked one); no two workers can share a code.')}
                        >
                            <input type="text" value={data.worker_code} onChange={(e) => setData('worker_code', e.target.value)} className="form-input w-full" />
                        </Field>
                        <Field label={__('Phone')} error={errors.worker_phone}>
                            <input type="text" value={data.worker_phone} onChange={(e) => setData('worker_phone', e.target.value)} className="form-input w-full" />
                        </Field>
                        <Field label={__('Crew')}>
                            <Dropdown
                                options={[{ value: '', label: `— ${__('None')} —` }, ...crews.map((c) => ({ value: String(c.id), label: c.name }))]}
                                value={data.worker_crew_id == null ? '' : String(data.worker_crew_id)}
                                onChange={(v) => setData('worker_crew_id', v)}
                                className="w-full"
                            />
                        </Field>
                        <Field label={__('Wage Group')}>
                            <Dropdown
                                options={[{ value: '', label: `— ${__('None')} —` }, ...wageGroups.map((g) => ({ value: String(g.id), label: g.name }))]}
                                value={data.worker_wage_group_id == null ? '' : String(data.worker_wage_group_id)}
                                onChange={(v) => setData('worker_wage_group_id', v)}
                                className="w-full"
                            />
                        </Field>
                    </div>

                    <div>
                        <div className="block text-sm font-medium text-om-muted mb-2">{__('Skills & level (1–5)')}</div>
                        <div className="border border-om-line2 rounded divide-y">
                            {skills.length === 0 && <p className="px-3 py-2 text-sm text-om-faint">{__('No skills defined.')}</p>}
                            {skills.map((skill) => {
                                const id = String(skill.id);
                                const on = selectedSkills.has(id);
                                return (
                                    <div key={skill.id} className="flex items-center gap-3 px-3 py-2">
                                        <Checkbox
                                            checked={on}
                                            onChange={(next) => toggleSkill(skill.id, next)}
                                            label={skill.name}
                                            className="flex-1 min-w-0"
                                        />
                                        {on && (
                                            <Dropdown
                                                options={[1, 2, 3, 4, 5].map((l) => ({ value: String(l), label: String(l) }))}
                                                value={String(selectedSkills.get(id))}
                                                onChange={(v) => setSkillLevel(skill.id, v)}
                                                className="min-w-[64px]"
                                            />
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                    </>
                    )}
                </div>
                    )}
                </div>
            )}

            {/* Personal accounts only: a shared workstation login cannot answer for a quality decision. */}
            {isUser && grantablePermissions.length > 0 && (
                <section className="border border-om-line2 rounded-om-sm p-4 space-y-3">
                    <div>
                        <h2 className="text-sm font-semibold text-om-ink">{__('Quality permissions')}</h2>
                        <p className="text-xs text-om-faint">{__('Granted to this person in addition to their role.')}</p>
                    </div>
                    {grantablePermissions.map((perm) => {
                        const fromRole = effectiveRoles.find((role) => rolePermissions[role]?.includes(perm.key));
                        return (
                            <div key={perm.key}>
                                <Checkbox
                                    checked={!!fromRole || granted.includes(perm.key)}
                                    disabled={!!fromRole}
                                    onChange={(next) => togglePermission(perm.key, next)}
                                    label={__(perm.label)}
                                />
                                <p className="ml-7 text-xs text-om-faint">
                                    {fromRole ? __('Granted by the :role role.', { role: fromRole }) : __(perm.description)}
                                </p>
                            </div>
                        );
                    })}
                    {permissionErrors.map((message) => <p key={message} className="text-xs text-om-blocked">{message}</p>)}
                </section>
            )}

            <ModuleFields
                hooks={hooks}
                name="display.admin.users.form.fields"
                values={data}
                onChange={setData}
                errors={errors}
            />

            <div className={bare ? "sticky -bottom-4 z-10 -mx-[18px] -mb-4 flex items-center gap-3 border-t border-om-line2 bg-om-panel px-[18px] py-[14px]" : "flex items-center gap-3 pt-2"}>
                <Button type="submit" variant="primary" loading={processing} disabled={processing}>
                    {processing ? __('Saving…') : isEdit ? __('Save Changes') : __('Create Account')}
                </Button>
                {onCancel ? <Button type="button" variant="outline" onClick={onCancel}>{__('Cancel')}</Button> : <Link href="/admin/users" className="text-om-muted hover:text-om-ink text-sm">{__('Cancel')}</Link>}
            </div>
            {dialog}
        </form>
    );
}

function Field({ label, error, required, help, children }) {
    const helpId = useId();
    const control = help && isValidElement(children) ? cloneElement(children, { 'aria-describedby': helpId }) : children;
    return (
        <div>
            <div className="block text-sm font-medium text-om-muted mb-1">
                {label} {required && <span className="text-om-blocked">*</span>}
            </div>
            {nameControl(control, label)}
            {help && <p id={helpId} className="mt-1 text-xs text-om-faint">{help}</p>}
            {error && <p className="mt-1 text-xs text-om-blocked">{error}</p>}
        </div>
    );
}
