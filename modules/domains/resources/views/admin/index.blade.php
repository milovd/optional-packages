<div class="admin-page ag-list-page">
    <x-ag.page-header :heading="__('domains::admin.title')" :lede="__('domains::admin.lede')" />

    @if (session('status'))
        <p class="ag-alert ag-alert--success" role="status">{{ session('status') }}</p>
    @endif
    @if (session('error'))
        <p class="ag-alert ag-alert--danger" role="alert">{{ session('error') }}</p>
    @endif

    <x-ag.table-toolbar filters>
        <div class="ag-toolbar__filters">
            <div class="ag-field ag-field--inline">
                <label class="visually-hidden" for="domain-status">{{ __('domains::admin.filter_status') }}</label>
                <select id="domain-status" class="ag-select" wire:model.live="status">
                    <option value="">{{ __('domains::admin.all_statuses') }}</option>
                    @foreach (['pending', 'checking', 'registering', 'active', 'renewal_due', 'transfer_pending', 'expired', 'failed', 'cancelled'] as $statusOption)
                        <option value="{{ $statusOption }}">{{ __('domains::admin.status.'.$statusOption) }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </x-ag.table-toolbar>

    @if ($registrations->isEmpty())
        <div class="ag-empty" role="status">
            <p class="ag-empty__title">{{ $status !== '' ? __('domains::admin.filtered_empty') : __('domains::admin.empty') }}</p>
            @if ($status !== '')
                <p class="ag-empty__actions"><button type="button" class="ag-btn ag-btn--secondary" wire:click="$set('status', '')">{{ __('domains::admin.clear_filter') }}</button></p>
            @elseif (\Illuminate\Support\Facades\Lang::has('domains::admin.empty_text'))
                <p class="ag-empty__text">{{ __('domains::admin.empty_text') }}</p>
            @endif
        </div>
    @else
        <div class="ag-table-wrap ag-table-wrap--mobile-cards" role="region" aria-label="{{ __('domains::admin.title') }}" tabindex="0">
            <table class="ag-table ag-table--mobile-cards">
                <thead>
                    <tr>
                        <th scope="col">{{ __('domains::admin.number') }}</th>
                        <th scope="col">{{ __('domains::admin.domain') }}</th>
                        <th scope="col">{{ __('domains::admin.customer') }}</th>
                        <th scope="col">{{ __('domains::admin.status_label') }}</th>
                        <th scope="col">{{ __('domains::admin.registrar') }}</th>
                        <th scope="col">{{ __('domains::admin.dns_provider') }}</th>
                        @if ($canManage)
                            <th scope="col"><span class="visually-hidden">{{ __('domains::admin.actions') }}</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($registrations as $registration)
                        @php
                            $registrarKey = $registration->registrar_key ?? $registration->provider_key;
                            $registrar = $registrarKey !== null ? ($registrars[$registrarKey] ?? null) : null;
                            $dnsProvider = $registration->dns_provider_key !== null
                                ? ($dnsProviders[$registration->dns_provider_key] ?? null)
                                : null;
                            $hasDnsZone = is_array($registration->meta)
                                && is_array($registration->meta['dns_zone'] ?? null)
                                && filled($registration->meta['dns_zone']['zone_reference'] ?? null);
                            // The mirrored legacy Core view must also work with older installed Modules.
                            $registerConfirmation = \Illuminate\Support\Facades\Lang::has('domains::admin.register_confirm')
                                ? __('domains::admin.register_confirm', ['domain' => $registration->domain_name])
                                : __('common.confirm_external_action', ['action' => __('domains::admin.register'), 'name' => $registration->domain_name]);
                            $renewConfirmation = \Illuminate\Support\Facades\Lang::has('domains::admin.renew_confirm')
                                ? __('domains::admin.renew_confirm', ['domain' => $registration->domain_name])
                                : __('common.confirm_external_action', ['action' => __('domains::admin.renew'), 'name' => $registration->domain_name]);
                        @endphp
                        <tr wire:key="domain-{{ $registration->id }}">
                            <td data-label="{{ __('domains::admin.number') }}">{{ $registration->number }}</td>
                            <td data-label="{{ __('domains::admin.domain') }}">{{ $registration->domain_name ?? __('domains::admin.awaiting_domain') }}</td>
                            <td data-label="{{ __('domains::admin.customer') }}">{{ $registration->customer_email ?? $registration->customer?->email ?? '-' }}</td>
                            <td data-label="{{ __('domains::admin.status_label') }}"><x-ag.badge :variant="match ($registration->status->value) { 'active' => 'success', 'failed' => 'danger', 'renewal_due', 'expired' => 'warning', 'pending', 'checking', 'registering', 'transfer_pending' => 'info', default => 'muted' }">{{ __('domains::admin.status.'.$registration->status->value) }}</x-ag.badge></td>
                            <td data-label="{{ __('domains::admin.registrar') }}">
                                <div class="ag-table__primary">
                                    <strong>{{ $registrarKey ?? __('domains::admin.not_configured') }}</strong>
                                    @if ($registrar)
                                        <small class="ag-muted">{{ implode(', ', $registrar->capabilities()) }}</small>
                                    @endif
                                </div>
                            </td>
                            <td data-label="{{ __('domains::admin.dns_provider') }}">
                                <div class="ag-table__primary">
                                    <strong>{{ $registration->dns_provider_key ?? __('domains::admin.not_configured') }}</strong>
                                    @if ($dnsProvider)
                                        <small class="ag-muted">{{ implode(', ', $dnsProvider->capabilities()) }}</small>
                                    @endif
                                </div>
                            </td>
                            @if ($canManage)
                                <td class="ag-table__actions" data-label="{{ __('domains::admin.actions') }}">
                                    <x-ag.row-actions>
                                        @if (in_array($registration->status->value, ['pending', 'failed'], true) && $registration->domain_name)
                                            <button type="button" class="ag-icon-btn" title="{{ __('domains::admin.register') }}" aria-label="{{ __('domains::admin.register') }} {{ $registration->domain_name }}" wire:click="register({{ $registration->id }})" wire:confirm="{{ $registerConfirmation }}" wire:loading.attr="disabled" wire:target="register({{ $registration->id }})">
                                                <x-ag.icon name="globe" :size="16" />
                                                <span class="ag-table__action-label">{{ __('domains::admin.register') }}</span>
                                            </button>
                                        @endif
                                        @if (in_array($registration->status->value, ['active', 'renewal_due'], true))
                                            <button type="button" class="ag-icon-btn" title="{{ __('domains::admin.renew') }}" aria-label="{{ __('domains::admin.renew') }} {{ $registration->domain_name }}" wire:click="renew({{ $registration->id }})" wire:confirm="{{ $renewConfirmation }}" wire:loading.attr="disabled" wire:target="renew({{ $registration->id }})">
                                                <x-ag.icon name="calendar" :size="16" />
                                                <span class="ag-table__action-label">{{ __('domains::admin.renew') }}</span>
                                            </button>
                                        @endif
                                        @if ($registration->dns_provider_key && ! $hasDnsZone)
                                            <button type="button" class="ag-icon-btn" title="{{ __('domains::admin.ensure_dns_zone') }}" aria-label="{{ __('domains::admin.ensure_dns_zone') }} {{ $registration->domain_name }}" wire:click="ensureDnsZone({{ $registration->id }})" wire:loading.attr="disabled" wire:target="ensureDnsZone({{ $registration->id }})">
                                                <x-ag.icon name="database" :size="16" />
                                                <span class="ag-table__action-label">{{ __('domains::admin.ensure_dns_zone') }}</span>
                                            </button>
                                        @endif
                                    </x-ag.row-actions>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @include('livewire.admin.partials.confirm-password-modal')
</div>
