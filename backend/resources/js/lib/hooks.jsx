// Renders what an installed module contributed to a named point on a page.
//
// The server side is App\Extension\HookRegistry: a controller resolves the hook
// points its page offers and hands them over as the `hooks` prop. On an
// installation with no modules that prop is `{}` and every <Hook> renders null,
// which is why a core page can offer extension points at no cost.
//
// A contribution either names a component the module ships, or carries plain
// fields that render as a standard card — so a module can contribute without
// shipping any JSX at all.

import { Component } from 'react';
import { findHookComponent } from './hookComponents';
import { isSafeHref } from './moduleCards';

// Same target as the page glob in app.jsx (backend/modules), one directory
// deeper because this file sits in lib/: matches nothing, and yields {}, when
// no module is installed.
const moduleComponents = import.meta.glob('../../../modules/*/resources/js/Components/**/*.jsx', { eager: true });

/**
 * Resolve 'ext:Example/LinePicker' to the component a module ships at
 * `resources/js/Components/Example/LinePicker.jsx`, whether it was there when
 * this app was built or installed afterwards.
 */
export function resolveHookComponent(name) {
    return findHookComponent(name, moduleComponents, globalThis.__OPENMES_COMPONENTS__);
}

/** A contribution that names no component: the same fields a dashboard widget carries. */
function GenericCard({ title, metric, body, href, external }) {
    const content = (
        <>
            {title && <div className="text-[13px] font-medium text-om-ink">{title}</div>}
            {metric && <div className="text-[20px] font-semibold text-om-ink mt-0.5">{metric}</div>}
            {body && <div className="text-om-muted text-[12.5px] mt-1">{body}</div>}
        </>
    );

    // The server already drops an unsafe link; checked again so a javascript:
    // or other-host href never reaches an <a> whatever sent it.
    if (! isSafeHref(href)) {
        return <div className="rounded-om border border-om-line p-3">{content}</div>;
    }

    return (
        <a
            href={href}
            {...(external ? { rel: 'noreferrer' } : {})}
            className="block rounded-om border border-om-line p-3 hover:bg-om-chip"
        >
            {content}
        </a>
    );
}

/** Components already reported as missing: a page asks for them on every render. */
const reported = new Set();

function reportMissing(component, name) {
    const message = `Hook component not found: ${component} (${name})`;

    if (! reported.has(message)) {
        reported.add(message);
        console.warn(message);
    }
}

/**
 * Shows `fallback` once something in `children` fails to render, so a module's
 * component never takes the page with it. It stays until the page is opened
 * again: trying once more would replace `fallback`, and lose what the user did
 * in it. With `retryOn` there is nothing to lose: a new value of it tries again.
 */
class OrFallback extends Component {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidCatch(error) {
        console.error(`[openmes] ${this.props.name}: a module's component failed (${this.props.component ?? 'card'}).`, error);
        this.props.onFail?.();
    }

    componentDidUpdate(before, was) {
        // Not when that very change made it fail.
        if (was.failed && this.state.failed && before.retryOn !== this.props.retryOn) {
            this.setState({ failed: false });
        }
    }

    render() {
        return this.state.failed ? this.props.fallback : this.props.children;
    }
}

/**
 * Everything contributed to one hook point.
 *
 * Any prop other than `name`/`hooks`/`onFail` is passed to each contributed
 * component as page context, so a module's component can read the record it is
 * rendered for. One that fails to render is left out; the rest of the page
 * stays. `onFail` is then called, for a page that has to show its own control.
 */
export function Hook({ name, hooks, onFail, ...context }) {
    const contributions = hooks?.[name];

    if (! contributions?.length) {
        return null;
    }

    return contributions.map((contribution, i) => {
        const { component, props = {}, ...fields } = contribution;
        const Contributed = component ? resolveHookComponent(component) : GenericCard;

        // A module that named a component this installation does not have. Say
        // so quietly rather than crashing the page it was contributing to.
        if (! Contributed) {
            reportMissing(component, name);

            return null;
        }

        // Another contribution in this one's place gets its chance.
        return (
            <OrFallback key={i} name={name} component={component} fallback={null} onFail={onFail} retryOn={JSON.stringify(contribution)}>
                <Contributed {...fields} {...props} {...context} />
            </OrFallback>
        );
    });
}

/** True when anything was contributed — for deciding whether to draw a wrapper. */
export function hasHook(hooks, name) {
    return Boolean(hooks?.[name]?.length);
}

/**
 * True when at least one contribution will actually render: it names no
 * component (a generic card) or one this installation has, compiled in or
 * registered at runtime. A hook point that REPLACES a core control asks this
 * rather than hasHook(), so a module whose component is missing never leaves
 * the operator with nothing.
 */
export function hasRenderableHook(hooks, name) {
    return (hooks?.[name] ?? []).some((c) => ! c.component || resolveHookComponent(c.component) !== null);
}

/**
 * A core control a module may replace. The first contribution whose component
 * this installation has is drawn instead of `as`, with the same props. Anything
 * else contributed here is ignored, and if that component fails to render, the
 * core control takes its place.
 */
export function Replaceable({ name, hooks, as: Core, ...props }) {
    const contribution = (hooks?.[name] ?? []).filter((c) => c.component).filter((c) => {
        const found = resolveHookComponent(c.component) !== null;

        if (! found) {
            reportMissing(c.component, name);
        }

        return found;
    })[0];
    const core = <Core {...props} />;

    if (! contribution) {
        return core;
    }

    const Replacement = resolveHookComponent(contribution.component);

    return (
        <OrFallback name={name} component={contribution.component} fallback={core}>
            <Replacement {...contribution.props} {...props} />
        </OrFallback>
    );
}
