<x-filament-panels::page>
    <x-filament::section>
        <p>{{ __('Your Zanix plan is changing to :plan, which allows :max active users. You have :count. Tick the users who keep access; the others are switched off (not deleted: their history stays, and they can be switched on again if the plan allows).', ['plan' => $this->plan()->name, 'max' => $this->plan()->max_users, 'count' => $this->users()->count()]) }}</p>
        <form wire:submit="save" class="zx-choose-users">
            @foreach ($this->users() as $user)
                <label><input type="checkbox" wire:model="keep" value="{{ $user->id }}"> {{ $user->name }} <span class="zx-muted">{{ $user->email }}@if ($user->is_admin) · {{ __('administrator') }}@endif</span></label>
            @endforeach
            <x-filament::button type="submit">{{ __('Keep these users') }}</x-filament::button>
        </form>
    </x-filament::section>
</x-filament-panels::page>
