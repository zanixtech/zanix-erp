<?php

namespace App\Jobs;

use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\Mail\DocumentMail;
use App\Messaging\TenantMailer;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Language;
use App\Models\PrintFormat;
use App\Models\User;
use App\Printing\PrintRenderer;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Emails a document with its PDF in the background (spec §3: email is queued).
 * Runs in the tenant's context (stancl's queue bootstrapper). Logs "emailed"
 * in the document's activity; on failure tells the sender why (spec §4.10).
 */
class SendDocumentEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     */
    public function __construct(
        public string $doctype,
        public int $documentId,
        public array $to,
        public array $cc,
        public string $subject,
        public string $message,
        public ?int $formatId,
        public string $locale,
        public int $userId,
    ) {}

    public function handle(TenantMailer $mailer, PrintRenderer $renderer, AuditTrail $audit): void
    {
        $user = User::query()->find($this->userId);
        auth()->setUser($user);
        $docType = DocType::named($this->doctype);
        $document = Document::for($docType)->newQuery()->findOrFail($this->documentId);
        $format = $this->formatId ? PrintFormat::query()->find($this->formatId) : null;

        $pdf = $renderer->pdf($document, $format, $this->locale);
        $mailer->mailer()->to($this->to)->send(new DocumentMail(
            $this->subject,
            $this->message,
            $pdf,
            Str::slug($docType->displayLabel().' '.$document->title()).'.pdf',
            $this->cc,
            Language::directionOf($this->locale),
        ));

        $audit->record($document, Activity::Emailed, $user, ['to' => implode(', ', [...$this->to, ...$this->cc])]);

        $user && Notification::make()->success()
            ->title(__(':doctype :name was emailed to :to.', ['doctype' => $docType->displayLabel(), 'name' => $document->title(), 'to' => implode(', ', $this->to)]))
            ->sendToDatabase($user);
    }

    public function failed(Throwable $e): void
    {
        if ($user = User::query()->find($this->userId)) {
            Notification::make()->danger()->persistent()
                ->title(__('The email to :to could not be sent.', ['to' => implode(', ', $this->to)]))
                ->body(__('The mail server said: :reason. Check the address, or ask an administrator to check Settings → Email.', ['reason' => Str::limit($e->getMessage(), 300)]))
                ->sendToDatabase($user);
        }
    }
}
