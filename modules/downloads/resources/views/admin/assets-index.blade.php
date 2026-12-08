<div class="admin-page ag-list-page" x-data="agDisclosure">
    <x-ag.page-header :heading="__('digital::admin.title')" :lede="__('digital::admin.lede')">
        @can('digital.manage')
            <x-slot:actions>
                <button type="button" class="ag-btn ag-btn--primary" @click="toggle()" :aria-expanded="open.toString()" aria-expanded="false" aria-controls="digital-add-form">{{ __('digital::admin.add') }}</button>
            </x-slot:actions>
        @endcan
    </x-ag.page-header>

    @if (session('status'))
        <p class="ag-alert ag-alert--success" role="status">{{ session('status') }}</p>
    @endif

    @can('digital.manage')
        <form wire:submit="save" class="ag-card ag-form" id="digital-add-form" x-show="open" x-cloak aria-labelledby="digital-add-heading" enctype="multipart/form-data">
            <header class="ag-card__header">
                <x-ag.icon-tile name="upload" tone="blue" :size="16" />
                <h2 id="digital-add-heading" class="ag-card__title">{{ __('digital::admin.add') }}</h2>
            </header>
            <div class="ag-card__content">
                <div class="ag-grid ag-grid--2">
                    <div class="ag-field">
                        <label class="ag-field__label" for="d-product">{{ __('common.product') }}</label>
                        <select id="d-product" class="ag-select" wire:model="product_id" required>
                            <option value="">{{ __('common.none') }}</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }}</option>
                            @endforeach
                        </select>
                        @error('product_id') <p class="ag-field__error">{{ $message }}</p> @enderror
                    </div>
                    <div class="ag-field">
                        <label class="ag-field__label" for="d-label">{{ __('digital::admin.label') }}</label>
                        <input id="d-label" class="ag-input" type="text" wire:model="label" required>
                        @error('label') <p class="ag-field__error">{{ $message }}</p> @enderror
                    </div>
                    <div class="ag-field">
                        <label class="ag-field__label" for="d-limit">{{ __('digital::admin.download_limit') }}</label>
                        <input id="d-limit" class="ag-input" type="number" min="1" wire:model="download_limit">
                        <p class="ag-field__hint">{{ __('digital::admin.download_limit_hint') }}</p>
                        @error('download_limit') <p class="ag-field__error">{{ $message }}</p> @enderror
                    </div>
                    <div class="ag-field">
                        <x-ag.file-upload
                            id="d-file"
                            wire:model="file"
                            accept=""
                            required
                            placeholder-icon="file-text"
                            loading-target="file"
                            :label="__('digital::admin.file')"
                            :error="$errors->first('file') ?: null"
                        />
                    </div>
                </div>
            </div>
            <footer class="ag-card__footer">
                <button type="submit" class="ag-btn ag-btn--primary" wire:loading.attr="disabled" wire:target="save,file">{{ __('digital::admin.save') }}</button>
                <button type="button" class="ag-btn ag-btn--secondary" @click="close()">{{ __('common.cancel') }}</button>
            </footer>
        </form>
    @endcan

    <x-ag.table-toolbar filters>
        <div class="ag-toolbar__filters">
            <div class="ag-field ag-field--inline ag-field--search">
                <label class="visually-hidden" for="digital-assets-search">{{ __('common.search_list', ['list' => \Illuminate\Support\Str::lower(__('digital::admin.title'))]) }}</label>
                <input id="digital-assets-search" class="ag-input ag-input--search" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('common.search_list', ['list' => \Illuminate\Support\Str::lower(__('digital::admin.title'))]) }}">
            </div>
        </div>
    </x-ag.table-toolbar>

    @if ($assets->isEmpty())
        <div class="ag-empty" role="status">
            @if (trim($search) !== '')
                <p class="ag-empty__title">{{ __('common.no_matching_results') }}</p>
                <p class="ag-empty__actions"><button type="button" class="ag-btn ag-btn--secondary" wire:click="$set('search', '')">{{ __('common.clear_search') }}</button></p>
            @else
                <p class="ag-empty__title">{{ __('digital::admin.empty') }}</p>
                @if (\Illuminate\Support\Facades\Lang::has('digital::admin.empty_text'))
                    <p class="ag-empty__text">{{ __('digital::admin.empty_text') }}</p>
                @endif
            @endif
        </div>
    @else
        <div class="ag-table-wrap ag-table-wrap--mobile-cards" role="region" aria-label="{{ __('digital::admin.title') }}" tabindex="0">
            <table class="ag-table ag-table--mobile-cards">
                <thead>
                    <tr>
                        <th scope="col">{{ __('common.product') }}</th>
                        <th scope="col">{{ __('digital::admin.label') }}</th>
                        <th scope="col">{{ __('digital::admin.filename') }}</th>
                        <th scope="col">{{ __('digital::admin.download_limit') }}</th>
                        @can('digital.manage')
                            <th scope="col"><span class="visually-hidden">{{ __('common.actions') }}</span></th>
                        @endcan
                    </tr>
                </thead>
                <tbody>
                    @foreach ($assets as $asset)
                        <tr wire:key="asset-{{ $asset->id }}">
                            <td data-label="{{ __('common.product') }}">{{ $asset->product?->name }}</td>
                            <td data-label="{{ __('digital::admin.label') }}">{{ $asset->label }}</td>
                            <td data-label="{{ __('digital::admin.filename') }}">{{ $asset->filename }}</td>
                            <td data-label="{{ __('digital::admin.download_limit') }}">{{ $asset->download_limit ?? '∞' }}</td>
                            @can('digital.manage')
                                <td class="ag-table__actions" data-label="{{ __('common.actions') }}">
                                    <x-ag.row-actions>
                                        <button type="button" class="ag-icon-btn ag-icon-btn--danger" aria-label="{{ __('common.delete') }} {{ $asset->filename }}" title="{{ __('common.delete') }}" wire:click="$wire.call('delete', {{ $asset->id }})" wire:confirm="{{ \Illuminate\Support\Facades\Lang::has('digital::admin.delete_confirm') ? __('digital::admin.delete_confirm', ['name' => $asset->filename]) : __('common.confirm_irreversible_delete', ['name' => $asset->filename]) }}"><x-ag.icon name="trash" :size="16" /><span class="ag-table__action-label">{{ __('common.delete') }}</span></button>
                                    </x-ag.row-actions>
                                </td>
                            @endcan
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
