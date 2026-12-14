// Geist White restyle: light-only v1 — om-* tokens, @openmes/ui controls.
import { useEffect, useId, useRef, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Button, Checkbox, Dropdown, InlineAlert, Switch, Tabs } from '@openmes/ui';
import AppLayout from '../../layouts/AppLayout';
import { buildSummary } from '../../lib/buildInfo';
import useConfirm from '../../components/useConfirm';
import { useToast } from '@openmes/ui';
import { __, formatNumber } from '../../lib/i18n';
import { Hook } from '../../lib/hooks';

const SYSTEM_TABS_HOOK = 'display.settings.system.tabs';

const CARD_CLASS = 'bg-om-card border border-om-line rounded-om p-6';
const LABEL_CLASS = 'block font-mono text-[9.5px] uppercase tracking-[0.08em] text-om-faint mb-[7px]';
const HELP_CLASS = 'text-om-muted text-[12.5px]';
const ERROR_CLASS = 'text-[11.5px] text-om-blocked mt-1';
const INPUT_BASE =
    'bg-om-bg border border-om-line rounded-om-sm px-3 py-2.5 text-[13px] text-om-ink outline-none placeholder:text-om-faint focus:border-om-accent focus:ring-[3px] focus:ring-[rgba(234,90,43,.12)]';

/**
 * A setting switched on or off: the switch, its name and what it does. The name
 * and the help are the switch's own <label>, so clicking the words flips it too
 * and a screen reader announces what it switches; every row on the page gets the
 * same alignment and spacing.
 */
function SwitchRow({ checked, onChange, label, help, disabled = false }) {
    const id = useId();
    return (
        <div className="flex items-start gap-3">
            <Switch
                id={id}
                checked={!!checked}
                onChange={onChange}
                disabled={disabled}
                aria-describedby={help ? `${id}-help` : undefined}
            />
            <label htmlFor={id} className={`min-w-0 pt-[2px] ${disabled ? 'cursor-not-allowed' : 'cursor-pointer'}`}>
                <span className="block text-[13px] font-medium text-om-ink">{label}</span>
                {help && <span id={`${id}-help`} className={`block mt-0.5 ${HELP_CLASS}`}>{help}</span>}
            </label>
        </div>
    );
}

function SelectCard({ value, current, onChange, label, desc, disabled }) {
    const isSelected = value === current;
    return (
        <div
            onClick={() => !disabled && onChange(value)}
            className={`flex flex-col gap-1 border rounded-om-sm p-3 transition-colors
                ${disabled ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer'}
                ${isSelected ? 'border-om-accent bg-[rgba(234,90,43,.06)]' : 'border-om-line hover:border-om-faint'}`}
        >
            <span className="font-medium text-[13px] text-om-ink">{label}</span>
            {desc && <span className="text-[11.5px] text-om-muted">{desc}</span>}
        </div>
    );
}

/**
 * Region + zone pair rather than one 400-entry menu: Dropdown has no type-ahead,
 * so scrolling every IANA identifier to reach "America/Argentina/Buenos_Aires"
 * is the difference between a usable control and an unusable one. The form still
 * holds one value — the full identifier.
 */
function TimezonePicker({ groups, value, onChange }) {
    const regions = Object.keys(groups);
    // "Europe/Warsaw" -> "Europe"; "UTC" is grouped under "Other" server-side.
    const regionOf = (tz) => (tz && tz.includes('/') ? tz.split('/')[0] : 'Other');
    const [region, setRegion] = useState(() => regionOf(value));
    const zones = groups[region] ?? [];

    // Picking a region moves the selection to that region's first zone, so the
    // two controls never disagree about what is saved.
    const changeRegion = (next) => {
        setRegion(next);
        const first = (groups[next] ?? [])[0];
        if (first && regionOf(value) !== next) onChange(first);
    };

    return (
        <div className="flex flex-wrap gap-2">
            <Dropdown
                options={regions.map((r) => ({ value: r, label: r }))}
                value={region}
                onChange={changeRegion}
                aria-label={__('Region')}
                className="w-full max-w-[12rem]"
            />
            <Dropdown
                options={zones.map((tz) => ({ value: tz, label: tz.includes('/') ? tz.slice(tz.indexOf('/') + 1).replace(/_/g, ' ') : tz }))}
                value={zones.includes(value) ? value : ''}
                placeholder={__('Select timezone')}
                onChange={onChange}
                aria-label={__('Timezone')}
                className="w-full max-w-xs"
            />
        </div>
    );
}

/**
 * Usage reporting, stated plainly and shown rather than described.
 *
 * The promise — software only, never the customer's data — is the same
 * sentence the installer shows and the same one the tests enforce. The
 * "show me" button fetches the real payload from the same builder the
 * scheduled job uses, so an admin who does not believe the paragraph can read
 * the bytes instead. For an open-source project that is the difference between
 * telemetry people tolerate and telemetry they resent.
 */
