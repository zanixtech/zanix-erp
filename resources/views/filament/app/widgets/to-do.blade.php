<x-filament-widgets::widget>
    <x-filament::section :heading="__('To do')" icon="heroicon-o-check-circle">
        @php($todos = $this->todos())
        @if ($todos)
            <ul class="zx-todo">
                @foreach ($todos as $todo)
                    <li><a href="{{ $todo['url'] }}" wire:navigate>{{ $todo['label'] }}</a></li>
                @endforeach
            </ul>
        @else
            <p class="zx-todo-empty">{{ __('Nothing waiting for you. Well done!') }}</p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
