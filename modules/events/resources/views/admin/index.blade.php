<div class="admin-page ag-list-page c-events c-events--index">
    <x-ag.page-header :heading="__('events::admin.title')" :lede="__('events::admin.lede')">
        @can('events.manage')
            <x-slot:actions>
                <a class="ag-btn ag-btn--primary" href="#event-create-heading">{{ __('events::admin.create') }}</a>
            </x-slot:actions>
        @endcan
    </x-ag.page-header>
    @includeIf('events::admin.partials.tabs', ['activeTab' => 'events'])

    @if (session('status'))
        <p class="ag-alert ag-alert--success" role="status">{{ session('status') }}</p>
    @endif

    @can('events.manage')
        <section class="ag-card c-events__section" aria-labelledby="event-create-heading">
            <header class="ag-card__header c-events__heading">
                <x-ag.icon-tile name="calendar" tone="blue" :size="20" />
                <h2 id="event-create-heading" class="ag-card__title">{{ __('events::admin.create') }}</h2>
            </header>
            <div class="ag-card__content">
                <form class="ag-form c-events__form" wire:submit="create">
                    <div class="c-events__fields">
                        <div class="ag-field">
                            <label class="ag-field__label" for="event-name">{{ __('events::admin.name') }}</label>
                            <input id="event-name" class="ag-input" wire:model="name">
                            @error('name') <p class="ag-field__error">{{ $message }}</p> @enderror
                        </div>
                        <div class="ag-field">
                            <label class="ag-field__label" for="event-venue">{{ __('events::admin.venue') }}</label>
                            <input id="event-venue" class="ag-input" wire:model="venue">
                            @error('venue') <p class="ag-field__error">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div class="c-events__actions">
                        <button class="ag-btn ag-btn--primary" type="submit">{{ __('events::admin.create') }}</button>
                    </div>
                </form>
            </div>
        </section>
    @endcan

    <x-ag.table-toolbar filters>
        <div class="ag-toolbar__filters">
            <div class="ag-field ag-field--inline">
                <label class="visually-hidden" for="events-list-search">{{ __('common.search_list', ['list' => \Illuminate\Support\Str::lower(__('events::admin.title'))]) }}</label>
                <input id="events-list-search" class="ag-input ag-input--search" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('common.search_list', ['list' => \Illuminate\Support\Str::lower(__('events::admin.title'))]) }}">
            </div>
        </div>
    </x-ag.table-toolbar>

    @if ($events->isEmpty())
        <div class="ag-empty" role="status">
            <p class="ag-empty__title">{{ $search !== '' ? __('common.no_matching_results') : __('events::admin.empty') }}</p>
            @if ($search !== '')
                <p class="ag-empty__actions"><button type="button" class="ag-btn ag-btn--secondary" wire:click="$set('search', '')">{{ __('common.clear_search') }}</button></p>
            @endif
        </div>
    @else
        <div class="ag-table-wrap c-events__table-wrap" role="region" aria-label="{{ __('events::admin.title') }}" tabindex="0">
            <table class="ag-table c-events__table">
                <thead><tr>
                    <th scope="col">{{ __('events::admin.name') }}</th>
                    <th scope="col">{{ __('common.status') }}</th>
                    <th scope="col">{{ __('events::admin.performances') }}</th>
                    <th scope="col"><span class="visually-hidden">{{ __('common.actions') }}</span></th>
                </tr></thead>
                <tbody>
                    @foreach ($events as $event)
                        <tr wire:key="event-{{ $event->id }}">
                            <td class="c-events__identity">
                                <div class="c-events__identity-inner">
                                    <x-ag.icon-tile name="calendar" tone="violet" :size="16" />
                                    <a class="ag-table__name" href="{{ route('admin.events.show', $event) }}">{{ $event->name }}</a>
                                </div>
                            </td>
                            <td class="c-events__detail" data-label="{{ __('common.status') }}">
                                <x-ag.badge :variant="match ($event->status->value) { 'published' => 'success', 'draft' => 'warning', default => 'muted' }">{{ __('events::admin.status.'.$event->status->value) }}</x-ag.badge>
                            </td>
                            <td class="c-events__detail" data-label="{{ __('events::admin.performances') }}">{{ $event->performances_count }}</td>
                            <td class="ag-table__actions" data-label="{{ __('common.actions') }}">
                                <x-ag.row-actions>
                                    <a class="ag-icon-btn" href="{{ route('admin.events.show', $event) }}" title="{{ __('common.view') }}" aria-label="{{ __('common.view') }} {{ $event->name }}">
                                        <x-ag.icon name="eye" :size="16" />
                                    </a>
                                </x-ag.row-actions>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    {{ $events->links() }}
</div>
