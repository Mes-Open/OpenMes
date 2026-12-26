import { mkdirSync, mkdtempSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { runInNewContext } from 'node:vm';

import { build } from 'vite';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';

import { openmesModule } from '@openmes/module';

import { findHookComponent } from './hookComponents';

// A module installed from a ZIP is one script, built on its own. This builds
// one and runs it as the browser would.
describe('a module built on its own', () => {
    let root;
    let script;

    beforeAll(async () => {
        root = realpathSync(mkdtempSync(join(tmpdir(), 'openmes-module-')));
        const write = (path, content) => {
            mkdirSync(join(root, path, '..'), { recursive: true });
            writeFileSync(join(root, path), content);
        };
        write('module.json', JSON.stringify({ name: 'Example', version: '1.0.0' }));
        write('resources/js/Pages/example/Index.jsx', 'export default () => "page";');
        write('resources/js/Components/Example/Components/Graph.jsx', `
            import { Position } from '@xyflow/react';
            import RoutingGraph from '@core/components/flow/RoutingGraph';
            export default () => [RoutingGraph, Position.Left];
        `);

        const { output } = await build({
            root,
            configFile: false,
            logLevel: 'silent',
            build: { write: false },
            plugins: [openmesModule()],
        });
        script = output.find((file) => file.fileName === 'Example.js').code;
    });

    afterAll(() => rmSync(root, { recursive: true, force: true }));

    const run = (window) => {
        runInNewContext(script, { window, ...window });

        return window;
    };

    it('registers its pages and components, which use what core shares', () => {
        const window = run({
            __OPENMES__: {
                xyflow: { __esModule: true, Position: { Left: 'left' } },
                core: { RoutingGraph: { __esModule: true, default: 'core graph' } },
            },
            __OPENMES_PAGES__: { 'other/Index': 'kept' },
            __OPENMES_COMPONENTS__: { 'Other/Graph': 'kept' },
        });

        expect(Object.keys(window.__OPENMES_PAGES__)).toEqual(['other/Index', 'example/Index']);
        expect(Object.keys(window.__OPENMES_COMPONENTS__)).toEqual(['Other/Graph', 'Example/Components/Graph']);

        const Graph = findHookComponent('ext:Example/Components/Graph', {}, window.__OPENMES_COMPONENTS__);
        expect([...Graph()]).toEqual(['core graph', 'left']);
    });

    it('still adds its pages on an older core, which shares less', () => {
        const window = run({ __OPENMES__: { core: {} } });

        expect(Object.keys(window.__OPENMES_PAGES__)).toEqual(['example/Index']);
    });
});
