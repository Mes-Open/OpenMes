<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Services\Schedule\ProducibleProductsService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "What we can make": how much of each product there is material for, once the
 * planned orders have taken theirs. Authorization is handled by the
 * `tab.access` middleware on the /admin/schedule prefix.
 */
class ScheduleProducibleController extends Controller
{
    public function __invoke(ProducibleProductsService $products): Response
    {
        return Inertia::render('admin/schedule/Producible', [
            'products' => fn () => $products->all(),
            'calculatedAt' => fn () => now()->toIso8601String(),
        ]);
    }
}
