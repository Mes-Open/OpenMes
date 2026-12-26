import { useMemo, useState } from 'react';
import { Button, Checkbox, RadioGroup, TextField } from '@openmes/ui';
import { apiCall } from '../../lib/http';
import { __ } from '../../lib/i18n';
import ModuleFields from '../../components/ModuleFields';
import { moduleFieldInitial, moduleFieldsFor } from '../../lib/moduleFields';

/** Where an installed module hangs its own fields on the key form. */
const FIELDS_HOOK = 'display.settings.api_keys.form.fields';

/** The access that grants picked permissions; the others are ApiTokenScope values. */
const SELECTED = 'selected';

const LEGEND_CLASS = 'block font-mono text-[9.5px] uppercase tracking-[0.08em] text-om-faint mb-[7px]';

/**
 * Creates an API key. Two kinds of credential sit behind one form: a key with
 * selected permissions (/settings/api-keys) and one that acts as the signed-in
 * admin (/settings/api-tokens). The admin only picks what the key may do.
 *
 * `onCreated({ kind, row, plaintext })` gets the new row and its one-time secret.
 */
export default function ApiKeyForm({ scopes, permissions, hooks, initialAccess, onCreated, onFailed, onCancel }) {
    // With no permission to grant (ERP off, no module adding any) that choice
    // would be a dead end, so it is not offered.
    const canSelect = permissions.length > 0;
    const [name, setName] = useState('');
    const [access, setAccess] = useState(initialAccess ?? (canSelect ? SELECTED : 'read-only'));
    const [selected, setSelected] = useState([]);
    const [moduleValues, setModuleValues] = useState(() => moduleFieldInitial(hooks, FIELDS_HOOK));
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);

    const groups = useMemo(() => {
        const byHeading = new Map();
        permissions.forEach((p) => byHeading.set(p.group, [...(byHeading.get(p.group) ?? []), p]));
        return [...byHeading.entries()];
    }, [permissions]);

    const accessOptions = [
        ...(canSelect ? [{
            value: SELECTED,
            label: __('Selected permissions'),
            description: __('Only what you tick below. Not tied to a user account.'),
        }] : []),
        // Least access first; full access is a deliberate choice, not the default.
        ...['read-only', 'full', 'machine-gateway'].flatMap((value) => scopes.filter((s) => s.value === value)),
    ];

    async function submit(e) {
        e.preventDefault();
        const bySelection = access === SELECTED;

        // UX pre-check; the Form Requests are authoritative.
        const local = {};
        if (name.trim() === '') local.name = __('Enter a name for the key.');
        if (bySelection && selected.length === 0) local.permissions = __('Select at least one permission.');
        setErrors(local);
        if (Object.keys(local).length > 0) return;

        setProcessing(true);
        try {
            const res = bySelection
                ? await apiCall('/settings/api-keys', 'POST', { name: name.trim(), scopes: selected, ...moduleValues })
                : await apiCall('/settings/api-tokens', 'POST', { name: name.trim(), scope: access });
            const body = await res.json().catch(() => ({}));
            if (res.status === 422) {
                const errs = body?.errors ?? {};
                setErrors({
                    name: errs.name?.[0],
                    access: errs.scope?.[0],
                    permissions: Object.entries(errs).find(([k]) => k.startsWith('scopes'))?.[1]?.[0],
                    // A module's own fields carry their errors under their own keys.
                    ...Object.fromEntries(moduleFieldsFor(hooks, FIELDS_HOOK)
                        .filter((f) => errs[f.name]?.[0])
                        .map((f) => [f.name, errs[f.name][0]])),
                });
                return;
            }
            if (!res.ok) throw new Error();
            onCreated({ kind: bySelection ? 'key' : 'token', row: body.data, plaintext: body.plaintext_key });
        } catch {
            onFailed();
        } finally {
            setProcessing(false);
        }
    }

    return (
        <form onSubmit={submit} className="mb-6 p-4 border border-om-line rounded-om-sm">
            <TextField
                label={__('Key name')}
                id="api_key_name"
                value={name}
                onChange={setName}
                error={errors.name}
                placeholder={__('e.g. PrestaShop Integration')}
                required
            />

            <div className="mt-5">
                <div className={LEGEND_CLASS}>{__('Access')}</div>
                <RadioGroup
                    horizontal={false}
                    label={__('Access')}
                    value={access}
                    onChange={setAccess}
                    options={accessOptions.map((o) => ({
                        value: o.value,
                        label: (
                            <>
                                {o.label}
                                <span className="block mt-0.5 text-[11.5px] text-om-muted">{o.description}</span>
                            </>
                        ),
                    }))}
                />
                {errors.access && <p role="alert" className="mt-2 text-[11.5px] text-om-blocked">{errors.access}</p>}
            </div>

            {access === SELECTED && (
                <>
                    {groups.map(([heading, items]) => (
                        <fieldset key={heading} className="mt-5 border-t border-om-line pt-4">
                            <legend className="sr-only">{heading}</legend>
                            <div aria-hidden className="text-[13px] font-semibold text-om-ink mb-3">{heading}</div>
                            <div className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                                {items.map((p) => (
                                    <div key={p.value} className="flex flex-col items-start">
                                        <Checkbox
                                            checked={selected.includes(p.value)}
                                            onChange={(on) => setSelected((cur) => (on ? [...cur, p.value] : cur.filter((v) => v !== p.value)))}
                                            label={p.label}
                                            data-scope={p.value}
                                        />
                                        <span className="ml-[27px] mt-0.5 text-[11.5px] text-om-muted">
                                            {p.description && <span className="block">{p.description}</span>}
                                            <code className="font-mono text-[11px] text-om-faint">{p.value}</code>
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </fieldset>
                    ))}
                    {errors.permissions && (
                        <p role="alert" className="mt-3 text-[11.5px] text-om-blocked">{errors.permissions}</p>
                    )}
                    <div className="mt-5">
                        <ModuleFields
                            hooks={hooks}
                            name={FIELDS_HOOK}
                            values={moduleValues}
                            errors={errors}
                            onChange={(field, v) => setModuleValues((cur) => ({ ...cur, [field]: v }))}
                        />
                    </div>
                </>
            )}

            <div className="flex items-center gap-2 mt-5">
                <Button type="submit" variant="accent" loading={processing}>
                    {__('Create')}
                </Button>
                {/* Not while saving: the answer carries the secret, shown once. */}
                <Button type="button" variant="secondary" onClick={onCancel} disabled={processing}>
                    {__('Cancel')}
                </Button>
            </div>
        </form>
    );
}
