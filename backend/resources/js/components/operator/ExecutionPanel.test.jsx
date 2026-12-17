import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { TimeRows } from './ExecutionPanel';

const core = { labor_minutes: 12, machine_minutes: 0, clocked_on: false, operators_on: 0, machine_running: false };
const draw = (t, running = true) => renderToStaticMarkup(<TimeRows t={t} running={running} busy={() => false} onTime={() => {}} />);

describe('TimeRows', () => {
    it("has core's clock on button when no module adds anything", () => {
        const html = draw(core);

        expect(html).toContain('Clock on');
        expect(html).not.toContain('<a ');
    });

    it("shows a module's note and its link in place of core's button", () => {
        const html = draw({
            ...core, clocked_on: true, operators_on: 2,
            labor_note: 'Shared between 3 orders', labor_link: { label: 'Open group', url: '/operator/groups/7' },
        });

        expect(html).toContain('2 clocked on · Shared between 3 orders');
        expect(html).toContain('href="/operator/groups/7"');
        expect(html).not.toContain('Clock off');
        // The machine's own button stays.
        expect(html).toContain('Start machine');
    });

    it("keeps core's button when the link is not a safe one", () => {
        const html = draw({ ...core, labor_link: { label: 'Open', url: 'javascript:alert(1)' } });

        expect(html).toContain('Clock on');
        expect(html).not.toContain('javascript:');
    });

    it('offers neither once the step no longer runs', () => {
        const html = draw({ ...core, labor_link: { label: 'Open group', url: '/operator/groups/7' } }, false);

        expect(html).not.toContain('Open group');
        expect(html).not.toContain('Clock on');
    });
});
