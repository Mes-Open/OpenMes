// Geist White restyle: light-only v1 — om-* tokens, @openmes/ui controls.
import { useCallback, useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Head, Link, usePage } from '@inertiajs/react';
import { Badge, Button, ConfirmDialog, InlineAlert, useToast } from '@openmes/ui';
import AppLayout from '../../layouts/AppLayout';
import { apiCall, apiGet } from '../../lib/http';
import { __, formatDate, formatDateTime, timeAgo } from '../../lib/i18n';
import ApiKeyForm from './ApiKeyForm';
import { fetchSettled } from './fetchSettled';

/**
 * Settings → API Keys: every key, whatever it may do, in one list.
 *
 * Two kinds of credential sit behind it. A `token` acts as the admin who made
 * it (full, read-only or machine gateway access); a `key` holds selected
 * permissions and belongs to no user. Both are written over fetch on the
 * session guard, so the page works whatever SANCTUM_STATEFUL_DOMAINS says, and
 * stay on the page, so feedback is a toast, not a flash.
 */
const ENDPOINT = { token: '/settings/api-tokens', key: '/settings/api-keys' };

const asRow = (kind) => (row) => ({ ...row, kind, uid: `${kind}-${row.id}` });

export default function ApiTokens() {
    const { tokens = [], appUrl, scopes = [], permissions = [], keyHooks = {} } = usePage().props;
    const toast = useToast();

    // `?scope=machine-gateway` — the OPC UA connection page links here to create
    // the gateway's key, so the form opens with that access already picked.
    const requestedScope = new URLSearchParams(window.location.search).get('scope');
    const requestedAccess = scopes.some((s) => s.value === requestedScope) ? requestedScope : null;

    const [rows, setRows] = useState(() => tokens.map(asRow('token')));
    const [loadState, setLoadState] = useState('loading'); // loading | ready | failed
    const [creating, setCreating] = useState(requestedAccess !== null);
    const [revealed, setRevealed] = useState(null); // { name, secret, scope }
    const [copied, setCopied] = useState(false);
    const [deleting, setDeleting] = useState(null);

    const createButton = useRef(null);
    const revealedAlert = useRef(null);
    const changes = useRef(0); // keys created, switched or deleted on this page

    const loadKeys = useCallback(async () => {
        setLoadState('loading');
        try {
            const keys = await fetchSettled(async () => {
                const res = await apiGet(ENDPOINT.key);
                if (!res.ok) throw new Error();
                const body = await res.json();
                return (Array.isArray(body?.data) ? body.data : []).map(asRow('key'));
            }, () => changes.current);
            setRows((cur) => [...cur.filter((r) => r.kind !== 'key'), ...keys]);
            setLoadState('ready');
        } catch {
            setLoadState('failed');
        }
    }, []);

    useEffect(() => {
        loadKeys();
    }, [loadKeys]);

    // The form that had the focus is gone; the secret is what matters next.
    useEffect(() => {
        if (revealed) revealedAlert.current?.focus();
    }, [revealed]);

    function cancelCreating() {
        flushSync(() => setCreating(false));
        createButton.current?.focus();
    }

    const sorted = [...rows].sort((a, b) => new Date(b.created_at) - new Date(a.created_at));

    function failed() {
        toast({ severity: 'error', title: __('Could not save the key.') });
    }

    function handleCreated({ kind, row, plaintext }) {
        const added = asRow(kind)(row);
        changes.current += 1;
        // The list may have arrived first and already hold the new key.
        setRows((cur) => [added, ...cur.filter((r) => r.uid !== added.uid)]);
        setRevealed({ name: row.name, secret: plaintext, scope: row.scope });
        setCopied(false);
        setCreating(false);
        toast({ severity: 'success', title: __('Key created.') });
    }

    async function toggleActive(row) {
        try {
            const res = await apiCall(`${ENDPOINT.key}/${row.id}/toggle-active`, 'POST');
            if (!res.ok) throw new Error();
            const { data } = await res.json();
            changes.current += 1;
            setRows((cur) => cur.map((r) => (r.uid === row.uid ? { ...r, is_active: data.is_active } : r)));
            toast({ severity: 'success', title: data.is_active ? __('Key activated.') : __('Key deactivated.') });
        } catch {
            failed();
        }
    }

    async function destroy(row) {
        try {
            const res = await apiCall(`${ENDPOINT[row.kind]}/${row.id}`, 'DELETE');
            if (!res.ok) throw new Error();
            changes.current += 1;
            setRows((cur) => cur.filter((r) => r.uid !== row.uid));
            toast({ severity: 'success', title: __('Key deleted.') });
        } catch {
            failed();
        }
    }

    function copy() {
        navigator.clipboard?.writeText(revealed.secret).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        });
    }

    const exampleUrl = appUrl ?? window.location.origin;

    return (
        <div className="max-w-4xl mx-auto">
            <Head title={__('API Keys')} />

            <div className="flex items-center gap-3 mb-6">
                <Link href="/settings" aria-label={__('Settings')} className="text-om-muted hover:text-om-ink transition-colors">
                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden>
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <div className="flex-1">
                    <h1 className="text-[26px] font-semibold tracking-[-0.02em] text-om-ink">{__('API Keys')}</h1>
                    <p className="text-om-muted text-[12.5px] mt-0.5">{__('Give other systems access to OpenMES, each with its own permissions')}</p>
                </div>
                {!creating && (
                    <Button ref={createButton} type="button" variant="accent" onClick={() => setCreating(true)}>
                        {__('Create key')}
                    </Button>
                )}
            </div>

            {revealed && (
                <InlineAlert
                    ref={revealedAlert}
                    tabIndex={-1}
                    severity="warning"
                    title={__('Key created: :name', { name: revealed.name })}
                    className="mb-6 outline-none break-words"
                >
                    <p className="mb-2">{__('Copy this key now — it will not be shown again.')}</p>
                    {revealed.scope === 'machine-gateway' && (
                        <div className="mb-3">
                            <p className="mb-1">
                                {__('Set it as OPENMES_API_TOKEN in the .env file next to docker-compose.yml, then apply it from that folder with the command below. A plain docker compose restart keeps the old key.')}
                            </p>
                            <code className="block bg-om-chip rounded-om-sm px-3 py-2 font-mono text-xs break-all text-om-ink">
                                OPCUA_CONNECTION_ID=&lt;id&gt; docker compose --profile connectivity up -d opcua-gateway
                            </code>
                        </div>
                    )}
                    <div className="flex items-center gap-2">
                        <code className="flex-1 bg-om-chip rounded-om-sm px-3 py-2 font-mono text-[13px] break-all text-om-ink select-all">
                            {revealed.secret}
                        </code>
                        <Button type="button" variant="secondary" onClick={copy} className="flex-shrink-0">
                            {copied ? __('Copied!') : __('Copy')}
                        </Button>
                    </div>
                </InlineAlert>
            )}

            <section className="bg-om-card border border-om-line rounded-om p-6">
                {creating && (
                    <ApiKeyForm
                        scopes={scopes}
                        permissions={permissions}
                        hooks={keyHooks}
                        initialAccess={requestedAccess}
                        onCreated={handleCreated}
                        onFailed={failed}
                        onCancel={cancelCreating}
                    />
                )}

                {loadState === 'failed' && (
                    <InlineAlert severity="error" title={__('Could not load the keys.')} className="mb-4">
                        <button type="button" onClick={loadKeys} className="text-om-accent hover:underline font-medium">
                            {__('Try again')}
                        </button>
                    </InlineAlert>
                )}
                {loadState === 'loading' && rows.length === 0 && (
                    <p className="text-om-muted text-[12.5px] py-4 text-center">{__('Loading…')}</p>
                )}
                {loadState === 'ready' && rows.length === 0 && (
                    <p className="text-om-muted text-[12.5px] py-4 text-center">{__('No API keys yet.')}</p>
                )}

                {rows.length > 0 && (
                    <div className="divide-y divide-om-line">
                        {sorted.map((row) => (
                            <KeyRow
                                key={row.uid}
                                row={row}
                                permissions={permissions}
                                onToggle={() => toggleActive(row)}
                                onDelete={() => setDeleting(row)}
                            />
                        ))}
                    </div>
                )}
                <p className="text-om-muted text-[11.5px] mt-4 pt-3 border-t border-om-line">
                    {__('A key that acts as a user is listed only for that user.')}
                </p>
            </section>

            {deleting && (
                <ConfirmDialog
                    open
                    onClose={() => setDeleting(null)}
                    onConfirm={() => {
                        destroy(deleting);
                        setDeleting(null);
                    }}
                    title={deleting.kind === 'key'
                        ? __("Delete key ':name'? Its webhooks will be deactivated.", { name: deleting.name })
                        : __("Delete key ':name'? Whatever uses it stops working.", { name: deleting.name })}
                    confirmLabel={__('Delete')}
                    cancelLabel={__('Cancel')}
                />
            )}

            <section className="bg-om-card border border-om-line rounded-om p-6 mt-6">
                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-3">{__('How to use')}</h2>
                <p className="text-[12.5px] text-om-muted mb-3">
                    {__('Send the key in the Authorization header of every request. A key with selected permissions opens only the endpoints those permissions cover.')}
                </p>
                <pre className="bg-om-chip text-om-ink font-mono text-[12px] rounded-om-sm p-4 overflow-x-auto">{`Authorization: Bearer <your-key>

# Example — create a work order (full access):
POST ${exampleUrl}/api/v1/work-orders
Content-Type: application/json
Authorization: Bearer <your-key>

{
  "order_no": "PS-0001234",
  "planned_qty": 5,
  "description": "From PrestaShop order #1234"
}`}</pre>
            </section>
        </div>
    );
}

