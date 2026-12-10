/**
 * Supervisor sidebar navigation.
 *
 * A supervisor has their own route tree under `/supervisor`, and this is the
 * only menu they see — the admin nav (`adminNav.js`) belongs to `/admin`, which
 * supervisors cannot reach. Keeping the two apart is the point: a shift
 * supervisor's job is the floor in front of them, not the plant's configuration,
 * and a menu that mixed the two would keep sending them somewhere they'd be
 * refused.
 *
 * Every entry here must resolve to a real `/supervisor` route (routes/web.php,
 * `supervisor.*`). Screens shared with the admin section are the same controller
 * and the same React page mounted under both prefixes — see
 * `App\Http\Controllers\Concerns\ServesBothSections`.
 *
 * Shape matches adminNav's: `ADMIN_LINKS`-style flat entries and
 * `ADMIN_GROUPS`-style collapsible groups, so `AppLayout` renders either tree
 * with the same components. No `tab` keys — access is the route group's
 * `role:Supervisor|Admin` middleware, not the per-tab admin matrix.
 *
 * An entry for an optional feature module carries `module: '<key>'` and is
 * hidden when an admin has switched that module off, matching what the routes
 * do (`module:` middleware) and what the admin tree gets via its tab keys.
 *
 * The one exception to "no tab keys": an admin page a supervisor holds only
 * when an admin ticks it for them in Settings → Access. Such an entry carries
 * `tab: '<key>'`, points at its /admin URL (TabAccessMiddleware lets the grant
 * through), and is shown only to a user holding that tab.
 */

export const SUPERVISOR_LINKS = [
    {
        key: 'supervisor-dashboard',
        label: 'Dashboard',
        href: '/supervisor/dashboard',
        lucide: 'layout-dashboard',
        match: ['/supervisor/dashboard'],
    },
    {
        key: 'supervisor-shift-overview',
        label: 'Line Overview',
        href: '/supervisor/shift-overview',
        lucide: 'layout-list',
        match: ['/supervisor/shift-overview'],
    },
    {
        key: 'supervisor-shift-monitor',
        label: 'Shift Monitor',
        href: '/supervisor/shift-monitor',
        lucide: 'activity',
        match: ['/supervisor/shift-monitor'],
    },
    {
        key: 'supervisor-shift-board',
        label: 'Plant Board',
        href: '/supervisor/shift-board',
        lucide: 'layout-grid',
        match: ['/supervisor/shift-board'],
    },
    {
        // Supervisors may work the operator screens (route group
        // `role:Operator|Supervisor|Admin`); without a link they had to type the URL.
        key: 'supervisor-operator-panel',
        label: 'Operator panel',
        href: '/operator/select-line',
        lucide: 'monitor-smartphone',
        match: ['/operator'],
    },
];

