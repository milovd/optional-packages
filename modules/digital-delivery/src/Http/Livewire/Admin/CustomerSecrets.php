<?php

declare(strict_types=1);

namespace Agovena\Modules\DigitalDelivery\Http\Livewire\Admin;

use Agovena\Modules\DigitalDelivery\Models\DigitalSecretDelivery;
use App\Livewire\Concerns\RequiresRecentPassword;
use App\Models\Customer;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class CustomerSecrets extends Component
{
    use AuthorizesRequests;
    use RequiresRecentPassword;

    public Customer $customer;

    /**
     * Only one secret is ever rendered in plaintext at a time, and only on request.
     * Locked, so only reveal() can choose it and the password gate cannot be skipped.
     */
    #[Locked]
    public ?int $revealedId = null;

    public function reveal(int $id): void
    {
        $this->authorize('digital_delivery.manage');

        if (! $this->requireRecentPassword('reveal', ['id' => $id])) {
            return;
        }

        $this->revealedId = $id;
    }

    public function hide(): void
    {
        $this->revealedId = null;
    }

    public function render()
    {
        $this->authorize('digital_delivery.view');
        $deliveries = DigitalSecretDelivery::query()
            ->with('product')
            ->where('customer_id', $this->customer->id)
            ->latest('id')
            ->limit(8)
            ->get();

        $revealedValue = null;
        if ($this->revealedId !== null && Gate::allows('digital_delivery.manage')) {
            $revealed = $deliveries->firstWhere('id', $this->revealedId);
            if ($revealed instanceof DigitalSecretDelivery && $revealed->isDelivered()) {
                $revealedValue = $revealed->plainValue();
            }
        }

        return view('digital-delivery::admin.customer-section', [
            'deliveries' => $deliveries,
            'revealedValue' => $revealedValue,
        ]);
    }
}
