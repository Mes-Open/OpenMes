import { useEffect, useState } from 'react';
import { apiGet } from '../../../lib/http';
import { __, formatNumber } from '../../../lib/i18n';

/**
 * Under the planned quantity of a new order: how much of the product there is
 * material for once the planned orders have taken theirs. It informs and never
 * blocks — material may arrive before the order starts.
 *
 * `active` is off while the form is kept in a closed drawer: opening it again
 * asks again, as the plan may have changed meanwhile.
 */
export default function ProducibleHint({ url, data, active = true }) {
    const productTypeId = data.product_type_id;
    const params = new URLSearchParams({ product_type_id: productTypeId || '' });
    (data.bom_template_ids || []).forEach((id) => params.append('bom_template_ids[]', id));
    const query = productTypeId ? `${url}?${params}` : null;

    // Kept with the query it answers, so a changed product never shows the
    // previous one's figure while the new one loads.
    const [answer, setAnswer] = useState(null);

    useEffect(() => {
        if (!query || !active) return undefined;
        const controller = new AbortController();
        (async () => {
            try {
                const response = await apiGet(query, { signal: controller.signal });
                setAnswer({ query, result: response.ok ? (await response.json()).data : null });
            } catch {
                if (!controller.signal.aborted) setAnswer({ query, result: null });
            }
        })();
        return () => {
            controller.abort();
            setAnswer(null);
        };
    }, [query, active]);

    if (!query) return null;

    const ready = answer?.query === query;
    const result = ready ? answer.result : null;
    // A role kept from the recipe (#344) gets no answer to show.
    if (result?.recipe_hidden) return null;
    const short = result?.quantity != null && Number(data.planned_qty || 0) > result.quantity;

    return (
        <p role="status" className={`mt-1 text-[12px] ${short || result?.quantity === 0 ? 'text-om-downtime' : 'text-om-muted'}`}>
            {ready ? message(result) : __('Checking material…')}
        </p>
    );
}

/** Why there is no figure, as on Schedule → What we can make. */
function reasonText(reason) {
    switch (reason) {
        case 'no_process': return __('No active process, so there is no bill of materials to check.');
        case 'deleted_material': return __('A material in its bill of materials has been deleted.');
        case 'only_products': return __('Its bill of materials names only other products.');
        default: return __('This product has no materials in its bill of materials, so material is not checked.');
    }
}

function message(result) {
    if (!result) return __('Material could not be checked.');
    if (result.quantity == null) return reasonText(result.reason);

    const limit = result.limited_by;
    const material = limit.material_name || limit.material_code || '?';
    const unchecked = (result.unchecked ?? []).length > 0
        ? ` ${__('Not checked: :products', { products: result.unchecked.map((name) => name ?? __('a deleted product')).join(', ') })}`
        : '';
    if (!limit.material_exists) return __('No material: :material is not in the stock list.', { material }) + unchecked;

    return __('Material for up to :qty :unit after planned orders; :material runs out first (:available :left_unit left).', {
        qty: formatNumber(result.quantity),
        unit: __(result.unit_of_measure),
        material,
        // As exact as stock is kept: a little glue left is not none.
        available: formatNumber(limit.available_qty, { maximumFractionDigits: 4 }),
        left_unit: limit.unit_of_measure ? __(limit.unit_of_measure) : '',
    }) + unchecked;
}
