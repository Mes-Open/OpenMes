import { usePage } from '@inertiajs/react';
import { Replaceable } from '../lib/hooks';

export const QUANTITY_FIELD_HOOK = 'display.operator.quantity_field';

function PlainInput({ variant, onChange, ...rest }) {
    return <input type="number" {...rest} onChange={(e) => onChange(e.target.value)} />;
}

/**
 * The operator's number input.
 *
 * A module may replace every one of them on a page by contributing a component
 * to `display.operator.quantity_field` (a keypad for gloved hands, say). The
 * controller resolves that point into the page's `hooks` prop, so this reads it
 * from the page rather than having it threaded through every form.
 *
 * Contract, identical for the plain input and a module's component:
 *   value     the current value (string, as an <input> holds it)
 *   onChange  called with the new value — the value, not an event
 *   variant   'big' (a modal's single hero field) or 'compact' (inline forms)
 * Every other prop (aria-label, min, max, step, placeholder, required,
 * className, …) is passed through, but `name`, `hooks` and `as`, which are
 * <Replaceable>'s.
 *
 * With nothing contributed — a community install — this is exactly the
 * <input type="number"> it replaced. It is also what a module's component that
 * fails to render gives way to.
 */
export default function QuantityField({ variant = 'compact', ...rest }) {
    const { hooks } = usePage().props;

    return <Replaceable {...rest} variant={variant} name={QUANTITY_FIELD_HOOK} hooks={hooks} as={PlainInput} />;
}