export const SUPERVISOR_GROUPS = [
    {
        key: 'supervisor-orders',
        label: 'Orders',
        lucide: 'clipboard-list',
        href: '/supervisor/work-orders',
        match: [
            '/supervisor/work-orders', '/supervisor/customers',
            '/supervisor/priority-rules', '/supervisor/import',
        ],
        children: [
            { label: 'All Orders', href: '/supervisor/work-orders', match: ['/supervisor/work-orders'], lucide: 'list' },
            { label: 'Customers', href: '/supervisor/customers', match: ['/supervisor/customers'], lucide: 'users' },
            { label: 'Priority Settings', href: '/supervisor/priority-rules', match: ['/supervisor/priority-rules'], lucide: 'sliders-horizontal' },
            { label: 'Import', href: '/supervisor/import', match: ['/supervisor/import'], lucide: 'file-up' },
        ],
    },
    {
        key: 'supervisor-production',
        label: 'Production',
        lucide: 'factory',
        href: '/supervisor/issues',
        match: ['/supervisor/issues', '/supervisor/quality-tasks', '/supervisor/shift-handover', '/admin/connectivity/counters', '/supervisor/work-order-change-requests'],
        children: [
            { label: 'Change requests', href: '/supervisor/work-order-change-requests', match: ['/supervisor/work-order-change-requests'], lucide: 'git-pull-request' },
            { label: 'Issues', href: '/supervisor/issues', match: ['/supervisor/issues'], lucide: 'triangle-alert', module: 'quality' },
            { label: 'Quality Tasks', href: '/supervisor/quality-tasks', match: ['/supervisor/quality-tasks'], lucide: 'clipboard-check', module: 'quality' },
            { label: 'Shift Handover', href: '/supervisor/shift-handover', match: ['/supervisor/shift-handover'], lucide: 'arrow-left-right' },
            { label: 'Machine counters', href: '/admin/connectivity/counters', match: ['/admin/connectivity/counters'], lucide: 'gauge', tab: 'machine_counters' },
        ],
    },
    {
        // Admin pages a supervisor holds only through the `materials` tab grant
        // (Settings → Access) — hidden for everyone without it.
        key: 'supervisor-materials',
        label: 'Materials & tracing',
        lucide: 'layers',
        href: '/admin/traceability',
        match: ['/admin/traceability', '/admin/material-lots', '/admin/materials'],
        children: [
            { label: 'Traceability', href: '/admin/traceability', match: ['/admin/traceability'], tab: 'materials', lucide: 'route' },
            { label: 'Material Lots', href: '/admin/material-lots', match: ['/admin/material-lots'], tab: 'materials', lucide: 'layers' },
            { label: 'Materials', href: '/admin/materials', match: ['/admin/materials'], tab: 'materials', lucide: 'package' },
        ],
    },
    {
        // Scan-to-load verification (#400): plan loads, then follow the dock.
        key: 'supervisor-logistics',
        label: 'Logistics',
        lucide: 'truck',
        href: '/supervisor/shipments',
        match: ['/supervisor/shipments', '/logistics/loading'],
        module: 'packaging',
        children: [
            { label: 'Shipments', href: '/supervisor/shipments', match: ['/supervisor/shipments'], lucide: 'truck' },
            { label: 'Loading terminal', href: '/logistics/loading', match: ['/logistics/loading'], lucide: 'scan-barcode' },
        ],
    },
    {
        key: 'supervisor-reports',
        label: 'Reports',
        lucide: 'chart-column',
        href: '/supervisor/reports',
        match: ['/supervisor/reports'],
        module: 'reports',
        children: [
            { label: 'Work Order History', href: '/supervisor/reports', match: ['/supervisor/reports'], exact: true, lucide: 'history' },
        ],
    },
];

/**
 * Admin tabs whose pages the supervisor tree already covers with its own
 * `/supervisor` routes (dashboard, orders and change requests, customers and
 * priority rules, import, reports, the shift screens). A grant of one of these
 * adds no link: the supervisor already has the screen.
 */
const NATIVE_TABS = ['dashboard', 'orders', 'order_data', 'import', 'reports', 'shift_monitor'];

const TAB_ICONS = {
    alerts: 'bell',
    schedule: 'calendar-range',
    production: 'factory',
    advanced_reports: 'chart-column',
    product_engineering: 'drafting-compass',
    warehouse: 'warehouse',
    companies: 'building-2',
    quality: 'circle-alert',
    structure: 'network',
    hr: 'users',
    maintenance: 'wrench',
    connectivity: 'radio',
    webhooks: 'webhook',
    admin: 'shield',
    modules: 'puzzle',
    packaging: 'package',
};

/** Tab keys some entry of the tree already links to (`tab: '<key>'`). */
function linkedTabs(nodes, found = new Set()) {
    for (const node of nodes ?? []) {
        if (node.tab) found.add(node.tab);
        if (node.children) linkedTabs(node.children, found);
    }

    return found;
}

/**
 * Append an "Admin panel" group listing every admin tab granted to this
 * supervisor in Settings → Access (#349). The grant already lets the pages
 * through (TabAccessMiddleware), but without a link the supervisor had to know
 * the address. Tabs the tree covers natively, or already links to, are left
 * out; with nothing left the tree is returned as it was.
 *
 * `tabLinks` is the server's `auth.user.accessibleTabLinks` — already limited
 * to the tabs the user holds and the modules that are on.
 */
export function withGrantedAdminTabs(groups, tabLinks) {
    const linked = linkedTabs(groups);
    const extra = (Array.isArray(tabLinks) ? tabLinks : [])
        .filter((tab) => tab?.url && ! NATIVE_TABS.includes(tab.key) && ! linked.has(tab.key));

    if (extra.length === 0) {
        return groups;
    }

    return [
        ...groups,
        {
            key: 'supervisor-admin-panel',
            label: 'Admin panel',
            lucide: 'shield-check',
            href: extra[0].url,
            match: extra.map((tab) => tab.url),
            children: extra.map((tab) => ({
                label: tab.label,
                href: tab.url,
                match: [tab.url],
                tab: tab.key,
                lucide: TAB_ICONS[tab.key] ?? 'layout-grid',
            })),
        },
    ];
}
