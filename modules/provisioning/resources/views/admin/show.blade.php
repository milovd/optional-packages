<div class="admin-page c-provisioning c-provisioning--detail">
    <x-ag.page-header
        :heading="__('provisioning::admin.show_title', ['number' => $instance->number])"
        :lede="$instance->product?->name"
    >
        <x-slot:back><x-ag.back :href="route('admin.provisioning.index')" :label="__('provisioning::admin.back')" /></x-slot:back>
    </x-ag.page-header>

    @if (session('status'))
        <p class="ag-alert ag-alert--success" role="status">{{ session('status') }}</p>
    @endif
    @if (session('error'))
        <p class="ag-alert ag-alert--danger" role="alert">{{ session('error') }}</p>
    @endif

    <section class="ag-card c-provisioning__card" aria-labelledby="service-details-heading">
        <header class="ag-card__header">
            <x-ag.icon-tile name="server" tone="blue" />
            <h2 id="service-details-heading" class="ag-card__title">{{ __('provisioning::admin.details') }}</h2>
        </header>
        <div class="ag-card__content">
            <dl class="ag-dl c-provisioning__facts">
                <div>
                    <dt>{{ __('provisioning::admin.status') }}</dt>
                    <dd><x-ag.badge :variant="match ($instance->status->value) { 'active' => 'success', 'failed' => 'danger', 'suspended', 'manual_review' => 'warning', 'pending', 'provisioning' => 'info', default => 'muted' }">{{ __('provisioning::status.'.$instance->status->value) }}</x-ag.badge></dd>
                </div>
                <div><dt>{{ __('provisioning::admin.customer') }}</dt><dd>{{ $instance->customer_email }}</dd></div>
                @if ($instance->order)
                    <div><dt>{{ __('provisioning::admin.order') }}</dt><dd><a href="{{ route('admin.orders.show', $instance->order) }}">{{ $instance->order->number }}</a></dd></div>
                @endif
                @if ($providerLabel)
                    <div><dt>{{ __('provisioning::admin.provider') }}</dt><dd>{{ $providerLabel }}</dd></div>
                @endif
                @if ($instance->external_ref)
                    <div><dt>{{ __('provisioning::admin.external_ref') }}</dt><dd>{{ $instance->external_ref }}</dd></div>
                @endif
                @if ($instance->failure_message)
                    <div class="c-provisioning__fact--wide"><dt>{{ __('provisioning::admin.failure') }}</dt><dd>{{ $instance->failure_message }}</dd></div>
                @endif
            </dl>
        </div>
    </section>

    @if ($providerSettings !== [])
        <section class="ag-card c-provisioning__card" aria-labelledby="service-configuration-heading">
            <header class="ag-card__header">
                <x-ag.icon-tile name="settings" tone="violet" />
                <h2 id="service-configuration-heading" class="ag-card__title">{{ __('provisioning::admin.configuration') }}</h2>
            </header>
            <div class="ag-card__content">
                <dl class="ag-dl c-provisioning__facts">
                    @foreach ($providerSettings as $settingKey => $settingValue)
                        @if ($settingValue !== null && $settingValue !== '')
                            <div><dt>{{ $settingKey }}</dt><dd>{{ is_scalar($settingValue) ? $settingValue : json_encode($settingValue) }}</dd></div>
                        @endif
                    @endforeach
                </dl>
            </div>
        </section>
    @endif

    @can('provisioning.manage')
        <form wire:submit="saveTracking" class="ag-card ag-form c-provisioning__card" aria-labelledby="service-tracking-heading">
            <header class="ag-card__header">
                <x-ag.icon-tile name="key" tone="cyan" />
                <h2 id="service-tracking-heading" class="ag-card__title">{{ __('provisioning::admin.tracking') }}</h2>
            </header>
            <div class="ag-card__content">
                <div class="ag-grid ag-grid--2 c-provisioning__fields">
                    <div class="ag-field">
                        <label class="ag-field__label" for="provider_key">{{ __('provisioning::admin.provider_key') }}</label>
                        <input id="provider_key" class="ag-input" type="text" wire:model="provider_key">
                        <p class="ag-field__hint">{{ __('provisioning::admin.provider_key_hint') }}</p>
                    </div>
                    <div class="ag-field">
                        <label class="ag-field__label" for="external_ref">{{ __('provisioning::admin.external_ref') }}</label>
                        <input id="external_ref" class="ag-input" type="text" wire:model="external_ref">
                    </div>
                </div>
            </div>
            <footer class="ag-card__footer c-provisioning__footer">
                <button type="submit" class="ag-btn ag-btn--primary" wire:loading.attr="disabled" wire:target="saveTracking">{{ __('provisioning::admin.save_tracking') }}</button>
            </footer>
        </form>

        <section class="ag-card c-provisioning__card" aria-labelledby="service-actions-heading">
            <header class="ag-card__header">
                <x-ag.icon-tile name="refresh-cw" tone="amber" />
                <h2 id="service-actions-heading" class="ag-card__title">{{ __('provisioning::admin.actions') }}</h2>
            </header>
            <div class="ag-card__content ag-u-cluster">
                @if ($usesLifecycle)
                    @if ($instance->status->value === 'failed')
                        <button type="button" class="ag-btn ag-btn--secondary" wire:click="markManualReview">
                            {{ __('provisioning::admin.mark_manual_review') }}
                        </button>
                    @endif
                    @if (in_array($instance->status->value, ['pending', 'failed'], true))
                        <button type="button" class="ag-btn ag-btn--primary" wire:click="retryProvisioning">
                            {{ __('provisioning::admin.retry_provisioning') }}
                        </button>
                    @endif
                    @if (in_array($instance->status->value, ['provisioning', 'active', 'suspended', 'failed'], true))
                        <button type="button" class="ag-btn ag-btn--secondary" wire:click="syncStatus">
                            {{ __('provisioning::admin.sync_status') }}
                        </button>
                    @endif
                @else
                    @if ($instance->status->value === 'failed')
                        <button type="button" class="ag-btn ag-btn--secondary" wire:click="markManualReview">
                            {{ __('provisioning::admin.mark_manual_review') }}
                        </button>
                    @endif
                    @if (in_array($instance->status->value, ['pending', 'failed', 'manual_review'], true))
                        <button type="button" class="ag-btn ag-btn--secondary" wire:click="markProvisioning">
                            {{ __('provisioning::admin.mark_provisioning') }}
                        </button>
                    @endif
                    @if ($instance->canActivate())
                        <button type="button" class="ag-btn ag-btn--primary" wire:click="activate">
                            {{ __('provisioning::admin.activate') }}
                        </button>
                    @endif
                @endif
                @if ($instance->canSuspend())
                    <button type="button" class="ag-btn ag-btn--secondary" wire:click="suspend" wire:confirm="{{ __('provisioning::admin.suspend_confirm') }}">
                        {{ __('provisioning::admin.suspend') }}
                    </button>
                @endif
                @if ($instance->status->value === 'suspended')
                    <button type="button" class="ag-btn ag-btn--secondary" wire:click="unsuspend" wire:confirm="{{ __('provisioning::admin.unsuspend_confirm') }}">
                        {{ __('provisioning::admin.unsuspend') }}
                    </button>
                @endif
                @if ($instance->canTerminate())
                    <button type="button" class="ag-btn ag-btn--danger" wire:click="terminate" wire:confirm="{{ __('provisioning::admin.terminate_confirm') }}">
                        {{ __('provisioning::admin.terminate') }}
                    </button>
                @endif
            </div>
        </section>
    @endcan

    @include('livewire.admin.partials.confirm-password-modal')
</div>
