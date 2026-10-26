<x-filament-panels::page>
    <div class="zx-crm-tools">
        <label class="zx-crm-mine"><input type="checkbox" wire:model.live="mine"> {{ __('Only my leads') }}</label>
        <x-filament::button tag="a" :href="$this->newLeadUrl()" icon="heroicon-o-plus">{{ __('New lead') }}</x-filament::button>
    </div>
    <div class="zx-crm-board" x-data="{ dragging: null }">
        @foreach ($this->columns() as $stage => $leads)
            <section class="zx-crm-column" data-stage="{{ $stage }}"
                     @dragover.prevent="$el.classList.add('is-over')" @dragleave="$el.classList.remove('is-over')"
                     @drop.prevent="$el.classList.remove('is-over'); if (dragging) { let reason = null; if ('{{ $stage }}' === 'Lost') { reason = prompt(@js(__('Why was this lead lost?'))); if (!reason) return; } $wire.move(dragging, '{{ $stage }}', reason); dragging = null; }">
                <header>
                    <span>{{ __($stage) }}</span>
                    <span class="zx-crm-count">{{ $leads->count() }}@if ($sum = $leads->sum(fn ($l) => (float) $l->expected_value)) · {{ $this->money((string) $sum) }}@endif</span>
                </header>
                @foreach ($leads as $lead)
                    <a href="{{ $this->leadUrl($lead->id) }}" class="zx-crm-card" wire:key="lead-{{ $lead->id }}"
                       @if ($this->canMove()) draggable="true" @dragstart="dragging = {{ $lead->id }}" @dragend="dragging = null" @endif>
                        <strong>{{ $lead->lead_name }}</strong>
                        @if ($lead->organisation)<span>{{ $lead->organisation }}</span>@endif
                        <span class="zx-crm-meta">
                            @if ($lead->expected_value)<span>{{ $this->money((string) $lead->expected_value) }}</span>@endif
                            @if ($lead->owner)<span>{{ $lead->owner }}</span>@endif
                        </span>
                        @if ($lead->next_follow_up)
                            <span @class(['zx-crm-due', 'is-late' => $lead->next_follow_up->isPast() && ! $lead->next_follow_up->isToday(), 'is-today' => $lead->next_follow_up->isToday()])>
                                {{ __('Follow up :date', ['date' => $lead->next_follow_up->format('Y-m-d')]) }}
                            </span>
                        @endif
                        @if ($lead->stage === 'Lost' && $lead->lost_reason)<span class="zx-crm-meta">{{ $lead->lost_reason }}</span>@endif
                    </a>
                @endforeach
            </section>
        @endforeach
    </div>
</x-filament-panels::page>
