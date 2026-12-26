import { useState, useEffect, useMemo, useCallback, useRef } from 'react';
import { ReactFlow, Background, Controls, MarkerType, Handle, Position, Panel, useNodesState, useEdgesState } from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import dagre from '@dagrejs/dagre';
import { Dropdown, useToast } from '@openmes/ui';
import { __ } from '../../lib/i18n';
import { csrf } from '../../lib/machineState';
import Tooltip from '../Tooltip';
import LinkEdge from './LinkEdge';
import { layoutKey } from './layoutKey';

/**
 * Routing graph editor for a process template. Steps are nodes; links are the
 * explicit routing (from → to = "to may start once from is done"). With no
 * links the implicit step-number chain is shown dotted. Drag from a step's
 * right handle to another's left handle to add a link, select a link and press
 * Delete to remove it. Cycles are refused server-side.
 *
 * `extra` draws more around the steps, read-only. All ids in it are strings.
 * Pass the same object until something in it changes (useMemo): a new one is
 * laid out again. With `focusSelected`, the view follows when that changes
 * where things are. Leave `extra` out, not null, while there is nothing to draw.
 * - nodes, edges: React Flow's, without positions. Both are needed, if empty.
 *   Give a node a `width` and a `height`. An edge can also go to or from a step.
 *   A step's id is its database id, a link's `l` or `i` and digits: prefix yours.
 * - arrange(placed): where everything goes, as {x, y} by id. Needed when there
 *   are nodes. `placed` has {x, y, width, height} of every step, and a step
 *   that is left out stays there.
 * - nodeTypes, edgeTypes (optional): what draws them. `step` and `link` are
 *   taken. Use constants, as React Flow asks.
 * - frame(stepIds, selectedId, positions) (optional): with `focusSelected`,
 *   the ids to show when these steps would be.
 */

const NODE_W = 220;
const NODE_H = 64;

function layout(steps, pairs) {
    const g = new dagre.graphlib.Graph();
    g.setDefaultEdgeLabel(() => ({}));
    g.setGraph({ rankdir: 'LR', nodesep: 30, ranksep: 70, marginx: 16, marginy: 16 });
    steps.forEach((s) => g.setNode(String(s.id), { width: NODE_W, height: NODE_H }));
    pairs.forEach(([a, b]) => g.setEdge(String(a), String(b)));
    dagre.layout(g);
    return Object.fromEntries(steps.map((s) => {
        const p = g.node(String(s.id));
        return [s.id, { x: p.x - NODE_W / 2, y: p.y - NODE_H / 2 }];
    }));
}

// Batch-step status → dot colour + label, for the operator's read-only copy of
// the graph (template steps carry no status and show nothing here).
const STATUS_DOT = {
    PENDING: ['bg-om-faint', 'Pending'],
    READY: ['bg-om-accent', 'Ready'],
    IN_PROGRESS: ['bg-om-running', 'In progress'],
    DONE: ['bg-om-done', 'Done'],
    SKIPPED: ['bg-om-done', 'Skipped'],
    BLOCKED: ['bg-om-blocked', 'Blocked'],
};

function StepNode({ data, selected, isConnectable }) {
    const { step, badge } = data;
    const status = step.status ? STATUS_DOT[step.status] ?? STATUS_DOT.PENDING : null;
    return (
        <div
            style={{ width: NODE_W }}
            className={`bg-om-card rounded-om border border-om-line2 shadow-sm px-3 py-2 ${selected ? 'ring-2 ring-om-accent' : ''}`}
        >
            <Handle type="target" position={Position.Left} isConnectable={isConnectable} className="!bg-om-faint !w-2.5 !h-2.5 !border-2 !border-om-card hover:!bg-om-accent" />
            <Handle type="source" position={Position.Right} isConnectable={isConnectable} className="!bg-om-faint !w-2.5 !h-2.5 !border-2 !border-om-card hover:!bg-om-accent" />
            <div className="flex items-center gap-2">
                <span className={`shrink-0 w-6 h-6 rounded-full text-xs font-bold flex items-center justify-center ${selected ? 'bg-om-accent text-white' : 'bg-om-chip text-om-accent'}`}>{step.step_number}</span>
                <div className="min-w-0 flex-1">
                    <p className="text-sm font-semibold text-om-ink truncate">{step.name}</p>
                    <p className="text-[11px] text-om-muted truncate">
                        {status && <span className={`inline-block w-2 h-2 rounded-full mr-1 align-middle ${status[0]}`} />}
                        {status && <span className={step.status === 'IN_PROGRESS' ? 'text-om-running' : ''}>{__(status[1])} · </span>}
                        {step.workstation?.name ?? step.workstation_type?.name ?? __('Any workstation')}
                        {step.variant_group ? ` · ${__('Variant')}: ${step.variant_group}` : ''}
                        {step.is_optional ? ` · ${__('Optional')}` : ''}
                    </p>
                </div>
                {badge != null && (
                    <span className="shrink-0 rounded-full bg-om-chip px-2 py-0.5 text-[11px] font-semibold text-om-muted">{badge}</span>
                )}
            </div>
        </div>
    );
}

