<div class="admin-page c-provisioning c-provisioning--detail">
    @php
        $statusVariant = match ($instance->status->value) { 'active' => 'success', 'failed' => 'danger', 'suspended', 'manual_review' => 'warning', 'pending', 'provisioning' => 'info', default => 'muted' };
    @endphp
    <x-ag.page-header
        :heading="$instance->number"
        :lede="$instance->product?->name"
    >
        <x-slot:back><x-ag.back :href="route('admin.provisioning.index')" :label="__('provisioning::admin.back')" /></x-slot:back>
        <div class="c-provisioning__summary">
            <x-ag.badge :variant="$statusVariant">{{ __('provisioning::status.'.$instance->status->value) }}</x-ag.badge>
            <span>{{ __('common.created') }} {{ $instance->created_at?->toDayDateTimeString() }}</span>
        </div>
        @can('provisioning.manage')
            <x-slot:actions>
                <div class="c-provisioning__header-actions">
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
                            <button type="button" class="ag-icon-btn ag-icon-btn--header" wire:click="syncStatus" title="{{ __('provisioning::admin.sync_status') }}" aria-label="{{ __('provisioning::admin.sync_status') }} {{ $instance->number }}">
                                <x-ag.icon name="refresh-cw" :size="18" />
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
                        <button type="button" class="ag-icon-btn ag-icon-btn--header" wire:click="suspend" wire:confirm="{{ __('provisioning::admin.suspend_confirm') }}" title="{{ __('provisioning::admin.suspend') }}" aria-label="{{ __('provisioning::admin.suspend') }} {{ $instance->number }}">
                            <x-ag.icon name="pause" :size="18" />
                        </button>
                    @endif
                    @if ($instance->status->value === 'suspended')
                        <button type="button" class="ag-icon-btn ag-icon-btn--header" wire:click="unsuspend" wire:confirm="{{ __('provisioning::admin.unsuspend_confirm') }}" title="{{ __('provisioning::admin.unsuspend') }}" aria-label="{{ __('provisioning::admin.unsuspend') }} {{ $instance->number }}">
                            <x-ag.icon name="play" :size="18" />
                        </button>
                    @endif
                    @if ($instance->canTerminate())
                        <button type="button" class="ag-icon-btn ag-icon-btn--header ag-icon-btn--danger" wire:click="terminate" wire:confirm="{{ __('provisioning::admin.terminate_confirm') }}" title="{{ __('provisioning::admin.terminate') }}" aria-label="{{ __('provisioning::admin.terminate') }} {{ $instance->number }}">
                            <x-ag.icon name="power" :size="18" />
                        </button>
                    @endif
                </div>
            </x-slot:actions>
        @endcan
    </x-ag.page-header>

    @if (session('status'))
        <p class="ag-alert ag-alert--success" role="status">{{ session('status') }}</p>
    @endif
    @if (session('error'))
        <p class="ag-alert ag-alert--danger" role="alert">{{ session('error') }}</p>
    @endif

    <div class="ag-order-layout">
        <div class="ag-metrics c-provisioning__metrics" role="list" aria-label="{{ __('provisioning::admin.details') }}">
            <x-ag.metric-card icon="user" tone="amber" :label="__('provisioning::admin.customer')" :value="$instance->customer_email ?: '-'" />
            @if ($instance->order)
                <x-ag.metric-card icon="shopping-bag" tone="blue" :label="__('provisioning::admin.order')" :value="$instance->order->number" :href="route('admin.orders.show', $instance->order)" :link-label="__('common.view')" />
            @else
                <x-ag.metric-card icon="shopping-bag" tone="blue" :label="__('provisioning::admin.order')" value="-" />
            @endif
            {{-- The external reference is an editable field in the tracking form for managers; staff who can only view see it here. --}}
            <x-ag.metric-card icon="server" tone="violet" :label="__('provisioning::admin.provider')" :value="$providerLabel ?: '-'" :hint="auth()->user()?->can('provisioning.manage') || ! $instance->external_ref ? null : __('provisioning::admin.external_ref').': '.$instance->external_ref" />
        </div>

        <div class="ag-order-layout__main">
            @if ($instance->failure_message)
                <section class="ag-card c-provisioning__card" aria-labelledby="service-failure-heading">
                    <header class="ag-card__header">
                        <x-ag.icon-tile name="circle-alert" tone="amber" />
                        <h2 id="service-failure-heading" class="ag-card__title">{{ __('provisioning::admin.failure') }}</h2>
                    </header>
                    <div class="ag-card__content">
                        <p class="c-provisioning__failure">{{ $instance->failure_message }}</p>
                    </div>
                </section>
            @endif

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
            @endcan
        </div>
    </div>

    @include('livewire.admin.partials.confirm-password-modal')
</div>
