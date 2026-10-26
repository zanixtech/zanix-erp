@if (session('zanix.signed_out'))
    <x-filament::callout color="warning" icon="heroicon-o-information-circle">
        <x-slot name="description">{{ session('zanix.signed_out') }}</x-slot>
    </x-filament::callout>
@endif