const NODE_TYPES = { step: StepNode };
const EDGE_TYPES = { link: LinkEdge };

const NO_EXTRA = { nodes: [], edges: [] };
const EXTRA_NODE = { deletable: false, selectable: false, connectable: false, focusable: false, draggable: false };
const EXTRA_EDGE = { deletable: false, selectable: false, focusable: false };

function layoutWithExtra(steps, pairs, extra) {
    const positions = layout(steps, pairs);
    if (!extra.arrange || steps.length === 0) return positions;
    const placed = Object.fromEntries(Object.entries(positions).map(([id, at]) => [id, { ...at, width: NODE_W, height: NODE_H }]));
    return { ...positions, ...extra.arrange(placed) };
}

async function api(url, method, body) {
    const res = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    let json = null;
    try { json = await res.json(); } catch (_) { /* no body */ }
    return { ok: res.ok, json };
}

function firstError(json) {
    if (!json) return null;
    if (json.errors) { const f = Object.values(json.errors)[0]; return Array.isArray(f) ? f[0] : String(f); }
    return json.message ?? null;
}

// How many steps a focused view frames: the selected one plus its neighbours.
const FOCUS_WINDOW = 3;

/**
 * The steps to frame around `selectedId` — a run of FOCUS_WINDOW in step order,
 * shifted at either end so the first step shows 1–2–3, not an empty left half.
 */
function focusNodeIds(steps, selectedId) {
    const i = steps.findIndex((s) => s.id === selectedId);
    if (i < 0) return null;
    const start = Math.max(0, Math.min(i - 1, steps.length - FOCUS_WINDOW));
    return steps.slice(start, start + FOCUS_WINDOW).map((s) => ({ id: String(s.id) }));
}

