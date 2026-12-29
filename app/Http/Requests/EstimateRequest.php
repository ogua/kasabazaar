<?php

namespace App\Http\Requests;

use App\Services\Estimator\ShippingEstimator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An item list from the public website tools. Unknown fields, including any price the
 * browser sends, are dropped.
 */
class EstimateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ShippingEstimator::rules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one item.',
            'items.max' => 'That is more kinds of item than this tool can price at once. Please contact us for a quote.',
            'items.*.length.*' => 'Enter a length between 1 and 600 inches.',
            'items.*.width.*' => 'Enter a width between 1 and 600 inches.',
            'items.*.height.*' => 'Enter a height between 1 and 600 inches.',
            'items.*.weight.*' => 'Enter a weight between 0 and 60,000 lb.',
            'items.*.qty.*' => 'Enter a quantity between 1 and 999.',
            'items.*.value.*' => 'Enter a goods value between $0 and $1,000,000.',
        ];
    }
}
