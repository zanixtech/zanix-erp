{{-- Files attached to the record (spec §4.13). --}}
<x-filament::section :heading="__('Attachments')" icon="heroicon-o-paper-clip" collapsible>
    <x-slot name="afterHeader">
        {{ $attachAction }}
    </x-slot>
    @if ($isItem && $canChange && ! $attachments->contains('role', \App\Models\Attachment::ITEM_IMAGE))
        <p class="zx-activity-meta">{{ __('To give this item a picture, attach a PNG, JPG or WEBP image and click "Use as item image".') }}</p>
    @endif
    @if ($attachments->isEmpty())
        <p class="zx-activity-meta">{{ __('No files attached.') }}</p>
    @else
        <ul class="zx-attachments">
            @foreach ($attachments as $file)
                <li class="zx-attachment">
                    @if ($file->role === \App\Models\Attachment::ITEM_IMAGE)
                        <img src="{{ route('zanix.attachment', ['attachment' => $file->id]) }}" alt="" class="zx-attachment-thumb">
                    @else
                        <x-filament::icon :icon="$file->isImage() ? 'heroicon-o-photo' : 'heroicon-o-document'" class="zx-attachment-icon" />
                    @endif
                    <div class="zx-attachment-main">
                        <a href="{{ route('zanix.attachment', ['attachment' => $file->id]) }}" target="_blank" rel="noopener" class="zx-attachment-name">{{ $file->file_name }}</a>
                        @if ($file->role === \App\Models\Attachment::LOGO)
                            <x-filament::badge color="primary" class="zx-inline-badge">{{ __('Logo') }}</x-filament::badge>
                        @elseif ($file->role === \App\Models\Attachment::ITEM_IMAGE)
                            <x-filament::badge color="primary" class="zx-inline-badge">{{ __('Item image') }}</x-filament::badge>
                        @endif
                        <div class="zx-activity-meta">
                            {{ \App\Attachments\AttachmentService::human($file->size) }} ·
                            {{ $file->uploader?->name ?? __('Zanix') }} · {{ $file->created_at->diffForHumans() }}
                        </div>
                    </div>
                    @if ($canChange)
                        @if ($isCompany && $file->isImage() && $file->role !== \App\Models\Attachment::LOGO)
                            <x-filament::link tag="button" wire:click="setLogo({{ $file->id }})">{{ __('Use as logo') }}</x-filament::link>
                        @elseif ($isItem && $file->isImage() && $file->role !== \App\Models\Attachment::ITEM_IMAGE)
                            <x-filament::link tag="button" wire:click="setItemImage({{ $file->id }})">{{ __('Use as item image') }}</x-filament::link>
                        @endif
                        <x-filament::icon-button icon="heroicon-o-trash" color="danger" :label="__('Remove')"
                            wire:click="removeAttachment({{ $file->id }})"
                            wire:confirm="{{ __('Remove :file? This can\'t be undone.', ['file' => $file->file_name]) }}" />
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</x-filament::section>