export default function RoutingGraph({ steps, links: initialLinks, baseUrl, compact = false, height = 340, selectedId = null, onSelectStep, nodeBadge, focusSelected = false, extra = NO_EXTRA }) {
    // The backend advertises the link editor by sending a links array; while it
    // doesn't (the DAG-routing backend hasn't shipped), the graph is read-only:
    // the implicit chain renders, but nothing can be drawn or removed.
    const editable = Array.isArray(initialLinks);
    const toast = useToast();
    const [links, setLinks] = useState(initialLinks ?? []);
    useEffect(() => { setLinks(initialLinks ?? []); }, [initialLinks]);

    const explicit = links.length > 0;
    const [linkKind, setLinkKind] = useState('sequence');

    // Implicit chain when there are no links, so the editor never starts blank.
    const pairs = useMemo(() => (explicit
        ? links.filter((l) => l.kind !== 'rework').map((l) => [l.from, l.to])
        : steps.slice(1).map((s, i) => [steps[i].id, s.id])), [explicit, links, steps]);

    const stepsKey = `${steps.map((s) => s.id).join(',')}|${pairs.map((p) => p.join('-')).join(',')}`;
    const positions = useMemo(() => layoutWithExtra(steps, pairs, extra), [stepsKey, extra]); // eslint-disable-line react-hooks/exhaustive-deps
    // `extra` can also move the steps, and it places its own nodes around them.
    // A layout where anything lands somewhere new re-flows the whole graph, so
    // a dragged step never stays behind while the module's nodes move to the
    // new layout. A refresh that lays everything out the same keeps the drag.
    const placedAt = useMemo(() => layoutKey(positions), [positions]);
    const structureKey = `${stepsKey}|${placedAt}`;
    const lastKeyRef = useRef(structureKey);
    const nodeTypes = useMemo(() => ({ ...extra.nodeTypes, ...NODE_TYPES }), [extra.nodeTypes]);
    const edgeTypes = useMemo(() => ({ ...extra.edgeTypes, ...EDGE_TYPES }), [extra.edgeTypes]);

    const [nodes, setNodes, onNodesChange] = useNodesState([]);

    // Opt-in: zoom to the selected step's neighbourhood instead of the whole
    // routing, which on a long line shrinks every node past readability.
    // Clearing the selection zooms back out to everything.
    const flowRef = useRef(null);
    // The view follows what a new `extra` moves or adds, but not what a link moves.
    const framedAt = useMemo(() => JSON.stringify(positions), [extra]); // eslint-disable-line react-hooks/exhaustive-deps
    const frameRef = useRef(null);
    frameRef.current = extra.frame ? (ids) => extra.frame(ids, String(selectedId), positions) : null;
    // A module that adds or drops its framing rule re-frames the view even when
    // nothing moved. Only its presence counts: a module that rebuilds the same
    // rule on every data refresh must not re-pan the view each time.
    const hasFrame = Boolean(extra.frame);
    const fitOptions = useMemo(() => {
        const focus = focusSelected ? focusNodeIds(steps, selectedId) : null;
        if (!focus) return { padding: 0.2, maxZoom: 1.1 };
        if (!frameRef.current) return { nodes: focus, padding: 0.15, maxZoom: 1.5 };
        const ids = frameRef.current(focus.map((n) => n.id));
        return { nodes: ids.map((id) => ({ id })), padding: 0.15, maxZoom: 1.1 };
    }, [focusSelected, steps, selectedId, framedAt, hasFrame]);
    const firstFitRef = useRef(true);
    useEffect(() => {
        if (!focusSelected) return;
        // The first frame is ReactFlow's own `fitView` on mount; after that,
        // follow the selection with a short pan so it's clear where you went.
        if (firstFitRef.current) { firstFitRef.current = false; return; }
        const id = requestAnimationFrame(() => flowRef.current?.fitView({ ...fitOptions, duration: 300 }));
        return () => cancelAnimationFrame(id);
    }, [fitOptions, focusSelected]);
    const [edges, setEdges, onEdgesChange] = useEdgesState([]);

    useEffect(() => {
        // A structural change (reorder, link added/removed) re-flows the whole
        // graph; a data refresh keeps whatever the user dragged nodes to.
        const structureChanged = lastKeyRef.current !== structureKey;
        lastKeyRef.current = structureKey;
        setNodes((prev) => {
            const prevById = Object.fromEntries(prev.map((n) => [n.id, n]));
            const stepNodes = steps.map((s) => ({
                ...(prevById[String(s.id)] ?? {}),
                id: String(s.id),
                type: 'step',
                // Steps are created and removed in the rail, never by keyboard
                // on the canvas — without this, Delete removed the node
                // client-side only (and in edit mode cascaded real link DELETEs).
                deletable: false,
                position: (structureChanged ? null : prevById[String(s.id)]?.position) ?? positions[s.id] ?? { x: 0, y: 0 },
                selected: selectedId != null && s.id === selectedId,
                // Optional per-page annotation in the node's corner (e.g. the
                // BOM page's component count); null hides it.
                data: { step: s, badge: nodeBadge ? nodeBadge(s) : null },
            }));
            return [...stepNodes, ...extra.nodes.map((n) => ({
                ...n,
                ...EXTRA_NODE,
                // What React Flow adds. Anything else left out of `n` is gone.
                measured: prevById[n.id]?.measured,
                position: positions[n.id] ?? { x: 0, y: 0 },
            }))];
        });
        setEdges((prev) => {
            const selected = new Set(prev.filter((e) => e.selected).map((e) => e.id));
            const stepEdges = explicit
                ? links.map((l) => ({
                    id: `l${l.id}`,
                    source: String(l.from),
                    target: String(l.to),
                    type: 'link',
                    animated: true,
                    deletable: true,
                    selected: selected.has(`l${l.id}`),
                    markerEnd: { type: MarkerType.ArrowClosed, color: l.kind === 'rework' ? 'var(--om-blocked)' : 'var(--om-accent)' },
                    data: l.kind === 'rework'
                        ? { linkId: l.id, tone: 'danger', dashed: true, label: __('rework'), onRemove: () => removeLink(l.id) }
                        : { linkId: l.id, tone: 'accent', label: __('then'), onRemove: () => removeLink(l.id) },
                }))
                : pairs.map(([a, b]) => ({
                    id: `i${a}-${b}`,
                    source: String(a),
                    target: String(b),
                    type: 'link',
                    animated: true,
                    deletable: false,
                    selectable: false,
                    markerEnd: { type: MarkerType.ArrowClosed, color: 'var(--om-faint)' },
                    data: { tone: 'muted', dashed: true },
                }));
            // First, so the steps' own links are drawn over them.
            return [...extra.edges.map((e) => ({ ...e, ...EXTRA_EDGE })), ...stepEdges];
        });
    }, [steps, links, pairs, explicit, positions, structureKey, selectedId, nodeBadge, extra, setNodes, setEdges]); // eslint-disable-line react-hooks/exhaustive-deps

    const onConnect = useCallback(async ({ source, target }) => {
        if (!source || !target) return;
        const { ok, json } = await api(`${baseUrl}/step-links`, 'POST', { from_template_step_id: Number(source), to_template_step_id: Number(target), kind: linkKind });
        if (ok && Array.isArray(json?.data)) setLinks(json.data);
        else toast({ severity: 'error', title: __('Could not add the link.'), body: firstError(json) });
    }, [baseUrl, linkKind]); // eslint-disable-line react-hooks/exhaustive-deps

    const removeLink = async (linkId) => {
        const { ok, json } = await api(`${baseUrl}/step-links/${linkId}`, 'DELETE');
        if (ok && Array.isArray(json?.data)) setLinks(json.data);
        else toast({ severity: 'error', title: __('Could not remove the link.'), body: firstError(json) });
    };

    const onEdgesDelete = useCallback(async (deleted) => {
        for (const e of deleted) {
            if (e.data?.linkId) await removeLink(e.data.linkId);
        }
    }, [baseUrl]); // eslint-disable-line react-hooks/exhaustive-deps

    if (steps.length === 0) return null;

    const joinsSteps = ({ source, target }) => [source, target].every((id) => steps.some((s) => String(s.id) === id));

    const kindPicker = (
        <Tooltip
            label={__('The kind of the NEXT link you draw between two steps: sequence = the target waits for the source; rework (send back) = the source may be sent back to that earlier step for another pass (dashed red).')}
            placement="bottom"
        >
        <Dropdown
            size="sm"
            className="min-w-[200px]"
            value={linkKind}
            onChange={(v) => v && setLinkKind(v)}
            options={[
                { value: 'sequence', label: __('New link: sequence') },
                { value: 'rework', label: __('New link: rework (send back)') },
            ]}
            aria-label={__('New link kind')}
        />
        </Tooltip>
    );

    const canvas = (
        <ReactFlow
            nodes={nodes}
            edges={edges}
            nodeTypes={nodeTypes}
            edgeTypes={edgeTypes}
            onNodesChange={onNodesChange}
            onEdgesChange={onEdgesChange}
            // Checked twice: a handle's own isValidConnection replaces this one.
            onConnect={editable ? (link) => joinsSteps(link) && onConnect(link) : undefined}
            isValidConnection={joinsSteps}
            onEdgesDelete={editable ? onEdgesDelete : undefined}
            onNodeClick={onSelectStep ? (_, node) => node.type === 'step' && onSelectStep(Number(node.id)) : undefined}
            nodesDraggable
            nodesConnectable={editable}
            edgesReconnectable={false}
            deleteKeyCode={editable ? ['Backspace', 'Delete'] : null}
            elementsSelectable
            fitView
            fitViewOptions={fitOptions}
            onInit={(instance) => { flowRef.current = instance; }}
            proOptions={{ hideAttribution: true }}
            minZoom={0.2}
        >
            <Background gap={24} color="var(--om-line2)" />
            <Controls showInteractive={false} />
            {compact && editable && <Panel position="top-right">{kindPicker}</Panel>}
        </ReactFlow>
    );

    if (compact) {
        // Strip mode for the master–detail page: no heading, the kind picker
        // floats over the canvas, the frame comes from the parent.
        return <div style={{ height }} className="bg-om-panel">{canvas}</div>;
    }

    return (
        <div className="mb-8">
            <div className="flex items-center gap-3 mb-2 flex-wrap">
                <h2 className="text-xl font-bold text-om-ink">{__('Routing graph')}</h2>
                <span className="text-sm text-om-muted flex-1 min-w-[240px]">
                    {explicit
                        ? __('Explicit routing — a step waits for every incoming link; several outgoing links run in parallel. Steps without any link start immediately.')
                        : editable
                            ? __('Implicit sequence — draw a link between two steps to switch to explicit routing.')
                            : __('Implicit sequence — steps run in order.')}
                </span>
                {editable && kindPicker}
            </div>
            <div style={{ height }} className="rounded-om border border-om-line2 bg-om-panel overflow-hidden">
                {canvas}
            </div>
        </div>
    );
}
