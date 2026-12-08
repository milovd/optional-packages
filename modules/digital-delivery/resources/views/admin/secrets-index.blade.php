<div class="admin-page ag-list-page" x-data="agDisclosure">
    <x-ag.page-header :heading="__('digital-delivery::admin.title')" :lede="__('digital-delivery::admin.lede')">
        @can('digital_delivery.manage')
            <x-slot:actions>
                <button type="button" class="ag-btn ag-btn--primary" @click="toggle()" :aria-expanded="open.toString()" aria-expanded="false" aria-controls="digital-secret-form">{{ __('digital-delivery::admin.add') }}</button>
            </x-slot:actions>
        @endcan
    </x-ag.page-header>

    @if (session('status'))
        <p class="ag-alert ag-alert--success" role="status">{{ session('status') }}</p>
    @endif

    @can('digital_delivery.manage')
        <form wire:submit="addCodes" class="ag-card ag-form" id="digital-secret-form" x-show="open" x-cloak aria-labelledby="digital-secret-add">
            <header class="ag-card__header">
                <x-ag.icon-tile name="key" tone="amber" :size="16" />
                <h2 id="digital-secret-add" class="ag-card__title">{{ __('digital-delivery::admin.add') }}</h2>
                <p class="ag-card__description">{{ __('digital-delivery::admin.add_hint') }}</p>
            </header>
            <div class="ag-card__content">
                <div class="ag-grid ag-grid--2">
                    <div class="ag-field">
                        <label class="ag-field__label" for="ds-product">{{ __('common.product') }}</label>
                        <select id="ds-product" class="ag-select" wire:model="product_id" required>
                            <option value="">{{ __('common.none') }}</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }}</option>
                            @endforeach
                        </select>
                        @error('product_id') <p class="ag-field__error">{{ $message }}</p> @enderror
                    </div>
                    <div class="ag-field">
                        <label class="ag-field__label" for="ds-label">{{ __('digital-delivery::admin.label') }}</label>
                        <input id="ds-label" class="ag-input" type="text" wire:model="label">
                        <p class="ag-field__hint">{{ __('digital-delivery::admin.label_hint') }}</p>
                        @error('label') <p class="ag-field__error">{{ $message }}</p> @enderror
                    </div>
                    <div class="ag-field ag-grid__span-2">
                        <label class="ag-field__label" for="ds-codes">{{ __('digital-delivery::admin.codes') }}</label>
                        <textarea id="ds-codes" class="ag-input ag-input--area" rows="6" wire:model="codes" spellcheck="false" autocomplete="off" required></textarea>
                        <p class="ag-field__hint">{{ __('digital-delivery::admin.codes_hint') }}</p>
                        @error('codes') <p class="ag-field__error">{{ $message }}</p> @enderror
                    </div>
                </div>
            </div>
            <footer class="ag-card__footer">
                <button type="submit" class="ag-btn ag-btn--primary" wire:loading.attr="disabled" wire:target="addCodes">{{ __('digital-delivery::admin.save') }}</button>
                <button type="button" class="ag-btn ag-btn--secondary" @click="close()">{{ __('common.cancel') }}</button>
            </footer>
        </form>
    @endcan

    <section class="ag-list-section" aria-labelledby="digital-secret-pools-heading">
        <header class="ag-list-section__header">
            <x-ag.icon-tile name="database" tone="blue" :size="16" />
            <div class="ag-list-section__text">
                <h2 id="digital-secret-pools-heading" class="ag-list-section__title">{{ __('digital-delivery::admin.pools') }}</h2>
                @if (\Illuminate\Support\Facades\Lang::has('digital-delivery::admin.pools_hint'))
                    <p class="ag-list-section__description">{{ __('digital-delivery::admin.pools_hint') }}</p>
                @endif
            </div>
        </header>

        @if ($products->isEmpty())
            <div class="ag-empty" role="status">
                <p class="ag-empty__title">{{ __('digital-delivery::admin.empty_products') }}</p>
                @if (\Illuminate\Support\Facades\Lang::has('digital-delivery::admin.empty_products_text'))
                    <p class="ag-empty__text">{{ __('digital-delivery::admin.empty_products_text') }}</p>
                @endif
            </div>
        @else
        <div class="ag-table-wrap ag-table-wrap--mobile-cards" role="region" aria-label="{{ __('digital-delivery::admin.pools') }}" tabindex="0">
            <table class="ag-table ag-table--mobile-cards">
                <thead>
                    <tr>
                        <th scope="col">{{ __('common.product') }}</th>
                        <th scope="col">{{ __('digital-delivery::admin.available') }}</th>
                        <th scope="col">{{ __('digital-delivery::admin.allocated') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($products as $product)
                        <tr wire:key="pool-{{ $product->id }}">
                            <td data-label="{{ __('common.product') }}">{{ $product->name }}</td>
                            <td data-label="{{ __('digital-delivery::admin.available') }}">{{ $counts[$product->id]['available'] ?? 0 }}</td>
                            <td data-label="{{ __('digital-delivery::admin.allocated') }}">{{ $counts[$product->id]['allocated'] ?? 0 }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </section>

    <section class="ag-list-section" aria-labelledby="digital-secret-deliveries-heading">
        <header class="ag-list-section__header">
            <x-ag.icon-tile name="lock" tone="violet" :size="16" />
            <div class="ag-list-section__text">
                <h2 id="digital-secret-deliveries-heading" class="ag-list-section__title">{{ __('digital-delivery::admin.deliveries') }}</h2>
                <p class="ag-list-section__description">{{ __('digital-delivery::admin.deliveries_hint') }}</p>
            </div>
        </header>

        <x-ag.table-toolbar filters>
            <div class="ag-toolbar__filters">
                <div class="ag-field ag-field--inline ag-field--search">
                    <label class="visually-hidden" for="digital-deliveries-search">{{ __('common.search_list', ['list' => \Illuminate\Support\Str::lower(__('digital-delivery::admin.deliveries'))]) }}</label>
                    <input id="digital-deliveries-search" class="ag-input ag-input--search" type="search" wire:model.live.debounce.300ms="deliverySearch" placeholder="{{ __('common.search_list', ['list' => \Illuminate\Support\Str::lower(__('digital-delivery::admin.deliveries'))]) }}">
                </div>
            </div>
        </x-ag.table-toolbar>

        @if ($deliveries->isEmpty())
            <div class="ag-empty" role="status">
                @if (trim($deliverySearch) !== '')
                    <p class="ag-empty__title">{{ __('common.no_matching_results') }}</p>
                    <p class="ag-empty__actions"><button type="button" class="ag-btn ag-btn--secondary" wire:click="$set('deliverySearch', '')">{{ __('common.clear_search') }}</button></p>
                @else
                    <p class="ag-empty__title">{{ __('digital-delivery::admin.empty_deliveries') }}</p>
                    @if (\Illuminate\Support\Facades\Lang::has('digital-delivery::admin.empty_deliveries_text'))
                        <p class="ag-empty__text">{{ __('digital-delivery::admin.empty_deliveries_text') }}</p>
                    @endif
                @endif
            </div>
        @else
        <div class="ag-table-wrap ag-table-wrap--mobile-cards" role="region" aria-label="{{ __('digital-delivery::admin.deliveries') }}" tabindex="0">
            <table class="ag-table ag-table--mobile-cards">
                <thead>
                    <tr>
                        <th scope="col">{{ __('common.product') }}</th>
                        <th scope="col">{{ __('digital-delivery::admin.order') }}</th>
                        <th scope="col">{{ __('digital-delivery::admin.source') }}</th>
                        <th scope="col">{{ __('digital-delivery::admin.status') }}</th>
                        <th scope="col">{{ __('digital-delivery::admin.hint') }}</th>
                        @can('digital_delivery.manage')
                            <th scope="col"><span class="visually-hidden">{{ __('common.actions') }}</span></th>
                        @endcan
                    </tr>
                </thead>
                <tbody>
                    @foreach ($deliveries as $delivery)
                        <tr wire:key="delivery-{{ $delivery->id }}">
                            <td data-label="{{ __('common.product') }}">{{ $delivery->product?->name }}</td>
                            <td data-label="{{ __('digital-delivery::admin.order') }}">{{ $delivery->order?->number }}</td>
                            <td data-label="{{ __('digital-delivery::admin.source') }}">{{ __('digital-delivery::admin.sources.'.$delivery->source) }}</td>
                            <td data-label="{{ __('digital-delivery::admin.status') }}"><x-ag.badge :variant="match ($delivery->status) { 'delivered' => 'success', 'pending_manual' => 'warning', 'revoked' => 'danger', default => 'muted' }">{{ __('digital-delivery::admin.statuses.'.$delivery->status) }}</x-ag.badge></td>
                            <td data-label="{{ __('digital-delivery::admin.hint') }}"><code class="ag-code">{{ $delivery->value_hint ?? '-' }}</code></td>
                            @can('digital_delivery.manage')
                                <td class="ag-table__actions" data-label="{{ __('common.actions') }}">
                                    <x-ag.row-actions>
                                        @if ($delivery->isPendingManual())
                                            <button type="button" class="ag-icon-btn" title="{{ __('digital-delivery::admin.assign') }}" aria-label="{{ __('digital-delivery::admin.assign') }} {{ $delivery->order?->number }}" wire:click="startAssign({{ $delivery->id }})">
                                                <x-ag.icon name="pencil" :size="16" />
                                                <span class="ag-table__action-label">{{ __('digital-delivery::admin.assign') }}</span>
                                            </button>
                                        @elseif ($delivery->isDelivered())
                                            <button type="button" class="ag-icon-btn ag-icon-btn--danger" title="{{ __('digital-delivery::admin.revoke') }}" aria-label="{{ __('digital-delivery::admin.revoke') }} {{ $delivery->order?->number }}" wire:click="revoke({{ $delivery->id }})" wire:confirm="{{ \Illuminate\Support\Facades\Lang::has('digital-delivery::admin.revoke_confirm') ? __('digital-delivery::admin.revoke_confirm', ['order' => $delivery->order?->number]) : __('common.confirm_consequential_action', ['action' => __('digital-delivery::admin.revoke'), 'name' => $delivery->order?->number]) }}">
                                                <x-ag.icon name="x" :size="16" />
                                                <span class="ag-table__action-label">{{ __('digital-delivery::admin.revoke') }}</span>
                                            </button>
                                        @endif
                                    </x-ag.row-actions>
                                </td>
                            @endcan
                        </tr>
                        @can('digital_delivery.manage')
                        @if ($assign_delivery_id === $delivery->id)
                            <tr class="ag-table__form-row" wire:key="assign-{{ $delivery->id }}">
                                <td class="ag-table__form-cell" colspan="6">
                                    <form wire:submit="assign" class="ag-form">
                                        <div class="ag-field">
                                            <label class="ag-field__label" for="ds-assign-{{ $delivery->id }}">
                                                {{ __('digital-delivery::admin.assign_value') }}
                                            </label>
                                            <input
                                                id="ds-assign-{{ $delivery->id }}"
                                                class="ag-input"
                                                type="text"
                                                wire:model="assign_value"
                                                autocomplete="off"
                                                spellcheck="false"
                                                required
                                            >
                                            <p class="ag-field__hint">{{ __('digital-delivery::admin.assign_hint') }}</p>
                                            @error('assign_value') <p class="ag-field__error">{{ $message }}</p> @enderror
                                        </div>
                                        <button type="submit" class="ag-btn ag-btn--primary">{{ __('digital-delivery::admin.assign_save') }}</button>
                                        <button type="button" class="ag-btn ag-btn--ghost" wire:click="cancelAssign">{{ __('common.cancel') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endif
                        @endcan
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </section>

    @include('livewire.admin.partials.confirm-password-modal')
</div>
