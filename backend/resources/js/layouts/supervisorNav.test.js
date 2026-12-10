import { describe, expect, it } from 'vitest';

import { SUPERVISOR_GROUPS, withGrantedAdminTabs } from './supervisorNav';

const tab = (key, label = key, url = `/admin/${key}`) => ({ key, label, url });
const panel = (groups) => groups.find((group) => group.key === 'supervisor-admin-panel');

describe('supervisor nav: admin tabs granted in Settings → Access (#349)', () => {
    it('lists a granted admin tab in an "Admin panel" group', () => {
        const groups = withGrantedAdminTabs(SUPERVISOR_GROUPS, [tab('schedule', 'Schedule', '/admin/schedule')]);

        expect(panel(groups).children).toEqual([
            expect.objectContaining({ label: 'Schedule', href: '/admin/schedule', tab: 'schedule' }),
        ]);
    });

    it('adds no group when nothing is granted, or the grant is revoked', () => {
        expect(withGrantedAdminTabs(SUPERVISOR_GROUPS, [])).toBe(SUPERVISOR_GROUPS);
        expect(withGrantedAdminTabs(SUPERVISOR_GROUPS, undefined)).toBe(SUPERVISOR_GROUPS);
        expect(withGrantedAdminTabs(SUPERVISOR_GROUPS, null)).toBe(SUPERVISOR_GROUPS);
    });

    it('leaves out tabs the supervisor already has as their own screens', () => {
        // Supervisors hold `orders` by default; /supervisor/work-orders covers it.
        const groups = withGrantedAdminTabs(SUPERVISOR_GROUPS, [tab('orders'), tab('dashboard'), tab('import')]);

        expect(panel(groups)).toBeUndefined();
    });

    it('does not repeat a tab the tree already links to', () => {
        const groups = withGrantedAdminTabs(SUPERVISOR_GROUPS, [tab('materials'), tab('machine_counters'), tab('hr')]);

        expect(panel(groups).children.map((child) => child.tab)).toEqual(['hr']);
    });

    it('skips a tab without an address', () => {
        expect(withGrantedAdminTabs(SUPERVISOR_GROUPS, [{ key: 'hr', label: 'HR', url: null }])).toBe(SUPERVISOR_GROUPS);
    });

    it('does not change the groups or the links it is given', () => {
        const groups = structuredClone(SUPERVISOR_GROUPS);
        const links = [tab('schedule')];
        const before = { groups: structuredClone(groups), links: structuredClone(links) };

        withGrantedAdminTabs(groups, links);

        expect(groups).toEqual(before.groups);
        expect(links).toEqual(before.links);
    });
});
