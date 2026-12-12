import { describe, expect, it } from 'vitest';

import { SUPERVISOR_GROUPS, SUPERVISOR_LINKS, withGrantedAdminTabs } from './supervisorNav';

// As the server sends them (auth.user.accessibleTabLinks), prefixes from TabRegistry.
const TABS = {
    dashboard: { key: 'dashboard', label: 'Dashboard', url: '/admin/dashboard', prefixes: ['/admin/dashboard'] },
    schedule: { key: 'schedule', label: 'Schedule', url: '/admin/schedule', prefixes: ['/admin/schedule'] },
    orders: { key: 'orders', label: 'Orders', url: '/admin/work-orders', prefixes: ['/admin/work-orders', '/admin/work-order-change-requests'] },
    order_data: { key: 'order_data', label: 'Customers & order data', url: '/admin/customers', prefixes: ['/admin/customers', '/admin/priority-rules'] },
    import: { key: 'import', label: 'Import', url: '/admin/import', prefixes: ['/admin/import'] },
    reports: { key: 'reports', label: 'Reports', url: '/admin/reports', prefixes: ['/admin/reports'] },
    shift_monitor: { key: 'shift_monitor', label: 'Shift Monitor', url: '/admin/shift-monitor', prefixes: ['/admin/shift-monitor', '/admin/shift-overview', '/admin/shift-board'] },
    production: { key: 'production', label: 'Production', url: '/admin/product-types', prefixes: ['/admin/product-types', '/admin/lot-sequences'] },
    quality: { key: 'quality', label: 'Issues & reasons', url: '/admin/issues', prefixes: ['/admin/issues', '/admin/scrap-reasons', '/admin/downtime-reasons'] },
    packaging: { key: 'packaging', label: 'Packaging', url: '/admin/pallets', prefixes: ['/admin/pallets', '/admin/pallet-movements', '/admin/shipments'] },
    materials: { key: 'materials', label: 'Materials & tracing', url: '/admin/materials', prefixes: ['/admin/materials'] },
    machine_counters: { key: 'machine_counters', label: 'Machine counters', url: '/admin/connectivity/counters', prefixes: ['/admin/connectivity/counters'] },
    hr: { key: 'hr', label: 'HR', url: '/admin/workers', prefixes: ['/admin/workers'] },
};

const grant = (keys, options = {}) => withGrantedAdminTabs(SUPERVISOR_GROUPS, keys.map((key) => TABS[key]), { links: SUPERVISOR_LINKS, ...options });
const panel = (groups) => groups.find((group) => group.key === 'supervisor-admin-panel');

describe('supervisor nav: admin tabs granted in Settings → Access (#349)', () => {
    it('lists a granted admin tab in an "Admin panel" group', () => {
        expect(panel(grant(['schedule'])).children).toEqual([
            expect.objectContaining({ label: 'Schedule', href: '/admin/schedule', tab: 'schedule' }),
        ]);
    });

    it('adds no group when nothing is granted, or the grant is revoked', () => {
        expect(withGrantedAdminTabs(SUPERVISOR_GROUPS, [])).toBe(SUPERVISOR_GROUPS);
        expect(withGrantedAdminTabs(SUPERVISOR_GROUPS, undefined)).toBe(SUPERVISOR_GROUPS);
        expect(withGrantedAdminTabs(SUPERVISOR_GROUPS, null)).toBe(SUPERVISOR_GROUPS);
    });

    it('leaves out tabs whose every page the supervisor has under /supervisor', () => {
        // Supervisors hold `orders` by default; /supervisor/work-orders covers it.
        expect(panel(grant(['dashboard', 'orders', 'order_data', 'import', 'reports', 'shift_monitor']))).toBeUndefined();
    });

    it('does not repeat the Issues screen the supervisor already has, but keeps the reasons pages', () => {
        const quality = panel(grant(['quality'])).children[0];

        expect(quality.href).toBe('/admin/scrap-reasons');
        expect(quality.match).toEqual(['/admin/scrap-reasons', '/admin/downtime-reasons']);
    });

    it('keeps a distinct destination of a tab that shares one page', () => {
        // Shipments exist under /supervisor, pallets do not.
        expect(panel(grant(['packaging'])).children[0]).toMatchObject({ href: '/admin/pallets', match: ['/admin/pallets', '/admin/pallet-movements'] });
    });

    it('does not repeat a tab the tree already links to', () => {
        expect(panel(grant(['materials', 'machine_counters', 'hr'])).children.map((child) => child.tab)).toEqual(['hr']);
    });

    it('never points the group at a page a module hides', () => {
        const group = panel(grant(['schedule', 'production'], { hidden: ['/admin/schedule'] }));

        expect(group.href).toBe('/admin/product-types');
        expect(group.match).not.toContain('/admin/schedule');
        expect(group.children.map((child) => child.tab)).toEqual(['production']);
    });

    it('adds no group when a module hides every granted page', () => {
        expect(grant(['schedule'], { hidden: ['/admin/schedule'] })).toBe(SUPERVISOR_GROUPS);
    });

    it('falls back to the tab address when the server sends no pages', () => {
        const group = panel(withGrantedAdminTabs(SUPERVISOR_GROUPS, [{ key: 'hr', label: 'HR', url: '/admin/workers' }]));

        expect(group.children[0].href).toBe('/admin/workers');
    });

    it('skips a tab without an address', () => {
        expect(withGrantedAdminTabs(SUPERVISOR_GROUPS, [{ key: 'hr', label: 'HR', url: null }])).toBe(SUPERVISOR_GROUPS);
    });

    it('does not change the groups or the links it is given', () => {
        const groups = structuredClone(SUPERVISOR_GROUPS);
        const links = [TABS.schedule];
        const before = { groups: structuredClone(groups), links: structuredClone(links) };

        withGrantedAdminTabs(groups, links);

        expect(groups).toEqual(before.groups);
        expect(links).toEqual(before.links);
    });
});
