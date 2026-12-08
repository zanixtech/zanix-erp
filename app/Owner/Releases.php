<?php

namespace App\Owner;

use App\Models\Release;
use App\Updates\Releases as ReleaseFiles;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Releases in the owner portal (spec §4.8, §8.5): the team edits the notes,
 * marks a release mandatory (with a deadline) or optional, and publishes it;
 * only then do customers' administrators see it. Used by the React screen and
 * the Filament pages until Filament is removed.
 */
final class Releases
{
    public function __construct(private readonly ReleaseFiles $files) {}

    /**
     * Saves the notes and whether the release is mandatory; an optional
     * release has no deadline.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function save(Release $release, array $data): Release
    {
        if (($data['deadline_at'] ?? null) === '') {
            $data['deadline_at'] = null;
        }
        $data['is_mandatory'] = filter_var($data['is_mandatory'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $values = Validator::make($data, [
            'notes' => ['nullable', 'string'],
            'is_mandatory' => ['boolean'],
            'deadline_at' => $data['is_mandatory'] ? ['required', 'date', 'after:now'] : ['nullable'],
        ], [
            'deadline_at.required' => __('A mandatory release needs a deadline. Choose when customers who haven\'t updated are updated automatically.'),
            'deadline_at.date' => __('The deadline is not a date and time Zanix can read. Choose it again in the picker.'),
            'deadline_at.after' => __('The deadline is in the past. Choose a date and time that is still to come.'),
        ], [
            'notes' => __('Release notes (customers see these)'),
            'deadline_at' => __('Deadline'),
        ])->validate();

        $release->update([
            'notes' => filled($values['notes'] ?? null) ? $values['notes'] : null,
            'is_mandatory' => $data['is_mandatory'],
            'deadline_at' => $data['is_mandatory'] ? $values['deadline_at'] : null,
        ]);

        return $release;
    }

    /**
     * Offers the release to customers' administrators. Refused when its code
     * is no longer on the server, or when it is mandatory without a deadline.
     *
     * @throws ValidationException
     */
    public function publish(Release $release, ?string $by): void
    {
        if (filled($release->directory) && ! $this->files->exists($release->directory)) {
            throw ValidationException::withMessages(['release' => __('The code of :version is no longer on the server, so it can\'t be published. Publish a newer release.', ['version' => $release->version])]);
        }
        if ($release->is_mandatory && ! $release->deadline_at) {
            throw ValidationException::withMessages(['release' => __('A mandatory release needs a deadline. Edit it and set one, then publish.')]);
        }

        $release->update(['published_at' => now(), 'published_by' => $by]);
    }

    /** Customers who haven't updated stop being offered it; those who already did stay on it. */
    public function unpublish(Release $release): void
    {
        $release->update(['published_at' => null, 'published_by' => null]);
    }

    /** What the team is asked before publishing. */
    public function publishQuestion(Release $release): string
    {
        return $release->is_mandatory
            ? __('Customers\' administrators are offered :version now. It is mandatory: anyone who hasn\'t updated by :date is updated then.', ['version' => $release->version, 'date' => $release->deadline_at?->format('Y-m-d H:i')])
            : __('Customers\' administrators are offered :version now, as an optional update.', ['version' => $release->version]);
    }

    public function publishedMessage(Release $release): string
    {
        return __(':version is published. Customers\' administrators see it at their next page.', ['version' => $release->version]);
    }

    /** Whether the release's code is still on the server (always, where releases aren't kept in folders). */
    public function onServer(Release $release): bool
    {
        return $this->files->exists($release->directory) || ! $this->files->enabled();
    }

    /** The notes as customers see them, with any HTML in them shown as text. */
    public function notesHtml(Release $release): string
    {
        return filled($release->notes)
            ? Str::markdown((string) $release->notes, ['html_input' => 'escape', 'allow_unsafe_links' => false])
            : '';
    }
}
