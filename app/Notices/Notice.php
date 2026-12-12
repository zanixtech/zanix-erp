<?php

namespace App\Notices;

/**
 * A message for a person (spec §3, §4.13), with no UI framework in it: shown
 * on the screen they are on (send) or kept in their notifications, the bell
 * (sendToDatabase / toDatabase). Business code, jobs and notifications use
 * this; NoticeDisplay decides how the screens show it.
 */
final class Notice
{
    public const SUCCESS = 'success';

    public const INFO = 'info';

    public const WARNING = 'warning';

    public const DANGER = 'danger';

    public ?string $body = null;

    /** Stays until closed, instead of fading after a few seconds. */
    public bool $persistent = false;

    /** @var list<array{label: string, url: string}> */
    public array $links = [];

    private function __construct(public readonly string $level, public readonly string $title) {}

    public static function success(string $title): self
    {
        return new self(self::SUCCESS, $title);
    }

    public static function info(string $title): self
    {
        return new self(self::INFO, $title);
    }

    public static function warning(string $title): self
    {
        return new self(self::WARNING, $title);
    }

    public static function danger(string $title): self
    {
        return new self(self::DANGER, $title);
    }

    public function body(?string $body): self
    {
        $this->body = $body;

        return $this;
    }

    public function persistent(bool $persistent = true): self
    {
        $this->persistent = $persistent;

        return $this;
    }

    /** A button that opens an address, e.g. the document the notice is about. */
    public function link(string $label, string $url): self
    {
        $this->links[] = ['label' => $label, 'url' => $url];

        return $this;
    }

    /** Show it on the screen the person is on now. */
    public function send(): void
    {
        app(NoticeDisplay::class)->show($this);
    }

    /** Keep it in their notifications (the bell), e.g. from a job that finished. */
    public function sendToDatabase(object $notifiable): void
    {
        $notifiable->notify(new KeptNotice($this));
    }

    /**
     * As stored in the notifications table, for a Laravel notification's toDatabase().
     *
     * @return array<string, mixed>
     */
    public function toDatabase(): array
    {
        return app(NoticeDisplay::class)->stored($this);
    }

    /** @return array{level: string, title: string, body: ?string, persistent: bool, links: list<array{label: string, url: string}>} */
    public function toArray(): array
    {
        return ['level' => $this->level, 'title' => $this->title, 'body' => $this->body, 'persistent' => $this->persistent, 'links' => $this->links];
    }
}
