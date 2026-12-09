<div class="admin-page ag-list-page c-provisioning-servers">
    @php
        // Modules below 1.1.0 render this legacy copy without a form toggle, so their form stays open.
        $formOpen = $showForm ?? true;
    @endphp
    <x-ag.page-header :heading="__('provisioning::admin.servers_title')" :lede="__('provisioning::admin.servers_lede')">
        <x-slot:actions>
            <button type="button" class="ag-btn ag-btn--primary" wire:click="create" aria-expanded="{{ $formOpen ? 'true' : 'false' }}">{{ __('provisioning::admin.add_server') }}</button>
        </x-slot:actions>
    </x-ag.page-header>

    @if (session('status'))
        <p class="ag-alert ag-alert--success" role="status">{{ session('status') }}</p>
    @endif
    @if (session('error'))
        <p class="ag-alert ag-alert--danger" role="alert">{{ session('error') }}</p>
    @endif

    @if ($formOpen)
        <form class="ag-card ag-form c-provisioning-servers__form" wire:submit="save" aria-labelledby="server-form-heading">
            <header class="ag-card__header">
                <x-ag.icon-tile name="server" tone="blue" />
                <h2 id="server-form-heading" class="ag-card__title">{{ $editingId ? __('provisioning::admin.edit_server') : __('provisioning::admin.add_server') }}</h2>
            </header>
            <div class="ag-card__content c-provisioning-servers__body">
                <div class="ag-grid ag-grid--2 c-provisioning-servers__fields">
                    <div class="ag-field">
                        <label class="ag-field__label" for="server-name">{{ __('common.name') }}</label>
                        <input id="server-name" class="ag-input" wire:model="name" required>
                        @error('name') <p class="ag-field__error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div class="ag-field">
                        <label class="ag-field__label" for="server-provider">{{ __('provisioning::admin.server_provider') }}</label>
                        <select id="server-provider" class="ag-select" wire:model.live="providerKey" @disabled($editingId !== null)>
                            @foreach ($providers as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                        </select>
                        @error('providerKey') <p class="ag-field__error" role="alert">{{ $message }}</p> @enderror
                    </div>
                </div>

                @if ($settingDefinitions !== [])
                    <section class="c-provisioning-servers__group" aria-labelledby="server-settings-heading">
                        <h3 id="server-settings-heading" class="c-provisioning-servers__group-title">{{ __('provisioning::admin.configuration') }}</h3>
                        <div class="ag-grid ag-grid--2 c-provisioning-servers__fields">
                            @foreach ($settingDefinitions as $definition)
                                @if ($definition->type !== 'boolean')
                                    <div class="ag-field">
                                        <label class="ag-field__label" for="server-setting-{{ $definition->key }}">{{ __($definition->label) }}</label>
                                        <input id="server-setting-{{ $definition->key }}" class="ag-input" type="{{ $definition->secret ? 'password' : 'text' }}" wire:model="settings.{{ $definition->key }}" @required($definition->required && ! $editingId) autocomplete="off">
                                        @if ($definition->help !== '')<p class="ag-field__hint">{{ __($definition->help) }}</p>@endif
                                        @error('settings.'.$definition->key) <p class="ag-field__error" role="alert">{{ $message }}</p> @enderror
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </section>
                @endif

                {{-- Switches sit on their own rows, not in the input grid, so they never pair with an unrelated field. --}}
                <section class="c-provisioning-servers__group" aria-labelledby="server-options-heading">
                    @if (\Illuminate\Support\Facades\Lang::has('provisioning::admin.server_options'))
                        <h3 id="server-options-heading" class="c-provisioning-servers__group-title">{{ __('provisioning::admin.server_options') }}</h3>
                    @endif
                    <div class="c-provisioning-servers__switches">
                        <div class="ag-field c-provisioning-servers__switch">
                            <x-ag.switch id="server-active" wire:model="isActive" :label="__('common.active')" />
                        </div>
                        @foreach ($settingDefinitions as $definition)
                            @if ($definition->type === 'boolean')
                                <div class="ag-field c-provisioning-servers__switch">
                                    <x-ag.switch :id="'server-setting-'.$definition->key" wire:model="settings.{{ $definition->key }}" :label="__($definition->label)" />
                                    @if ($definition->help !== '')<p class="ag-field__hint">{{ __($definition->help) }}</p>@endif
                                    @error('settings.'.$definition->key) <p class="ag-field__error" role="alert">{{ $message }}</p> @enderror
                                </div>
                            @endif
                        @endforeach
                    </div>
                </section>
            </div>
            <footer class="ag-card__footer c-provisioning-servers__footer">
                <button type="submit" class="ag-btn ag-btn--primary" wire:loading.attr="disabled" wire:target="save">{{ __('common.save') }}</button>
                <button type="button" class="ag-btn ag-btn--secondary" wire:click="testConnection" wire:loading.attr="disabled" wire:target="testConnection">{{ __('provisioning::admin.test_connection') }}</button>
                @isset($showForm)
                    <button type="button" class="ag-btn ag-btn--secondary" wire:click="cancel">{{ __('common.cancel') }}</button>
                @endisset
            </footer>
        </form>
    @endif

    @if ($servers->isEmpty())
        <div class="ag-empty" role="status">
            <p class="ag-empty__title">{{ __('provisioning::admin.no_servers') }}</p>
            @if (\Illuminate\Support\Facades\Lang::has('provisioning::admin.no_servers_text'))
                <p class="ag-empty__text">{{ __('provisioning::admin.no_servers_text') }}</p>
            @endif
            @unless ($formOpen)
                <p class="ag-empty__actions"><button type="button" class="ag-btn ag-btn--primary" wire:click="create">{{ __('provisioning::admin.add_server') }}</button></p>
            @endunless
        </div>
    @else
        <div class="ag-table-wrap ag-table-wrap--mobile-cards c-provisioning-servers__table-wrap" role="region" aria-label="{{ __('provisioning::admin.configured_servers') }}" tabindex="0">
            <table class="ag-table ag-table--mobile-cards c-provisioning-servers__table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('common.name') }}</th>
                        <th scope="col">{{ __('provisioning::admin.server_provider') }}</th>
                        <th scope="col">{{ __('common.status') }}</th>
                        <th scope="col"><span class="visually-hidden">{{ __('common.actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($servers as $server)
                        <tr wire:key="server-{{ $server->id }}">
                            <td class="c-provisioning-servers__identity" data-label="{{ __('common.name') }}">
                                <span class="c-provisioning-servers__identity-inner">
                                    <x-ag.icon-tile name="server" tone="blue" :size="18" />
                                    <span class="ag-table__name">{{ $server->name }}</span>
                                </span>
                            </td>
                            <td data-label="{{ __('provisioning::admin.server_provider') }}">{{ $providers[$server->provider_key] ?? $server->provider_key }}</td>
                            <td data-label="{{ __('common.status') }}"><x-ag.badge :variant="$server->is_active ? 'success' : 'muted'">{{ $server->is_active ? __('common.active') : __('common.inactive') }}</x-ag.badge></td>
                            <td class="ag-table__actions" data-label="{{ __('common.actions') }}">
                                <button type="button" class="ag-icon-btn" title="{{ __('common.edit') }}" aria-label="{{ __('common.edit') }} {{ $server->name }}" wire:click="edit({{ $server->id }})">
                                    <x-ag.icon name="pencil" :size="16" />
                                    <span class="ag-table__action-label">{{ __('common.edit') }}</span>
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @include('livewire.admin.partials.confirm-password-modal')
</div>
