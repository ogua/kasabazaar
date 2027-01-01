<?php

namespace App\Livewire\Storefront\Concerns;

trait ChecksReturnEligibility
{
    /**
     * Whether a return can still be asked for: delivered, and no return already
     * open. The backend enforces this and the published return window.
     *
     * @param  array<string, mixed>  $order
     */
    protected function orderIsReturnable(array $order): bool
    {
        if (($order['status'] ?? null) !== 'delivered') {
            return false;
        }

        return ! collect($order['returns'] ?? [])
            ->contains(fn (array $return) => in_array($return['status'], ['requested', 'approved', 'received', 'inspected'], true));
    }
}