function KeyRow({ row, permissions, onToggle, onDelete }) {
    const isKey = row.kind === 'key';
    const expired = row.expires_at && new Date(row.expires_at) <= new Date();

    return (
        <div className="flex items-start justify-between gap-3 py-3">
            <div className="flex-1 min-w-0">
                <p className="text-[13.5px] font-medium text-om-ink break-words">
                    {row.name}
                    {isKey && <span className="ml-2 font-mono text-[11.5px] text-om-muted">{row.key_prefix}…</span>}
                    {isKey && !row.is_active && <span className="ml-2 text-[11.5px] text-om-muted">{__('Inactive')}</span>}
                </p>
                <div className="flex flex-wrap items-center gap-1 mt-1.5">
                    {isKey ? (
                        <>
                            {(row.scopes ?? []).map((scope) => (
                                <PermissionBadge
                                    key={scope}
                                    scope={scope}
                                    label={permissions.find((p) => p.value === scope)?.label}
                                    inactive={(row.inactive_scopes ?? []).includes(scope)}
                                />
                            ))}
                            {(row.labels ?? []).map((label) => <Badge key={`label-${label}`}>{label}</Badge>)}
                        </>
                    ) : (
                        <>
                            <Badge variant={row.scope === 'full' ? 'outline' : 'neutral'}>{row.scope_label}</Badge>
                            <span className="text-[11.5px] text-om-muted">{__('acts as :name', { name: row.acts_as })}</span>
                        </>
                    )}
                </div>
                <p className="text-[11.5px] text-om-muted mt-1.5">
                    {formatDateTime(row.created_at)}
                    {' · '}
                    {row.last_used_at ? __('Last used :time', { time: timeAgo(row.last_used_at) }) : __('Never used')}
                    {row.expires_at && ' · '}
                    {row.expires_at && (expired
                        ? <span className="text-om-blocked">{__('Key expired :date', { date: formatDate(row.expires_at) })}</span>
                        : __('Expires :date', { date: formatDate(row.expires_at) }))}
                </p>
            </div>
            <div className="flex items-center gap-3 flex-shrink-0">
                {isKey && (
                    <button type="button" onClick={onToggle} className="text-om-accent hover:underline text-[12.5px] font-medium">
                        {row.is_active ? __('Deactivate') : __('Activate')}
                    </button>
                )}
                <button type="button" onClick={onDelete} className="text-om-blocked hover:underline text-[12.5px] font-medium">
                    {__('Delete')}
                </button>
            </div>
        </div>
    );
}

function PermissionBadge({ scope, label, inactive }) {
    if (!inactive) return <Badge title={scope}>{label ?? scope}</Badge>;

    return (
        <Badge title={__('No enabled module provides this permission, so it grants nothing.')}>
            <span className="line-through mr-1.5">{scope}</span>
            {__('not available')}
        </Badge>
    );
}

ApiTokens.layout = (page) => <AppLayout>{page}</AppLayout>;
