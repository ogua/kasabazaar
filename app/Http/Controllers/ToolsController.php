<?php

namespace App\Http\Controllers;

use App\Enums\TaxTreatment;
use App\Http\Requests\EstimateRequest;
use App\Services\Estimator\ShippingEstimator;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;

/**
 * The public planning tools under /tools. The three planner pages are one view that puts a
 * different result first; the item list follows the visitor between them.
 */
class ToolsController extends Controller
{
    public function __construct(private ShippingEstimator $estimator) {}

    public function shippingEstimator(): View
    {
        return $this->planner('estimator');
    }

    public function containerFill(): View
    {
        return $this->planner('container');
    }

    public function dutyEstimator(): View
    {
        return $this->planner('duty');
    }

    public function estimate(EstimateRequest $request): JsonResponse
    {
        return response()->json($this->estimator->estimate(
            $request->validated('items'),
            TaxTreatment::tryFrom((string) $request->validated('treatment')) ?? TaxTreatment::Personal,
        ));
    }

    private function planner(string $tool): View
    {
        return view('site.tools.planner', [
            'tool' => $tool,
            'catalogue' => $this->estimator->catalogue(),
        ]);
    }
}
