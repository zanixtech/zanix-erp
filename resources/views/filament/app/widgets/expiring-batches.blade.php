<x-filament-widgets::widget>
    @php($batches = $this->batches())
    @if ($batches)
        <div class="zx-rate-reminder" role="status">
            <div class="zx-rate-reminder-head">
                <x-filament::icon icon="heroicon-o-clock" class="zx-rate-reminder-icon" />
                <strong>{{ __('Batches expiring soon') }}</strong>
            </div>
            <ul>
                @foreach ($batches as $b)
                    @php($qty = rtrim(rtrim(bcadd((string) $b->qty, '0', 6), '0'), '.'))
                    <li>
                        <span>
                            @if ($b->expiry_date < now()->toDateString())
                                {{ __(':item, batch :batch: :qty in :warehouse expired on :date.', ['item' => $b->code.' · '.$b->item_name, 'batch' => $b->batch_no, 'qty' => $qty, 'warehouse' => $b->warehouse_name, 'date' => $b->expiry_date]) }}
                            @else
                                {{ __(':item, batch :batch: :qty in :warehouse expires on :date.', ['item' => $b->code.' · '.$b->item_name, 'batch' => $b->batch_no, 'qty' => $qty, 'warehouse' => $b->warehouse_name, 'date' => $b->expiry_date]) }}
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            <a href="{{ $this->reportUrl() }}" wire:navigate class="zx-coa-link">{{ __('Open Batch Balance') }}</a>
        </div>
    @endif
</x-filament-widgets::widget>
