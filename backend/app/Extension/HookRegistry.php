<?php

namespace App\Extension;

use Illuminate\Support\Facades\Log;

/**
 * Display hooks — named points on a page where a module may contribute something.
 *
 * The UI is React/Inertia, so there is no template to splice into: a contribution
 * is STRUCTURED DATA that travels to the browser as a page prop and is rendered by
 * the generic <Hook> component. This is WidgetRegistry generalised from three
 * dashboard zones to arbitrary named points, and the same safety rule applies —
 * every value is escaped by React, there is no raw HTML anywhere in the path.
 *
 * Registered as a singleton (AppServiceProvider): modules listen once, in their
 * provider's boot(), and a scoped binding would forget those listeners after the
 * first request under Octane. So never call listen() while handling a request -
 * the worker keeps the registry, and the listener (with whatever it captured,
 * a user included) would run for every later request too. Per-request decisions
 * belong inside the listener, which gets the request's context as its argument.
 *
 * `component` names a file under the module's resources/js/Components. A module
 * that was present when the core frontend was built has it compiled in. One
 * INSTALLED FROM A ZIP registers it at runtime from its own script, so that
 * script must be built with an @openmes/module that does this. ⚠️ If neither has
 * it, the region stays empty, or keeps core's control if the point replaces one
 * (<Hook> and <Replaceable> say so in the browser console). Contribute the data
 * fields instead where core can render them.
 *
 * Naming a hook point: `display.<page>.<region>`, e.g.
 *   display.auth.login.before
 *   display.admin.lines.form.fields
 *   display.admin.lines.table.columns
 *   display.admin.users.form.fields
 *
 * Usage in a module ServiceProvider::boot():
 *   app(HookRegistry::class)->listen('display.admin.lines.form.fields', fn ($ctx) => [
 *       'component' => 'ext:Example/LinePicker',   // a page under the module's resources/js
 *       'props'     => ['lineId' => $ctx['lineId'] ?? null],
 *   ]);
 *
 * And in the core controller that owns the page:
 *   'hooks' => app(HookRegistry::class)->renderMany([...], $context)
 *
 * Deliberately NOT shared from HandleInertiaRequests: resolving every hook on
 * every request would run a module's queries on pages that never use them.
 * The two layout points are the exception, because a layout has no controller
 * of its own: `display.operator.layout` and `display.admin.layout` are resolved
 * there, lazily, and rendered at the top of every screen of that layout.
 *
 * The same registry also carries `persist.<page>` points, resolved with
 * dispatch() rather than render(): those are called for their effect, inside the
 * controller's transaction, so a module can store what it contributed.
 */
class HookRegistry
{
    /** @var array<string, list<array{order: int, payload: callable|array<string, mixed>}>> */
    private array $handlers = [];

    /**
     * Fields a contribution may carry; anything else is dropped.
     *
     * Two groups. The card fields (title/metric/body/href/external/tone) are what
     * WidgetRegistry has always carried. The field fields (name/type/label/…)
     * describe one form input, which is what a module needs to add a field to a
     * core form — see ModuleFields.jsx for what renders them.
     *
     * `required` is cosmetic, an asterisk and nothing more: whether the value is
     * actually demanded is decided by the module's validation rule, contributed
     * separately through FilterRegistry. A contribution cannot make the backend
     * demand anything.
     */
    private const ALLOWED = [
        'component', 'props', 'slot',
        'title', 'metric', 'body', 'href', 'external', 'tone',
        'name', 'type', 'label', 'value', 'options', 'placeholder', 'help', 'required',
        // The record column a field mirrors, so a list page's drawer can read
        // the stored value off a synced row (see admin/lines/fields.js).
        'column',
    ];

    /**
     * Input types a contributed field may ask for.
     *
     * Kept short on purpose. Every entry is a control core already renders, and a
     * contribution naming anything else is dropped rather than guessed at — a
     * page that renders an unknown control is how a typo becomes a broken form.
     */
    private const FIELD_TYPES = ['text', 'select', 'checkbox', 'checkbox-group'];

    /**
     * Contribute to a hook point.
     *
     * A callable receives the hook's context and returns a contribution array,
     * or null to render nothing — which is how a module opts out per row/record
     * without the page having to know why.
     *
     * @param  callable(array<string, mixed>): ?array<string, mixed>|array<string, mixed>  $payload
     * @param  int  $order  Sort weight — lower renders first
     */
    public function listen(string $hook, callable|array $payload, int $order = 50): void
    {
        $this->handlers[$hook][] = ['order' => $order, 'payload' => $payload];
    }

