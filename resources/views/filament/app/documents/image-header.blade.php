{{-- Picture at the top of items and companies (spec §6.2 and §4.13): one click to add or change it. --}}
<x-filament::section class="zx-image-header">
    <div class="zx-image-head">
        @if ($image)
            <img src="{{ route('zanix.attachment', ['attachment' => $image->id]) }}" alt="" class="zx-image-head-img">
        @else
            <div class="zx-image-head-placeholder" aria-hidden="true">
                <x-filament::icon icon="heroicon-o-photo" class="zx-image-head-icon" />
            </div>
        @endif
        <div class="zx-image-head-main">
            <div class="zx-image-head-title">
                {{ $doctype === 'item' ? __('Item image') : __('Company logo') }}
            </div>
            <div class="zx-activity-meta">
                @if ($image)
                    {{ $image->file_name }} · {{ \App\Attachments\AttachmentService::human($image->size) }}
                @else
                    {{ $doctype === 'item'
                        ? __('Add a picture for this item. It prints on sales documents whose "Show Item Images When Printed" is ticked.')
                        : __('Printed at the top of your documents and PDFs.') }}
                @endif
            </div>
            @if ($canChange)
                <div class="zx-image-head-actions">
                    {{ $uploadAction }}
                    @if ($image)
                        <x-filament::button color="danger" size="sm" icon="heroicon-o-trash"
                            wire:click="removeImage"
                            wire:confirm="{{ __('Remove this image? This can\'t be undone.') }}">
                            {{ __('Remove') }}
                        </x-filament::button>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-filament::section>