function TelemetryCard({ enabled, onChange, lastSentAt }) {
    const [payload, setPayload] = useState(null);
    const [loading, setLoading] = useState(false);

    const reveal = async () => {
        if (payload) {
            setPayload(null);

            return;
        }

        setLoading(true);
        try {
            const res = await fetch('/settings/telemetry/preview', { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            setPayload(JSON.stringify(await res.json(), null, 2));
        } catch {
            setPayload(__('The preview could not be loaded.'));
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className={CARD_CLASS}>
            <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Usage reporting')}</h2>
            <p className={`${HELP_CLASS} mb-4`}>
                {__('OpenMES sends information about the software — versions, which features are switched on, rough size bands, and where errors occur (class, file and line). It never sends anything you entered into OpenMES: no material or product codes, no lot numbers, no order data, no recipes, no personal data, and no error message text.')}
            </p>

            <SwitchRow
                checked={enabled}
                onChange={onChange}
                label={__('Send usage reports')}
                help={__('Helps us see which features are used and which releases break, so problems are found without waiting for someone to report them. Can also be switched off before startup with OPENMES_TELEMETRY=false.')}
            />

            <div className="mt-4 flex flex-wrap items-center gap-3">
                <Button type="button" variant="secondary" onClick={reveal} loading={loading}>
                    {payload ? __('Hide the report') : __('Show exactly what is sent')}
                </Button>
                <Link
                    href="/settings/telemetry/reset-id"
                    method="post"
                    as="button"
                    type="button"
                    className="text-[12.5px] text-om-muted hover:text-om-ink underline"
                >
                    {__('Reset installation ID')}
                </Link>
                <span className={HELP_CLASS}>
                    {lastSentAt ? `${__('Last sent')}: ${lastSentAt}` : __('Nothing has been sent yet.')}
                </span>
            </div>

            {payload && (
                <pre className="mt-3 max-h-80 overflow-auto rounded-om-sm border border-om-line2 bg-om-panel p-3 text-[11.5px] text-om-ink">
                    {payload}
                </pre>
            )}
        </div>
    );
}

const pct = (value) => formatNumber(value, { minimumFractionDigits: 1, maximumFractionDigits: 1 });

/**
 * Plant quality targets. Saves through its own route, so it sits outside the
 * main form: the system Save never posts these fields, and saving the targets
 * never posts (or is blocked by) the rest of the tab.
 */
function ProductionTargetsCard({ targets }) {
    const accessibleTabs = usePage().props?.auth?.user?.accessibleTabs ?? [];
    const canSeeLines = accessibleTabs.includes('production');

    const { data, setData, post, processing, errors } = useForm({
        // One decimal, so the inputs read "2.0" / "95.0" rather than "2" / "95".
        max_scrap_rate_pct: Number(targets.max_scrap_rate_pct ?? 2).toFixed(1),
        min_fpy_pct: Number(targets.min_fpy_pct ?? 95).toFixed(1),
    });

    const submit = (e) => {
        e.preventDefault();
        post('/settings/production-targets', { preserveScroll: true });
    };

    const fpyStatus = !targets.quality_enabled
        ? __('Quality module is disabled — first-pass yield is not calculated.')
        : targets.current_shift_fpy == null
            ? __('No quality checks this shift')
            : __('Current shift: :value%', { value: pct(targets.current_shift_fpy) });

    return (
        <form onSubmit={submit} className={CARD_CLASS} aria-labelledby="production-targets-heading" noValidate>
            <h2 id="production-targets-heading" className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">
                {__('Production targets')}
            </h2>
            <p className={`${HELP_CLASS} mb-4`}>
                {__('Targets each shift is measured against on the dashboard.')}
            </p>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label className={LABEL_CLASS} htmlFor="max_scrap_rate_pct">{__('Max scrap rate (%)')}</label>
                    <input
                        type="number"
                        id="max_scrap_rate_pct"
                        value={data.max_scrap_rate_pct}
                        onChange={(e) => setData('max_scrap_rate_pct', e.target.value)}
                        className={`${INPUT_BASE} w-32`}
                        min={0}
                        max={100}
                        step="0.1"
                        inputMode="decimal"
                        aria-invalid={errors.max_scrap_rate_pct ? 'true' : undefined}
                    />
                    {errors.max_scrap_rate_pct && <p className={ERROR_CLASS}>{errors.max_scrap_rate_pct}</p>}
                </div>
                <div>
                    <label className={LABEL_CLASS} htmlFor="min_fpy_pct">{__('Min first-pass yield (%)')}</label>
                    <input
                        type="number"
                        id="min_fpy_pct"
                        value={data.min_fpy_pct}
                        onChange={(e) => setData('min_fpy_pct', e.target.value)}
                        className={`${INPUT_BASE} w-32`}
                        min={0}
                        max={100}
                        step="0.1"
                        inputMode="decimal"
                        aria-invalid={errors.min_fpy_pct ? 'true' : undefined}
                    />
                    {errors.min_fpy_pct && <p className={ERROR_CLASS}>{errors.min_fpy_pct}</p>}
                    <p className={`${HELP_CLASS} mt-2`} data-testid="current-shift-fpy">{fpyStatus}</p>
                </div>
            </div>

            <div className="mt-4 rounded-om-sm border border-om-line2 bg-om-panel p-3">
                <p className={HELP_CLASS}>
                    {__("The OEE target comes from each line's planning efficiency (100% = not set, 85% is used).")}{' '}
                    {canSeeLines && (
                        <Link href="/admin/lines" className="text-om-accent hover:underline font-medium">
                            {__('Line settings')}
                        </Link>
                    )}
                </p>
                <p className="mt-1 text-[13px] text-om-ink" data-testid="plant-oee-target">
                    {__('Plant OEE target this shift: :value%', { value: pct(targets.plant_oee_target) })}
                </p>
            </div>

            <div className="mt-4 flex justify-end">
                <Button type="submit" variant="accent" loading={processing}>
                    {__('Save targets')}
                </Button>
            </div>
        </form>
    );
}

export default function System() {
    const toast = useToast();
    const { settings, availableLocales, timezones = {}, currencies = [], appUrl, modules = [], backups,
        demoDatasets = [], loadedDemoDataset = null, hooks = {}, productionTargets = null, appVersion, appBuild } = usePage().props;

    // Tabs an installed module adds (display.settings.system.tabs): one per
    // contribution, keyed `ext-<slot>` so it is linkable as ?tab=ext-<slot>.
    // The module's component saves through its own route, so these panels sit
    // outside the core form and carry no core Save button.
    const extTabs = (hooks[SYSTEM_TABS_HOOK] ?? [])
        .filter((c) => c.slot)
        .map((c) => ({ value: `ext-${c.slot}`, label: c.title ? __(c.title) : c.slot, contribution: c }));
    const activeExtTab = (t) => extTabs.find((e) => e.value === t);

    // The sidebar links each panel directly (/settings/system?tab=security), so
    // the opening panel comes from the URL rather than always being General.
    const TABS = ['general', 'production', 'schedule', 'security', 'modules', 'data', ...extTabs.map((e) => e.value)];
    const requestedTab = new URLSearchParams(usePage().url.split('?')[1] || '').get('tab');
    const [tab, setTab] = useState(TABS.includes(requestedTab) ? requestedTab : 'general');
    // …and a click writes it back, so a refresh or a shared link reopens the
    // same panel. Replaced in place: one page, six views, no remount. Through
    // Inertia rather than history.replaceState, so usePage().url follows and
    // the sidebar and the breadcrumb mark the open tab, not the one opened first.
    const selectTab = (next) => {
        setTab(next);
        if (typeof window !== 'undefined') {
            const url = new URL(window.location.href);
            if (next === 'general') url.searchParams.delete('tab'); else url.searchParams.set('tab', next);
            // The flash belongs to the save that produced it: switching tab drops
            // it, or "System settings updated." would stand over a tab never saved.
            router.replace({
                url: url.pathname + url.search,
                props: (props) => ({ ...props, flash: {} }),
                preserveState: true,
                preserveScroll: true,
            });
        }
    };
    // The targets card's figures are real queries (shift FPY, planned minutes),
    // so the server only sends them for the Production tab. Opened on another
    // tab, fetch them with a partial reload the first time Production shows —
    // once per visit to the tab, so a failed reload never turns into a loop.
    const targetsRequested = useRef(false);
    useEffect(() => {
        if (tab !== 'production' || productionTargets != null) {
            targetsRequested.current = false;
            return;
        }
        if (targetsRequested.current) return;
        targetsRequested.current = true;
        // To the Production tab's own address, not router.reload(): a reload
        // goes to the page URL from before the click, and its response would
        // put that URL back over ?tab=production (breadcrumb stuck on General).
        const url = new URL(window.location.href);
        url.searchParams.set('tab', 'production');
        router.visit(url.pathname + url.search, {
            only: ['productionTargets'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }, [tab, productionTargets]);
    const [sampleConfirm, setSampleConfirm] = useState(false);
    // Which example company the admin picked; defaults to the first on offer.
    const [dataset, setDataset] = useState(demoDatasets[0]?.key ?? null);
    const [resetConfirm, setResetConfirm] = useState(false);
    const [resetText, setResetText] = useState('');
    
    // Countdown states
    const [isResetting, setIsResetting] = useState(false);
    const [resetCountdown, setResetCountdown] = useState(null);
    const [isRestoring, setIsRestoring] = useState(false);
    const [restoreCountdown, setRestoreCountdown] = useState(null);
    const [statusMessage, setStatusMessage] = useState('');

    const { csrf_token } = usePage().props;
    // Errors from the plain (non-Inertia) forms on the Data tab — import and
    // sample data — arrive as page props, not through useForm's own `errors`.
    const pageErrors = usePage().props.errors ?? {};

    const { confirm, dialog } = useConfirm();

    const { data, setData, post, processing, errors, transform } = useForm({
        production_period: settings.production_period ?? 'none',
        allow_overproduction: settings.allow_overproduction ?? false,
        block_negative_stock: settings.block_negative_stock ?? false,
        // Opt-in: the server always sends the stored choice (false when never asked).
        telemetry_enabled: settings.telemetry_enabled ?? false,
        force_sequential_steps: settings.force_sequential_steps ?? true,
        batch_deletion_enabled: settings.batch_deletion_enabled ?? false,
        workstation_routing_enabled: settings.workstation_routing_enabled ?? false,
        backflush_on_pallet_creation: settings.backflush_on_pallet_creation ?? false,
        pallet_stock_documents: settings.pallet_stock_documents ?? 'off',
        hold_on_material_shortage: settings.hold_on_material_shortage ?? false,
        lot_tracking_enabled: settings.lot_tracking_enabled ?? false,
        lot_picking_strategy: settings.lot_picking_strategy ?? 'fefo',
        batch_lot_manual_entry: settings.batch_lot_manual_entry ?? true,
        ship_requires_release: settings.ship_requires_release ?? false,
        scanner_mode: settings.scanner_mode ?? 'hid',
        unit_identifier_normalize: settings.unit_identifier_normalize ?? true,
        unit_serial_pattern: settings.unit_serial_pattern ?? '',
        unit_psn_pattern: settings.unit_psn_pattern ?? '',
        unit_psn_required: settings.unit_psn_required ?? false,
        unit_psn_unique: settings.unit_psn_unique ?? true,
        unit_pack_requires_serial: settings.unit_pack_requires_serial ?? false,
        unit_pack_requires_order: settings.unit_pack_requires_order ?? false,
        unit_test_fail_policy: settings.unit_test_fail_policy ?? 'block',
        unit_test_max_attempts: settings.unit_test_max_attempts ?? 1,
        unit_test_attempts_scope: settings.unit_test_attempts_scope ?? 'unit',
        workflow_mode: settings.workflow_mode ?? 'status',
        pin_login_enabled: settings.pin_login_enabled ?? false,
        language: settings.language ?? 'en',
        app_timezone: settings.app_timezone ?? 'UTC',
        schedule_view_mode: settings.schedule_view_mode ?? 'weekly',
        schedule_shifts_per_day: settings.schedule_shifts_per_day ?? 1,
        schedule_show_weekends: settings.schedule_show_weekends ?? true,
        realtime_mode: settings.realtime_mode ?? 'polling',
        production_tracking_mode: settings.production_tracking_mode ?? 'per_operation',
        production_flow_mode: settings.production_flow_mode ?? 'whole_batch',
        cors_allowed_origins: settings.cors_allowed_origins ?? '',
        cors_allowed_methods: settings.cors_allowed_methods ?? 'GET, POST',
        cors_max_age: settings.cors_max_age ?? 0,
        production_qty_edit_policy: settings.production_qty_edit_policy ?? 'none',
        production_qty_edit_window_minutes: settings.production_qty_edit_window_minutes ?? 1,
        standard_weekly_hours: settings.standard_weekly_hours ?? 40,
        default_currency: settings.default_currency ?? 'PLN',
        default_pay_type: settings.default_pay_type ?? 'hourly',
        default_pay_rate: settings.default_pay_rate ?? null,
        enabled_modules: modules.filter((m) => m.enabled).map((m) => m.key),
    });

    const toggleModule = (key, on) =>
        setData('enabled_modules', on
            ? [...data.enabled_modules, key]
            : data.enabled_modules.filter((k) => k !== key));

    function handleSubmit(e) {
        e.preventDefault();
        // The language is posted only from the General tab, where its picker is:
        // saving it there also switches this admin's own session language, so
        // saving any other tab must not touch it.
        const sendsLanguage = tab === 'general';
        // The CORS allowlist likewise only from the Security tab, where its
        // fields are: a stored value saved elsewhere could only fail there unseen.
        const sendsCors = tab === 'security';
        transform((form) => {
            const { language, cors_allowed_origins, cors_allowed_methods, cors_max_age, ...rest } = form;
            return {
                ...rest,
                ...(sendsLanguage ? { language } : {}),
                ...(sendsCors ? { cors_allowed_origins, cors_allowed_methods, cors_max_age } : {}),
            };
        });
        post('/settings/system', {
            // A new UI language or timezone needs a fresh page load: the server
            // answers those saves with a full visit (Inertia::location), which
            // keeps the "saved" flash — a reload from here would drop it.
            onSuccess: () => {
                // Sidebar links prefetch pages and keep them for ~30s. A saved
                // setting (e.g. the currency) changes what those pages render,
                // so drop the cache or the next click shows the old values.
                router.flushAll();
            },
            // The whole form is posted from every tab, and some fields show only
            // under another choice, so a rejected field may not be on screen:
            // never let a save fail without a word.
            onError: (formErrors) => {
                toast({ severity: 'error', title: __('Settings were not saved.'), body: Object.values(formErrors).join(' ') });
            },
        });
    }

    const handleResetSubmit = async (e) => {
        e.preventDefault();
        if (resetText !== 'RESET') return;

        setIsResetting(true);
        setStatusMessage(__('Resetting the system... Please wait...'));

        try {
            const response = await fetch('/settings/reset', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf_token,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    confirm_text: resetText
                })
            });

            const result = await response.json();
            if (response.ok && result.success) {
                let count = 5;
                setResetCountdown(count);
                setStatusMessage(__('System reset successfully.'));
                const interval = setInterval(() => {
                    count -= 1;
                    setResetCountdown(count);
                    if (count <= 0) {
                        clearInterval(interval);
                        window.location.href = '/';
                    }
                }, 1000);
            } else {
                setIsResetting(false);
                toast({ severity: 'error', title: __('An error occurred while resetting the system.'), body: result.message });
            }
        } catch (err) {
            setIsResetting(false);
            toast({ severity: 'error', title: __('Connection error: '), body: err.message });
        }
    };

    const handleRestoreSubmit = async (e, filename) => {
        e.preventDefault();
        setIsRestoring(true);
        setStatusMessage(__('Restoring system from backup... Please wait...'));

        try {
            const response = await fetch(`/settings/backups/restore/${filename}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf_token,
                    'Accept': 'application/json',
                }
            });

            const result = await response.json();
            if (response.ok && result.success) {
                let count = 5;
                setRestoreCountdown(count);
                setStatusMessage(__('System restored successfully.'));
                const interval = setInterval(() => {
                    count -= 1;
                    setRestoreCountdown(count);
                    if (count <= 0) {
                        clearInterval(interval);
                        window.location.href = '/';
                    }
                }, 1000);
            } else {
                setIsRestoring(false);
                toast({ severity: 'error', title: __('An error occurred while restoring the system.'), body: result.message });
            }
        } catch (err) {
            setIsRestoring(false);
            toast({ severity: 'error', title: __('Connection error: '), body: err.message });
        }
    };

    const runUploadRestore = async (fileInput) => {
        if (!fileInput || !fileInput.files[0]) {
            toast({ severity: 'warning', title: __('Please select a backup file.') });
            return;
        }

        setIsRestoring(true);
        setStatusMessage(__('Uploading backup file...'));

        try {
            const formData = new FormData();
            formData.append('backup_file', fileInput.files[0]);

            const uploadResponse = await fetch('/settings/backups/upload', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrf_token,
                    'Accept': 'application/json',
                },
                body: formData
            });

            const uploadResult = await uploadResponse.json();
            if (!uploadResponse.ok || !uploadResult.success) {
                setIsRestoring(false);
                toast({ severity: 'error', title: __('An error occurred while uploading the backup file.'), body: uploadResult.message });
                return;
            }

            const filename = uploadResult.filename;
            setStatusMessage(__('Restoring system from backup... Please wait...'));

            const restoreResponse = await fetch(`/settings/backups/restore/${filename}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf_token,
                    'Accept': 'application/json',
                }
            });

            const restoreResult = await restoreResponse.json();
            if (restoreResponse.ok && restoreResult.success) {
                let count = 5;
                setRestoreCountdown(count);
                setStatusMessage(__('System restored successfully.'));
                const interval = setInterval(() => {
                    count -= 1;
                    setRestoreCountdown(count);
                    if (count <= 0) {
                        clearInterval(interval);
                        window.location.href = '/';
                    }
                }, 1000);
            } else {
                setIsRestoring(false);
                toast({ severity: 'error', title: __('An error occurred while restoring the system.'), body: restoreResult.message });
            }
        } catch (err) {
            setIsRestoring(false);
            toast({ severity: 'error', title: __('Connection error: '), body: err.message });
        }
    };

    const handleUploadRestoreSubmit = (e) => {
        e.preventDefault();
        const fileInput = e.target.elements.backup_file;
        confirm(
            { title: __('Are you sure you want to restore the system from this uploaded backup? Current data will be overwritten.') },
            () => runUploadRestore(fileInput),
        );
    };

    return (
        <div className="max-w-3xl mx-auto">
            <Head title={__('System Settings')} />

            <div className="flex items-center gap-3 mb-6">
                <Link href="/settings" className="text-om-muted hover:text-om-ink transition-colors">
                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 19l-7-7 7-7" />
                    </svg>
                </Link>
                <div>
                    <h1 className="text-[26px] font-semibold tracking-[-0.02em] text-om-ink">{__('System Settings')}</h1>
                    <p className="text-om-muted text-[12.5px] mt-0.5">{__('Global application configuration')}</p>
                    {appVersion && (
                        <p className="mt-1 font-mono text-[11px] text-om-faint">{buildSummary(appVersion, appBuild)}</p>
                    )}
                </div>
            </div>

            {/* Tabs */}
            <div className="mb-6 overflow-x-auto">
                <Tabs
                    label={__('Settings sections')}
                    tabs={[
                        { value: 'general', label: __('General') },
                        { value: 'production', label: __('Production') },
                        { value: 'schedule', label: __('Schedule') },
                        { value: 'security', label: __('Security') },
                        { value: 'modules', label: __('Modules') },
                        { value: 'data', label: __('Data') },
                        ...extTabs.map(({ value, label }) => ({ value, label })),
                    ]}
                    value={tab}
                    onChange={selectTab}
                    panels
                />
            </div>

            {/* One panel, whose identity follows the active tab: only the selected
                tab's sections are mounted, so the form *is* the current panel. */}
            {!activeExtTab(tab) && (
                <form
                    id={`${tab}-panel`}
                    role="tabpanel"
                    aria-labelledby={`${tab}-tab`}
                    onSubmit={handleSubmit}
                    className="space-y-6"
                >
                    {/* ═══ Modules — enable only the feature areas you need (#144) ═══ */}
                    {tab === 'modules' && (
                        <div className={CARD_CLASS}>
                            <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Modules')}</h2>
                            <p className={`${HELP_CLASS} mb-4`}>
                                {__('Enable only the feature areas your team uses. A disabled module is hidden from the menu and its pages return 404. Core areas (Dashboard, Orders, Production, Admin) are always on.')}
                            </p>
                            <div className="space-y-3">
                                {modules.map((m) => (
                                    <div key={m.key} className="flex items-start gap-3 border border-om-line rounded-om-sm p-3">
                                        <Checkbox
                                            checked={data.enabled_modules.includes(m.key)}
                                            onChange={(next) => toggleModule(m.key, next)}
                                            label={__(m.label)}
                                        />
                                        <span className="text-[12.5px] text-om-muted">{__(m.description)}</span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* ═══ General ═══ */}
                    {tab === 'general' && (
                        <div className={CARD_CLASS}>
                            <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('System language')}</h2>
                            <p className={`${HELP_CLASS} mb-4`}>
                                {__('Default language for every user and the login screen. The language switcher on the login screen changes it only in that browser.')}
                            </p>
                            <div className="mb-2">
                                <div className={LABEL_CLASS}>{__('Select language')}</div>
                                <Dropdown
                                    aria-label={__('Select language')}
                                    options={Object.entries(availableLocales ?? { en: 'English' }).map(([code, name]) => ({ value: String(code), label: name }))}
                                    value={data.language == null ? '' : String(data.language)}
                                    onChange={(v) => setData('language', v)}
                                    className="w-full max-w-xs"
                                />
                                <p className={`${HELP_CLASS} mt-2`}>
                                    {__('Want to add a new language? Create a JSON file in')} <code className="bg-om-chip px-1 rounded font-mono text-[12px] text-om-ink">lang/</code> {__('directory.')}
                                    {' '}{__('See')} <code className="bg-om-chip px-1 rounded font-mono text-[12px] text-om-ink">lang/en.json</code> {__('as reference.')}
                                </p>
                            </div>

                            <div className="border-t border-om-line pt-4 mt-4">
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Timezone')}</h2>
                                <p className={`${HELP_CLASS} mb-2`}>
                                    {__('Plant timezone. Every timestamp, report boundary and shift edge in the app is expressed in it.')}
                                </p>
                                <TimezonePicker
                                    groups={timezones}
                                    value={data.app_timezone}
                                    onChange={(v) => setData('app_timezone', v)}
                                />
                                {errors.app_timezone && <p className="text-om-blocked text-[12px] mt-1">{errors.app_timezone}</p>}
                                <p className={`${HELP_CLASS} mt-2`}>
                                    {__('Changing the timezone reloads the page so every displayed time switches over at once.')}
                                </p>
                            </div>

                            <div className="border-t border-om-line pt-4 mt-2">
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Currency')}</h2>
                                <p className={`${HELP_CLASS} mb-2`}>{__('System-wide currency used across cost reports, pay rates and additional costs.')}</p>
                                <Dropdown
                                    aria-label={__('Currency')}
                                    options={[
                                        ...(!currencies.some((c) => c.code === data.default_currency) && data.default_currency
                                            ? [{ value: String(data.default_currency), label: data.default_currency }]
                                            : []),
                                        // Server-side allowlist (CurrencyRegistry) — the same list the save validates against.
                                        ...currencies.map((c) => ({ value: c.code, label: `${c.code} - ${__(c.name)}` })),
                                    ]}
                                    value={data.default_currency == null ? '' : String(data.default_currency)}
                                    onChange={(v) => setData('default_currency', v)}
                                    className="w-64 max-w-full"
                                />
                                {errors.default_currency && <p className={ERROR_CLASS}>{errors.default_currency}</p>}
                                {data.default_currency !== settings.default_currency && (
                                    <p className={`${HELP_CLASS} mt-2`} data-testid="currency-change-note">
                                        {__('Existing prices and costs recorded in :from will be shown in :to. Amounts are not converted.', { from: settings.default_currency, to: data.default_currency })}
                                    </p>
                                )}
                            </div>
                        </div>
                    )}

                    {/* ═══ Production ═══ */}
                    {tab === 'production' && (
                        <div className="space-y-6">
                            {/* Production Period */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-4">{__('Production Planning')}</h2>
                                <div className="mb-4">
                                    <span className={LABEL_CLASS}>{__('Production Period Split')}</span>
                                    <p className={`${HELP_CLASS} mb-2`}>{__('Adds a week or month number to the work order import, so imported orders are assigned to a planning period.')}</p>
                                    <div className="grid grid-cols-3 gap-3">
                                        {[
                                            { value: 'none', label: __('None'), desc: __('No period grouping') },
                                            { value: 'weekly', label: __('Weekly'), desc: __('Group by ISO week (1-53)') },
                                            { value: 'monthly', label: __('Monthly'), desc: __('Group by month (1-12)') },
                                        ].map((opt) => (
                                            <SelectCard
                                                key={opt.value}
                                                value={opt.value}
                                                current={data.production_period}
                                                onChange={(v) => setData('production_period', v)}
                                                label={opt.label}
                                                desc={opt.desc}
                                            />
                                        ))}
                                    </div>
                                    {errors.production_period && <p className={ERROR_CLASS}>{errors.production_period}</p>}
                                </div>
                            </div>

                            {/* Workflow Mode */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Workflow Mode')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('Defines how work order completion is tracked.')}</p>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    {[
                                        { value: 'status', label: __('Status'), desc: __('Work order status is changed manually. Board statuses are visual labels.') },
                                        { value: 'board_status', label: __('Board Status'), desc: __('Moving to a Done status automatically closes the work order.') },
                                    ].map((opt) => (
                                        <SelectCard
                                            key={opt.value}
                                            value={opt.value}
                                            current={data.workflow_mode}
                                            onChange={(v) => setData('workflow_mode', v)}
                                            label={opt.label}
                                            desc={opt.desc}
                                        />
                                    ))}
                                </div>
                                {errors.workflow_mode && <p className={ERROR_CLASS}>{errors.workflow_mode}</p>}
                            </div>

                            {/* Production Rules */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-4">{__('Material availability')}</h2>
                                {/* One choice over two settings: blocking a step that lacks stock, and
                                    holding a whole batch until stock covers its order (which blocks steps too). */}
                                {(() => {
                                    const current = data.hold_on_material_shortage ? 'hold' : (data.block_negative_stock ? 'block' : 'warn');
                                    const choose = (v) => setData((d) => ({ ...d, block_negative_stock: v !== 'warn', hold_on_material_shortage: v === 'hold' }));
                                    return <div className="grid gap-3">{[
                                        { value: 'warn', label: __('Warn and allow production'), desc: __('Missing receipts may result in a negative stock balance. Operators can continue working.') },
                                        { value: 'block', label: __('Block production when stock is insufficient'), desc: __('Record a material receipt before starting a step that needs more stock.') },
                                        { value: 'hold', label: __('Hold the batch until stock covers the order'), desc: __('A batch does not start while stock does not cover its whole work order; the operator sees what is missing, the planner shows it in advance. Steps are blocked as above too.') },
                                    ].map((opt) => <SelectCard key={opt.value} value={opt.value} current={current} onChange={choose} label={opt.label} desc={opt.desc} />)}</div>;
                                })()}
                            </div>
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-4">{__('Production Rules')}</h2>
                                <div className="space-y-5">
                                    <SwitchRow
                                        checked={data.allow_overproduction}
                                        onChange={(v) => setData('allow_overproduction', v)}
                                        label={__('Allow overproduction')}
                                        help={__('Allow operators to record more units than the planned quantity.')}
                                    />

                                    <SwitchRow
                                        checked={data.force_sequential_steps}
                                        onChange={(v) => setData('force_sequential_steps', v)}
                                        label={__('Force sequential steps')}
                                        help={__('Require production steps to be completed in defined order.')}
                                    />

                                    <SwitchRow
                                        checked={data.batch_deletion_enabled}
                                        onChange={(v) => setData('batch_deletion_enabled', v)}
                                        label={__('Allow deleting batches')}
                                        help={__('Operators may delete a batch nobody has started yet. It stays visible as deleted in the order and in traceability.')}
                                    />

                                    <SwitchRow
                                        checked={data.workstation_routing_enabled}
                                        onChange={(v) => setData('workstation_routing_enabled', v)}
                                        label={__('Workstation routing')}
                                        help={__('When enabled, an operator assigned to a workstation can only start or complete steps assigned to that workstation.')}
                                    />

                                    <SwitchRow
                                        checked={data.backflush_on_pallet_creation}
                                        onChange={(v) => setData('backflush_on_pallet_creation', v)}
                                        label={__('Backflush on pallet creation')}
                                        help={__('When enabled, creating a pallet at the packaging station declares the BOM consumption for the produced quantity and deducts it from stock at that milestone, instead of continuously.')}
                                    />

                                    <div className="border-t border-om-line2 pt-5">
                                        <p className={LABEL_CLASS}>{__('Finished goods by pallet')}</p>
                                        <p className={`${HELP_CLASS} mb-3`}>{__('A closed pallet is received into the finished-goods warehouse and a shipped one is issued from it, instead of one receipt when the work order completes.')}</p>
                                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                            {[
                                                { value: 'off', label: __('Off'), desc: __('The work order receipt when it completes, as before.') },
                                                { value: 'draft', label: __('Drafts'), desc: __('Documents per pallet, posted by the warehouse.') },
                                                { value: 'post', label: __('Posted'), desc: __('Documents per pallet, posted at once: stock follows the pallets.') },
                                            ].map((opt) => (
                                                <SelectCard
                                                    key={opt.value}
                                                    value={opt.value}
                                                    current={data.pallet_stock_documents}
                                                    onChange={(v) => setData('pallet_stock_documents', v)}
                                                    label={opt.label}
                                                    desc={opt.desc}
                                                />
                                            ))}
                                        </div>
                                        {errors.pallet_stock_documents && <p className={ERROR_CLASS}>{errors.pallet_stock_documents}</p>}
                                    </div>

                                    <div className="border-t border-om-line2 pt-5 space-y-4">
                                        <SwitchRow
                                            checked={data.lot_tracking_enabled}
                                            onChange={(v) => setData('lot_tracking_enabled', v)}
                                            label={__('Lot tracking of materials')}
                                            help={__('When enabled, every reservation names the material lots it comes from: picked by the strategy below, or by the operator at the step start and at the packing station. Off, stock moves without lots.')}
                                        />
                                        {data.lot_tracking_enabled && (
                                            <div className="ml-[54px]">
                                                <label className={LABEL_CLASS} htmlFor="lot_picking_strategy">{__('Lot picking strategy')}</label>
                                                <Dropdown
                                                    id="lot_picking_strategy"
                                                    aria-label={__('Lot picking strategy')}
                                                    value={data.lot_picking_strategy}
                                                    onChange={(v) => setData('lot_picking_strategy', v)}
                                                    options={[
                                                        { value: 'fefo', label: __('FEFO - first expiring first') },
                                                        { value: 'fifo', label: __('FIFO - oldest received first') },
                                                        { value: 'lifo', label: __('LIFO - newest received first') },
                                                        { value: 'manual', label: __('Manual - the operator always chooses') },
                                                    ]}
                                                    className="w-full md:w-96"
                                                />
                                                <p className={HELP_CLASS}>{__('The proposed lot when a step or the packing station starts; the operator can still pick another.')} {__('Expired lots are never proposed and cannot be used.')}</p>
                                            </div>
                                        )}
                                        <SwitchRow
                                            checked={data.batch_lot_manual_entry}
                                            onChange={(v) => setData('batch_lot_manual_entry', v)}
                                            label={__('Batch LOT can be typed by hand')}
                                            help={__('Off: every batch LOT comes from the LOT sequence and the operator cannot type one. On: the operator may type a LOT or take the next one from the sequence. A LOT is always unique among batches.')}
                                        />
                                        <SwitchRow
                                            checked={data.ship_requires_release}
                                            onChange={(v) => setData('ship_requires_release', v)}
                                            label={__('Ship only goods released for sale')}
                                            help={__('A pallet ships only when its batch is released for sale and its work order is not blocked by an open non-conformance.')}
                                        />
                                    </div>
                                </div>
                            </div>

                            {/* Serialised units: identifiers, binding and test verdicts */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Unit serialisation')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('How serialised units are identified: the serial number on the product, the process serial number the line works with, and what a failed test does to a unit.')}</p>
                                <div className="space-y-4">
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <div>
                                            <label className={LABEL_CLASS} htmlFor="unit_serial_pattern">{__('Serial number pattern')}</label>
                                            <input
                                                id="unit_serial_pattern"
                                                type="text"
                                                value={data.unit_serial_pattern}
                                                onChange={(e) => setData('unit_serial_pattern', e.target.value)}
                                                className={`${INPUT_BASE} w-full font-mono`}
                                                placeholder={__('e.g. ^SN-[0-9]{4}-[0-9]{4}$')}
                                            />
                                            <p className={`${HELP_CLASS} mt-1`}>{__('Regular expression a unit serial number must match. Leave empty to accept any.')}</p>
                                            {errors.unit_serial_pattern && <p className={ERROR_CLASS}>{errors.unit_serial_pattern}</p>}
                                        </div>
                                        <div>
                                            <label className={LABEL_CLASS} htmlFor="unit_psn_pattern">{__('Process serial pattern')}</label>
                                            <input
                                                id="unit_psn_pattern"
                                                type="text"
                                                value={data.unit_psn_pattern}
                                                onChange={(e) => setData('unit_psn_pattern', e.target.value)}
                                                className={`${INPUT_BASE} w-full font-mono`}
                                                placeholder={__('e.g. ^[0-9]{3}-[0-9]{2}-[0-9]+$')}
                                            />
                                            <p className={`${HELP_CLASS} mt-1`}>{__('Regular expression a process serial number must match. Leave empty to accept any.')}</p>
                                            {errors.unit_psn_pattern && <p className={ERROR_CLASS}>{errors.unit_psn_pattern}</p>}
                                        </div>
                                    </div>

                                    <SwitchRow
                                        checked={data.unit_identifier_normalize}
                                        onChange={(v) => setData('unit_identifier_normalize', v)}
                                        label={__('Normalise scanned identifiers')}
                                        help={__('Strip whitespace and uppercase before storing or matching, so a label printed with spaces and one read by a scanner are the same identifier.')}
                                    />
                                    <SwitchRow
                                        checked={data.unit_psn_required}
                                        onChange={(v) => setData('unit_psn_required', v)}
                                        label={__('Process serial required')}
                                        help={__('A unit cannot be registered at a station without its process serial number.')}
                                    />
                                    <SwitchRow
                                        checked={data.unit_psn_unique}
                                        onChange={(v) => setData('unit_psn_unique', v)}
                                        label={__('Process serial identifies one unit')}
                                        help={__('Refuse binding a process serial number that already belongs to another unit. Turn off when one process serial covers several units.')}
                                    />
                                    <SwitchRow
                                        checked={data.unit_pack_requires_serial}
                                        onChange={(v) => setData('unit_pack_requires_serial', v)}
                                        label={__('Pack only units with a serial number')}
                                        help={__('Refuse packing a unit that has only its process serial, e.g. when the ERP receives finished units by serial number.')}
                                    />
                                    <SwitchRow
                                        checked={data.unit_pack_requires_order}
                                        onChange={(v) => setData('unit_pack_requires_order', v)}
                                        label={__('Pack only units on a work order')}
                                        help={__('Refuse packing a unit that is not assigned to a work order, so every packed unit counts towards an order.')}
                                    />

                                    <div>
                                        <p className={LABEL_CLASS}>{__('After a failed test')}</p>
                                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                            {[
                                                { value: 'block', label: __('Block the unit'), desc: __('Hold it after the number of failed tests below. A later passed test releases it.') },
                                                { value: 'scrap', label: __('Scrap it'), desc: __('The first failed test scraps the unit. Final.') },
                                                { value: 'record', label: __('Only record the result'), desc: __('The verdict is kept in the history; the unit is not held.') },
                                            ].map((opt) => (
                                                <SelectCard
                                                    key={opt.value}
                                                    value={opt.value}
                                                    current={data.unit_test_fail_policy}
                                                    onChange={(v) => setData('unit_test_fail_policy', v)}
                                                    label={opt.label}
                                                    desc={opt.desc}
                                                />
                                            ))}
                                        </div>
                                        {errors.unit_test_fail_policy && <p className={ERROR_CLASS}>{errors.unit_test_fail_policy}</p>}
                                        {data.unit_test_fail_policy === 'block' && (
                                            <div className="mt-3">
                                                <label className={LABEL_CLASS} htmlFor="unit_test_max_attempts">{__('Failed tests before the unit is blocked')}</label>
                                                <input
                                                    id="unit_test_max_attempts"
                                                    type="number"
                                                    min={1}
                                                    max={99}
                                                    value={data.unit_test_max_attempts}
                                                    onChange={(e) => setData('unit_test_max_attempts', e.target.value)}
                                                    className={`${INPUT_BASE} w-32`}
                                                />
                                                <p className={`${HELP_CLASS} mt-1`}>{__('1 = the first failed test blocks the unit.')}</p>
                                                {errors.unit_test_max_attempts && <p className={ERROR_CLASS}>{errors.unit_test_max_attempts}</p>}
                                                <p className={`${LABEL_CLASS} mt-5`}>{__('Which failed tests count')}</p>
                                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                    {[
                                                        { value: 'test', label: __('Per test, since its last pass'), desc: __('Failed tests at the same test station after it last passed there. A retest that passes starts the count over.') },
                                                        { value: 'unit', label: __('All failed tests of the unit'), desc: __('Every failed test at any station counts, and a pass does not reset them.') },
                                                    ].map((opt) => (
                                                        <SelectCard
                                                            key={opt.value}
                                                            value={opt.value}
                                                            current={data.unit_test_attempts_scope}
                                                            onChange={(v) => setData('unit_test_attempts_scope', v)}
                                                            label={opt.label}
                                                            desc={opt.desc}
                                                        />
                                                    ))}
                                                </div>
                                                {errors.unit_test_attempts_scope && <p className={ERROR_CLASS}>{errors.unit_test_attempts_scope}</p>}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            </div>

                            {/* Barcode Scanner */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Barcode Scanner')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('How the packaging station receives input from a barcode scanner.')}</p>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    {[
                                        { value: 'hid', label: __('HID / Keyboard wedge'), desc: __('Scanner acts as a keyboard. Codes are captured automatically on the workstation, no input field required.') },
                                        { value: 'manual', label: __('Manual entry'), desc: __('Operator typed the code into a visible field and confirms with Enter. Use when no scanner is available.') },
                                    ].map((opt) => (
                                        <SelectCard
                                            key={opt.value}
                                            value={opt.value}
                                            current={data.scanner_mode}
                                            onChange={(v) => setData('scanner_mode', v)}
                                            label={opt.label}
                                            desc={opt.desc}
                                        />
                                    ))}
                                </div>
                                {errors.scanner_mode && <p className={ERROR_CLASS}>{errors.scanner_mode}</p>}
                            </div>

                            {/* Production Tracking Mode */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Production Tracking Mode')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('How operators register production progress on the shop floor.')}</p>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                    {[
                                        { value: 'per_operation', label: __('Per Operation'), desc: __('Operator clicks Start/Complete on each step at each workstation. Full traceability.') },
                                        { value: 'cumulative', label: __('Cumulative'), desc: __('Operator enters total produced quantity at the end. No step tracking.') },
                                        { value: 'hybrid', label: __('Hybrid'), desc: __('Key steps tracked per-operation, quantity entry also available. Best of both.') },
                                    ].map((opt) => (
                                        <SelectCard
                                            key={opt.value}
                                            value={opt.value}
                                            current={data.production_tracking_mode}
                                            onChange={(v) => setData('production_tracking_mode', v)}
                                            label={opt.label}
                                            desc={opt.desc}
                                        />
                                    ))}
                                </div>
                                {errors.production_tracking_mode && <p className={ERROR_CLASS}>{errors.production_tracking_mode}</p>}
                            </div>

                            {/* Production Flow (whole batch vs transfer between stations) */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Production Flow')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('How pieces move between the steps of a batch.')}</p>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    {[
                                        { value: 'whole_batch', label: __('Whole batch'), desc: __('A station opens only after the previous one has finished the whole batch. Finishing a step passes everything not scrapped.') },
                                        { value: 'transfer', label: __('Transfer'), desc: __('Pieces move on as soon as they are logged as good, so stations work at the same time. A step finishes once nothing is left waiting.') },
                                    ].map((opt) => (
                                        <SelectCard
                                            key={opt.value}
                                            value={opt.value}
                                            current={data.production_flow_mode}
                                            onChange={(v) => setData('production_flow_mode', v)}
                                            label={opt.label}
                                            desc={opt.desc}
                                        />
                                    ))}
                                </div>
                                {errors.production_flow_mode && <p className={ERROR_CLASS}>{errors.production_flow_mode}</p>}
                            </div>

                            {/* Production Quantity Corrections */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Production Quantity Corrections')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('Defines whether and when operators can correct previously reported quantities.')}</p>
                                <p className={`${HELP_CLASS} mb-4`}>{__('Transfer step totals require Full edit. Timed windows apply only to individual shift entries.')}</p>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                    {[
                                        { value: 'none', label: __('No corrections'), desc: __('Operators cannot edit reported quantities. All entries are final.') },
                                        { value: 'timed', label: __('Timed window'), desc: __('Operators can correct quantities within a configurable time window after submission.') },
                                        { value: 'full', label: __('Full edit'), desc: __('Operators can edit reported quantities at any time.') },
                                    ].map((opt) => (
                                        <SelectCard
                                            key={opt.value}
                                            value={opt.value}
                                            current={data.production_qty_edit_policy}
                                            onChange={(v) => setData('production_qty_edit_policy', v)}
                                            label={opt.label}
                                            desc={opt.desc}
                                        />
                                    ))}
                                </div>
                                {errors.production_qty_edit_policy && <p className={ERROR_CLASS}>{errors.production_qty_edit_policy}</p>}

                                {data.production_qty_edit_policy === 'timed' && (
                                    <div className="mt-4">
                                        <label className={LABEL_CLASS} htmlFor="production_qty_edit_window_minutes">{__('Correction time window')}</label>
                                        <p className={`${HELP_CLASS} mb-2`}>{__('How many minutes after submission an operator can still correct the quantity.')}</p>
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="number"
                                                id="production_qty_edit_window_minutes"
                                                value={data.production_qty_edit_window_minutes}
                                                onChange={(e) => setData('production_qty_edit_window_minutes', parseInt(e.target.value, 10) || 1)}
                                                className={`${INPUT_BASE} w-24`}
                                                min={1}
                                                max={60}
                                            />
                                            <span className="text-[13px] text-om-muted">{__('minutes')}</span>
                                        </div>
                                        {errors.production_qty_edit_window_minutes && (
                                            <p className={ERROR_CLASS}>{errors.production_qty_edit_window_minutes}</p>
                                        )}
                                    </div>
                                )}
                            </div>

                            {/* Labor Costing */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Labor costing')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('Defaults used by the Production Cost report when a worker has no compensation of their own.')}</p>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                    <div>
                                        <label className={LABEL_CLASS} htmlFor="default_pay_type">{__('Default pay type')}</label>
                                        <Dropdown
                                            options={[
                                                { value: 'hourly', label: __('Hourly') },
                                                { value: 'weekly', label: __('Weekly') },
                                                { value: 'piece_rate', label: __('Piece rate') },
                                            ]}
                                            value={data.default_pay_type == null ? '' : String(data.default_pay_type)}
                                            onChange={(v) => setData('default_pay_type', v)}
                                            className="w-full"
                                        />
                                        <p className={`${HELP_CLASS} mt-1.5`}>{__('Fallback mode for workers with no pay type set.')}</p>
                                        {errors.default_pay_type && <p className={ERROR_CLASS}>{errors.default_pay_type}</p>}
                                    </div>
                                    <div>
                                        <label className={LABEL_CLASS} htmlFor="standard_weekly_hours">{__('Standard weekly hours')}</label>
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="number"
                                                id="standard_weekly_hours"
                                                value={data.standard_weekly_hours}
                                                onChange={(e) => setData('standard_weekly_hours', parseFloat(e.target.value) || 0)}
                                                className={`${INPUT_BASE} w-28`}
                                                min={1}
                                                max={168}
                                                step="0.5"
                                            />
                                            <span className="text-[13px] text-om-muted">{__('hours/week')}</span>
                                        </div>
                                        <p className={`${HELP_CLASS} mt-1.5`}>{__('Converts a weekly salary into an hourly cost (salary / hours).')}</p>
                                        {errors.standard_weekly_hours && <p className={ERROR_CLASS}>{errors.standard_weekly_hours}</p>}
                                    </div>
                                    <div>
                                        <label className={LABEL_CLASS} htmlFor="default_pay_rate">{__('Default pay rate')}</label>
                                        <input
                                            type="number"
                                            id="default_pay_rate"
                                            value={data.default_pay_rate ?? ''}
                                            onChange={(e) => setData('default_pay_rate', e.target.value === '' ? null : parseFloat(e.target.value))}
                                            className={`${INPUT_BASE} w-32`}
                                            min={0}
                                            step="0.0001"
                                        />
                                        <p className={`${HELP_CLASS} mt-1.5`}>{__('Fallback rate used when a worker has no rate of their own (applied per the worker\'s pay type). Leave blank for none.')}</p>
                                        {errors.default_pay_rate && <p className={ERROR_CLASS}>{errors.default_pay_rate}</p>}
                                    </div>
                                </div>
                            </div>
                        </div>
                    )}

                    {/* ═══ Schedule ═══ */}
                    {tab === 'schedule' && (
                        <div className={`${CARD_CLASS} space-y-6`}>
                            <div>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Schedule / Planner')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('Configure how the production schedule planner displays data.')}</p>
                            </div>

                            {/* View mode */}
                            <div>
                                <div className={LABEL_CLASS}>{__('View mode')}</div>
                                <p className={`${HELP_CLASS} mb-2`}>{__('Default time scale for the schedule view.')}</p>
                                <div className="grid grid-cols-3 gap-3">
                                    {[
                                        { value: 'weekly', label: __('Weekly'), desc: __('Plan by week') },
                                        { value: 'daily', label: __('Daily'), desc: __('Plan by day') },
                                        { value: 'monthly', label: __('Monthly'), desc: __('Plan by month') },
                                    ].map((opt) => (
                                        <SelectCard
                                            key={opt.value}
                                            value={opt.value}
                                            current={data.schedule_view_mode}
                                            onChange={(v) => setData('schedule_view_mode', v)}
                                            label={opt.label}
                                            desc={opt.desc}
                                        />
                                    ))}
                                </div>
                                {errors.schedule_view_mode && <p className={ERROR_CLASS}>{errors.schedule_view_mode}</p>}
                            </div>

                            {/* Shifts per day */}
                            <div>
                                <div className={LABEL_CLASS}>{__('Shifts per day')}</div>
                                <p className={`${HELP_CLASS} mb-2`}>{__('Used only when no shifts are defined. Otherwise the schedule shows a column for each active shift.')}</p>
                                <div className="grid grid-cols-4 gap-3">
                                    {[1, 2, 3, 4].map((n) => (
                                        <div
                                            key={n}
                                            onClick={() => setData('schedule_shifts_per_day', n)}
                                            className={`flex flex-col items-center gap-1 border rounded-om-sm p-3 cursor-pointer transition-colors
                                                ${data.schedule_shifts_per_day === n
                                                    ? 'border-om-accent bg-[rgba(234,90,43,.06)]'
                                                    : 'border-om-line hover:border-om-faint'}`}
                                        >
                                            <span className="font-medium text-[13px] text-om-ink">{n}</span>
                                            <span className="text-[11.5px] text-om-muted">{__(':hours h', { hours: Math.floor(24 / n) })}</span>
                                        </div>
                                    ))}
                                </div>
                                {errors.schedule_shifts_per_day && <p className={ERROR_CLASS}>{errors.schedule_shifts_per_day}</p>}
                                <Link href="/admin/shifts" className="inline-flex items-center gap-1.5 mt-3 text-[13px] text-om-accent hover:underline font-medium">
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" strokeWidth="2" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    {__('Manage Shifts')} &rarr;
                                </Link>
                            </div>

                            {/* Show weekends */}
                            <div>
                                <SwitchRow
                                    checked={data.schedule_show_weekends}
                                    onChange={(v) => setData('schedule_show_weekends', v)}
                                    label={__('Show weekends')}
                                    help={__('Display Saturday and Sunday columns in the weekly schedule view.')}
                                />
                            </div>

                            {/* Realtime updates */}
                            <div>
                                <div className={LABEL_CLASS}>{__('Realtime updates')}</div>
                                <p className={`${HELP_CLASS} mb-2`}>{__('How the planner receives live updates from other users.')}</p>
                                <div className="grid grid-cols-2 gap-3">
                                    <SelectCard
                                        value="polling"
                                        current={data.realtime_mode}
                                        onChange={(v) => setData('realtime_mode', v)}
                                        label={__('Polling')}
                                        desc={__('Checks for changes every few seconds (default)')}
                                    />
                                    <SelectCard
                                        value="off"
                                        current={data.realtime_mode}
                                        onChange={(v) => setData('realtime_mode', v)}
                                        label={__('Off')}
                                        desc={__('No automatic refresh — reload the page to see changes')}
                                    />
                                </div>
                                {errors.realtime_mode && <p className={ERROR_CLASS}>{errors.realtime_mode}</p>}
                            </div>
                        </div>
                    )}

                    {/* ═══ Security ═══ */}
                    {tab === 'security' && (
                        <div className="space-y-6">
                            {/* Authentication */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Authentication')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>{__('Additional login methods for operators.')}</p>
                                <div className="space-y-4">
                                    <SwitchRow
                                        checked={data.pin_login_enabled}
                                        onChange={(v) => setData('pin_login_enabled', v)}
                                        label={__('Enable PIN login')}
                                        help={__('Allow users to set a 6-digit numeric PIN for quick sign-in. Each user must first configure their PIN in Settings (requires current password). PIN login does not replace password login — it is an alternative method.')}
                                    />
                                </div>
                            </div>

                            {/* Telemetry */}
                            <TelemetryCard
                                enabled={data.telemetry_enabled}
                                onChange={(v) => setData('telemetry_enabled', v)}
                                lastSentAt={settings.telemetry_last_sent_at}
                            />

                            {/* CORS */}
                            <div className={CARD_CLASS}>
                                <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('CORS (Cross-Origin Requests)')}</h2>
                                <p className={`${HELP_CLASS} mb-4`}>
                                    {__('Control which external domains can make API requests to this application. Leave empty to block all cross-origin requests (most secure).')}
                                </p>
                                <div className="space-y-4">
                                    <div>
                                        <label className={LABEL_CLASS} htmlFor="cors_allowed_origins">{__('Allowed Origins')}</label>
                                        <textarea
                                            id="cors_allowed_origins"
                                            rows={3}
                                            value={data.cors_allowed_origins}
                                            onChange={(e) => setData('cors_allowed_origins', e.target.value)}
                                            className={`${INPUT_BASE} w-full`}
                                            placeholder={__('https://erp.yourcompany.com')}
                                        />
                                        <p className={`${HELP_CLASS} mt-1`}>
                                            {__('Comma-separated list of allowed origins. Only HTTPS URLs recommended. Leave empty to block all cross-origin requests.')}
                                        </p>
                                        {errors.cors_allowed_origins && <p className={ERROR_CLASS}>{errors.cors_allowed_origins}</p>}
                                    </div>
                                    <div>
                                        <label className={LABEL_CLASS} htmlFor="cors_allowed_methods">{__('Allowed Methods')}</label>
                                        <input
                                            type="text"
                                            id="cors_allowed_methods"
                                            value={data.cors_allowed_methods}
                                            onChange={(e) => setData('cors_allowed_methods', e.target.value)}
                                            className={`${INPUT_BASE} w-full`}
                                            placeholder="GET, POST"
                                        />
                                        <p className={`${HELP_CLASS} mt-1`}>
                                            {__('HTTP methods allowed for cross-origin requests. Default: GET, POST (minimal).')}
                                        </p>
                                        {errors.cors_allowed_methods && <p className={ERROR_CLASS}>{errors.cors_allowed_methods}</p>}
                                    </div>
                                    <div>
                                        <label className={LABEL_CLASS} htmlFor="cors_max_age">{__('Preflight Cache (seconds)')}</label>
                                        <input
                                            type="number"
                                            id="cors_max_age"
                                            value={data.cors_max_age}
                                            onChange={(e) => setData('cors_max_age', parseInt(e.target.value, 10) || 0)}
                                            className={`${INPUT_BASE} w-32`}
                                            min={0}
                                            max={86400}
                                            placeholder="0"
                                        />
                                        <p className={`${HELP_CLASS} mt-1`}>
                                            {__('How long browsers cache preflight responses. 0 uses the default of 600 seconds.')}
                                        </p>
                                        {errors.cors_max_age && <p className={ERROR_CLASS}>{errors.cors_max_age}</p>}
                                    </div>
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Save button — visible on all tabs except data */}
                    {tab !== 'data' && (
                        <div className="flex justify-end">
                            <Button type="submit" variant="accent" loading={processing}>
                                {__('Save')}
                            </Button>
                        </div>
                    )}
                </form>
            )}

            {/* ═══ Production targets (outside form — saves through its own route) ═══ */}
            {tab === 'production' && (
                <div className="mt-6">
                    {productionTargets ? (
                        <ProductionTargetsCard targets={productionTargets} />
                    ) : (
                        <div className={CARD_CLASS} aria-busy="true" data-testid="production-targets-loading">
                            <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">
                                {__('Production targets')}
                            </h2>
                            <p className={HELP_CLASS}>{__('Loading…')}</p>
                        </div>
                    )}
                </div>
            )}

            {/* ═══ Module tabs (outside form — the module saves itself) ═══ */}
            {activeExtTab(tab) && (
                <div id={`${tab}-panel`} role="tabpanel" aria-labelledby={`${tab}-tab`} className="space-y-6">
                    <Hook name={SYSTEM_TABS_HOOK} hooks={{ [SYSTEM_TABS_HOOK]: [activeExtTab(tab).contribution] }} />
                </div>
            )}

            {/* ═══ Data tab (outside form — has its own forms) ═══ */}
            {tab === 'data' && (
                <div className="space-y-8">
                    {/* Sample data */}
                    <div className="bg-om-downtime-bg border border-om-line rounded-om p-6">
                        <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Sample Data')}</h2>
                        <p className={`${HELP_CLASS} mb-4`}>
                            {__('Pick an example company to install: its lines, workstations, products, routings, bill of materials, orders and shift history.')}
                        </p>

                        {loadedDemoDataset && (
                            <div className="mb-4">
                                <InlineAlert severity="warning" title={__('An example company is already installed')}>
                                    {__('Currently loaded: :company. Picking another replaces it — the database is wiped first, and anything you created on top of the demo goes with it.', {
                                        company: demoDatasets.find((d) => d.key === loadedDemoDataset)?.label ?? loadedDemoDataset,
                                    })}
                                </InlineAlert>
                            </div>
                        )}

                        {(
                            <form method="POST" action="/settings/sample-data">
                                <input type="hidden" name="_token" value={csrf_token} />
                                {loadedDemoDataset && <input type="hidden" name="replace" value="1" />}

                                <div className="grid gap-3 sm:grid-cols-2 mb-4">
                                    {demoDatasets.map((set) => (
                                        <label
                                            key={set.key}
                                            className={`flex gap-3 p-4 rounded-om border cursor-pointer transition-colors
                                                        has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-om-accent
                                                        ${dataset === set.key
                                                            ? 'border-om-accent bg-om-chip'
                                                            : 'border-om-line hover:bg-om-chip'}`}
                                        >
                                            {/* The native radio still carries `dataset` in the POST and the
                                                keyboard behaviour; the circle drawn next to it is the
                                                design-system RadioGroup mark instead of the browser's blue one. */}
                                            <input
                                                type="radio"
                                                name="dataset"
                                                value={set.key}
                                                checked={dataset === set.key}
                                                onChange={() => setDataset(set.key)}
                                                className="sr-only"
                                            />
                                            <span
                                                aria-hidden
                                                className={`mt-0.5 flex size-[18px] shrink-0 items-center justify-center rounded-full border-2 ${dataset === set.key ? 'border-om-accent' : 'border-om-faintest'}`}
                                            >
                                                {dataset === set.key && <span className="size-2 rounded-full bg-om-accent" />}
                                            </span>
                                            <span className="min-w-0">
                                                <span className="block text-[13px] font-medium text-om-ink">{__(set.label)}</span>
                                                <span className="block text-[11px] uppercase tracking-wide text-om-faint mt-0.5">{__(set.industry)}</span>
                                                <span className={`${HELP_CLASS} block mt-1.5`}>{__(set.description)}</span>
                                            </span>
                                        </label>
                                    ))}
                                </div>

                                <div className="flex items-center gap-4">
                                    <Checkbox
                                        checked={sampleConfirm}
                                        onChange={setSampleConfirm}
                                        label={loadedDemoDataset
                                            ? __('I understand the current database will be wiped and replaced')
                                            : __('I understand this will add demo data to the system')}
                                    />
                                    <Button
                                        type="submit"
                                        variant={loadedDemoDataset ? 'danger' : 'secondary'}
                                        disabled={! sampleConfirm || ! dataset || dataset === loadedDemoDataset}
                                    >
                                        {loadedDemoDataset ? __('Replace Sample Data') : __('Load Sample Data')}
                                    </Button>
                                </div>
                                {(pageErrors.dataset || pageErrors.replace) && (
                                    <p className={ERROR_CLASS} role="alert">{pageErrors.dataset || pageErrors.replace}</p>
                                )}
                            </form>
                        )}
                    </div>

                    {/* Export */}
                    <div>
                        <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Export Settings')}</h2>
                        <p className={`${HELP_CLASS} mb-4`}>
                            {__('Download complete system configuration as a JSON file. Includes lines, workstations, product types, templates, materials, shifts, and all settings. No production data or user accounts are exported.')}
                        </p>
                        <a
                            href="/settings/export"
                            className="inline-flex items-center gap-2 rounded-om-sm border border-om-line bg-om-card px-4 py-[9px] text-[13px] font-semibold text-om-ink hover:bg-om-chip transition-colors"
                        >
                            <svg className="w-4 h-4" fill="none" stroke="currentColor" strokeWidth="2" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                            </svg>
                            {__('Export Settings (JSON)')}
                        </a>
                    </div>

                    {/* Import */}
                    <div>
                        <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Import Settings')}</h2>
                        <p className={`${HELP_CLASS} mb-4`}>
                            {__('Upload a configuration file: an export, or one prepared for a new plant. Lines, workstations, products, routings, materials, sequences, labels and settings are added or updated by their codes, never duplicated. A file with a production scenario also replays example orders and units on top of it. Database credentials and the production flow mode are never imported.')}
                        </p>
                        <form method="POST" action="/settings/import" encType="multipart/form-data" className="flex items-center gap-3">
                            <input type="hidden" name="_token" value={csrf_token} />
                            <input
                                type="file"
                                name="settings_file"
                                accept=".json,.txt"
                                required
                                className="text-[13px] text-om-muted file:mr-3 file:py-2 file:px-4 file:rounded-om-sm file:border-0 file:text-[13px] file:font-semibold file:bg-om-chip file:text-om-ink hover:file:bg-om-line2 file:transition-colors file:cursor-pointer"
                            />
                            <Button type="submit" variant="primary" className="inline-flex items-center gap-2">
                                <svg className="w-4 h-4" fill="none" stroke="currentColor" strokeWidth="2" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                                </svg>
                                {__('Import Settings')}
                            </Button>
                        </form>
                        {pageErrors.settings_file && <p className={ERROR_CLASS} role="alert">{pageErrors.settings_file}</p>}
                    </div>

                    {/* Backup & Recovery */}
                    <div>
                        <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-ink mb-1">{__('Backup & Recovery')}</h2>
                        <p className={`${HELP_CLASS} mb-4`}>
                            {__('Create and manage backups of the database and uploaded files. Full backups include all uploaded attachments, while data-only backups only contain database records.')}
                        </p>

                        <div className="flex flex-wrap items-center gap-3 mb-5">
                            <form method="POST" action="/settings/backups/full">
                                <input type="hidden" name="_token" value={csrf_token} />
                                <Button type="submit" variant="secondary">{__('Create Full Backup')}</Button>
                            </form>
                            <form method="POST" action="/settings/backups/data">
                                <input type="hidden" name="_token" value={csrf_token} />
                                <Button type="submit" variant="secondary">{__('Create Data Backup')}</Button>
                            </form>
                        </div>

                        {/* Upload a backup and restore from it */}
                        <form onSubmit={handleUploadRestoreSubmit} className="flex flex-wrap items-center gap-3 mb-5">
                            <input
                                type="file"
                                name="backup_file"
                                accept=".zip"
                                className="text-[13px] text-om-muted file:mr-3 file:py-2 file:px-4 file:rounded-om-sm file:border-0 file:text-[13px] file:font-semibold file:bg-om-chip file:text-om-ink hover:file:bg-om-line2 file:transition-colors file:cursor-pointer"
                            />
                            <Button type="submit" variant="primary" disabled={isRestoring}>{__('Restore')}</Button>
                        </form>

                        {/* Existing backups */}
                        {(!backups || backups.length === 0) ? (
                            <p className="text-[13px] text-om-faint">{__('No backups found.')}</p>
                        ) : (
                            <div className="border border-om-line rounded-om divide-y divide-om-line">
                                {backups.map((backup) => (
                                    <div key={backup.filename} className="flex items-center justify-between gap-3 px-4 py-2.5 text-[13px]">
                                        <div className="min-w-0">
                                            <div className="font-mono text-om-ink truncate">{backup.filename}</div>
                                            <div className="text-om-faint text-[11.5px]">{(backup.size_bytes / (1024 * 1024)).toFixed(2)} MB · {new Date(backup.created_at).toLocaleString()}</div>
                                        </div>
                                        <div className="flex items-center gap-3 shrink-0">
                                            <a href={`/settings/backups/download/${backup.filename}`} className="text-[12.5px] font-semibold text-om-ink hover:underline">{__('Download')}</a>
                                            <button
                                                type="button"
                                                onClick={(e) => confirm({ title: __('Are you sure you want to restore the system from this backup? Current data will be overwritten.') }, () => handleRestoreSubmit(e, backup.filename))}
                                                disabled={isRestoring}
                                                className="text-[12.5px] font-semibold text-om-accent hover:underline disabled:opacity-50"
                                            >
                                                {__('Restore')}
                                            </button>
                                            <form method="POST" action={`/settings/backups/${backup.filename}`} onSubmit={(e) => { e.preventDefault(); const f = e.currentTarget; confirm({ title: __('Are you sure you want to delete this backup?') }, () => f.submit()); }}>
                                                <input type="hidden" name="_token" value={csrf_token} />
                                                <input type="hidden" name="_method" value="DELETE" />
                                                <button type="submit" className="text-[12.5px] font-semibold text-om-blocked hover:underline">{__('Delete')}</button>
                                            </form>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Reset System — destructive */}
                    <div className="bg-om-blocked-bg border border-om-blocked/20 rounded-om p-6">
                        <h2 className="text-[15px] font-semibold tracking-[-0.01em] text-om-blocked mb-1">{__('Reset System')}</h2>
                        <p className={`${HELP_CLASS} mb-4`}>
                            {__('Wipe all database records (production data, settings, configurations) and delete all uploaded attachments. The system will be restored to its initial state, and you will be logged out.')}
                        </p>
                        <form onSubmit={handleResetSubmit} className="space-y-4">
                            <Checkbox
                                checked={resetConfirm}
                                onChange={setResetConfirm}
                                label={__('I understand that this action is irreversible and all data will be permanently lost.')}
                            />
                            {resetConfirm && (
                                <div className="flex flex-wrap items-center gap-3">
                                    <input
                                        type="text"
                                        name="confirm_text"
                                        value={resetText}
                                        onChange={(e) => setResetText(e.target.value)}
                                        placeholder={__('Type RESET to confirm')}
                                        className="bg-om-card border border-om-line rounded-om-sm px-3 py-2 text-[13px] text-om-ink outline-none focus:border-om-blocked"
                                    />
                                    <Button type="submit" variant="danger" disabled={resetText !== 'RESET' || isResetting}>{__('Reset System')}</Button>
                                </div>
                            )}
                        </form>
                    </div>
                </div>
            )}

            {/* Blocking overlay while a restore/reset runs */}
            {(isResetting || isRestoring) && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                    <div className="bg-om-card border border-om-line rounded-om px-8 py-6 max-w-sm w-full text-center">
                        <div className="flex justify-center mb-4">
                            {(resetCountdown !== null || restoreCountdown !== null) ? (
                                <div className="w-16 h-16 rounded-full border-[3px] border-om-accent flex items-center justify-center text-2xl font-bold text-om-accent">
                                    {resetCountdown !== null ? resetCountdown : restoreCountdown}
                                </div>
                            ) : (
                                <div className="w-12 h-12 border-[3px] border-om-accent border-t-transparent rounded-full animate-spin" />
                            )}
                        </div>
                        <h3 className="text-[15px] font-semibold text-om-ink">
                            {(resetCountdown !== null || restoreCountdown !== null)
                                ? __('Redirecting...')
                                : (isResetting ? __('Resetting the system') : __('Restoring data'))}
                        </h3>
                        <p className={`${HELP_CLASS} mt-1`}>{statusMessage}</p>
                        {(resetCountdown !== null || restoreCountdown !== null) && (
                            <p className="text-[12px] text-om-accent mt-2">
                                {__('Redirecting to the login page in')} {resetCountdown !== null ? resetCountdown : restoreCountdown} {__('seconds...')}
                            </p>
                        )}
                    </div>
                </div>
            )}
            {dialog}
        </div>
    );
}

System.layout = (page) => <AppLayout>{page}</AppLayout>;