    /** Whether anything is listening — lets a page skip building an expensive context. */
    public function has(string $hook): bool
    {
        return ! empty($this->handlers[$hook]);
    }

    /**
     * Resolve one hook against a context, in order.
     *
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    public function render(string $hook, array $context = []): array
    {
        $handlers = $this->handlers[$hook] ?? [];
        usort($handlers, fn ($a, $b) => $a['order'] <=> $b['order']);

        $out = [];

        foreach ($handlers as $handler) {
            $payload = $handler['payload'];

            // A contribution is an addition to a core page: a module whose
            // listener fails (a missing table after a failed migration, say)
            // loses its card, the page itself still renders.
            try {
                $result = is_callable($payload) ? $payload($context) : $payload;
            } catch (\Throwable $e) {
                report($e);

                continue;
            }

            if (! is_array($result) || $result === []) {
                continue;
            }

            $contribution = array_intersect_key($result, array_flip(self::ALLOWED));

            if (! $this->fieldTypeIsRenderable($contribution, $hook)) {
                continue;
            }

            if (array_key_exists('href', $contribution) && ! self::isSafeHref($contribution['href'])) {
                Log::warning('A module contributed a link that is neither a path on this site nor an http(s) URL; it is not shown.', [
                    'hook' => $hook,
                ]);
                unset($contribution['href']);
            }

            $out[] = $contribution;
        }

        return $out;
    }

    /**
     * Whether a contributed link may be put in an href: a path on this site
     * ('/settings/x') or an http(s) URL with a host. Not `javascript:` or any
     * other scheme, and not something a browser would read as another host -
     * '//host', or '/\\host' and '/<tab>/host', since browsers treat a
     * backslash as a slash and drop tabs and newlines. Mirrored in the browser
     * by isSafeHref() in resources/js/lib/moduleCards.js.
     */
    public static function isSafeHref(mixed $href): bool
    {
        if (! is_string($href) || $href === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $href)) {
            return false;
        }

        return (str_starts_with($href, '/') && ! str_starts_with($href, '//'))
            || preg_match('~^https?://[^/?#]+~i', $href) === 1;
    }

    /**
     * A contributed field naming a type core cannot draw is dropped, with a line
     * in the log — the same degradation the browser side applies to a component
     * this build does not contain.
     *
     * @param  array<string, mixed>  $contribution
     */
    private function fieldTypeIsRenderable(array $contribution, string $hook): bool
    {
        if (! isset($contribution['type']) || in_array($contribution['type'], self::FIELD_TYPES, true)) {
            return true;
        }

        Log::warning('A module contributed a field of a type this application cannot render.', [
            'hook' => $hook,
            'type' => $contribution['type'],
            'field' => $contribution['name'] ?? null,
            'renderable' => self::FIELD_TYPES,
        ]);

        return false;
    }

    /**
     * Resolve several hooks against one shared context — the shape a controller
     * hands to its page. Points with no listeners are omitted, so a community
     * install sends `{}` and the <Hook> component renders nothing.
     *
     * @param  list<string>  $hooks
     * @param  array<string, mixed>  $context
     * @return array<string, list<array<string, mixed>>>
     */
    public function renderMany(array $hooks, array $context = []): array
    {
        $out = [];

        foreach ($hooks as $hook) {
            if (! $this->has($hook)) {
                continue;
            }

            $rendered = $this->render($hook, $context);

            if ($rendered !== []) {
                $out[$hook] = $rendered;
            }
        }

        return $out;
    }

    /**
     * Tell the listeners that a record was saved, so a module can store what it
     * contributed to the form.
     *
     * Unlike render(), this returns nothing and is called for its effect. Call it
     * INSIDE the controller's transaction: a module's write belongs to the same
     * unit of work as the record it hangs off, or a failure there leaves the
     * account saved and its module field silently lost.
     *
     * A listener that throws therefore rolls the whole save back, which is the
     * intended behaviour and not an accident — see the transaction test.
     *
     * The context carries the validated input and the saved model; a module reads
     * only its own prefixed keys from it.
     *
     * @param  array<string, mixed>  $context
     */
    public function dispatch(string $hook, array $context = []): void
    {
        $handlers = $this->handlers[$hook] ?? [];
        usort($handlers, fn ($a, $b) => $a['order'] <=> $b['order']);

        foreach ($handlers as $handler) {
            $payload = $handler['payload'];

            if (is_callable($payload)) {
                $payload($context);
            }
        }
    }
}
