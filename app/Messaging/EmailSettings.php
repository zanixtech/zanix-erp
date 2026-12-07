<?php

namespace App\Messaging;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How a company sends email (spec §4.7): through its own account, or Zanix's
 * only if it explicitly chose that. Never a silent fallback. The password is
 * encrypted at rest (spec §4.9).
 */
final readonly class EmailSettings
{
    public const KEY = 'email';

    public const NONE = 'none';

    public const OWN = 'own';

    public const PLATFORM = 'platform';

    public function __construct(
        public string $mode = self::NONE,
        public ?string $host = null,
        public int $port = 587,
        public string $encryption = 'tls',   // tls | ssl | none
        public ?string $username = null,
        public ?string $password = null,      // plain text in memory only
        public ?string $fromAddress = null,
        public ?string $fromName = null,
    ) {}

    /** @return array<string, array{label: string, description: string}> the ways a company may send email; Zanix's own only when it runs one */
    public static function modes(): array
    {
        return array_filter([
            self::OWN => ['label' => __('From our own email account (recommended)'), 'description' => __('Invoices and messages come from your address, and replies reach you.')],
            self::PLATFORM => config('zanix.platform_email') ? ['label' => __('From Zanix\'s email'), 'description' => __('Sent by Zanix on your behalf. Replies don\'t reach you.')] : null,
            self::NONE => ['label' => __('Don\'t send email'), 'description' => __('Nothing is sent; people are told email isn\'t set up.')],
        ]);
    }

    /** @return array<string, string> */
    public static function encryptions(): array
    {
        return ['tls' => 'TLS / STARTTLS (587)', 'ssl' => 'SSL (465)', 'none' => __('None')];
    }

    /**
     * Saves what an administrator chose on the email settings screen. An empty password keeps the saved one.
     *
     * @param  array<string, mixed>  $state
     *
     * @throws ValidationException keyed by field
     */
    public static function saveForm(array $state): self
    {
        $own = ($state['mode'] ?? null) === self::OWN;
        Validator::make($state, [
            'mode' => ['required', Rule::in(array_keys(self::modes()))],
            'host' => [$own ? 'required' : 'nullable', 'string', 'max:190'],
            'port' => [$own ? 'required' : 'nullable', 'integer', 'between:1,65535'],
            'encryption' => ['nullable', Rule::in(array_keys(self::encryptions()))],
            'username' => ['nullable', 'string', 'max:190'],
            'password' => ['nullable', 'string', 'max:500'],
            'from_address' => [$own ? 'required' : 'nullable', 'email', 'max:190'],
            'from_name' => ['nullable', 'string', 'max:190'],
        ], [], [
            'host' => __('Server (SMTP host)'), 'port' => __('Port'), 'from_address' => __('Send from address'),
        ])->validate();

        $settings = new self(
            mode: $state['mode'],
            host: $state['host'] ?? null,
            port: (int) ($state['port'] ?? 587),
            encryption: $state['encryption'] ?? 'tls',
            username: $state['username'] ?? null,
            password: filled($state['password'] ?? null) ? $state['password'] : self::current()->password,
            fromAddress: $state['from_address'] ?? null,
            fromName: $state['from_name'] ?? null,
        );
        $settings->save();

        return $settings;
    }

    public static function current(): self
    {
        $v = (array) Setting::get(self::KEY, []);

        return new self(
            mode: $v['mode'] ?? self::NONE,
            host: $v['host'] ?? null,
            port: (int) ($v['port'] ?? 587),
            encryption: $v['encryption'] ?? 'tls',
            username: $v['username'] ?? null,
            password: isset($v['password']) && $v['password'] !== '' ? Crypt::decryptString($v['password']) : null,
            fromAddress: $v['from_address'] ?? null,
            fromName: $v['from_name'] ?? null,
        );
    }

    public function save(): void
    {
        Setting::put(self::KEY, [
            'mode' => $this->mode,
            'host' => $this->host,
            'port' => $this->port,
            'encryption' => $this->encryption,
            'username' => $this->username,
            'password' => $this->password !== null && $this->password !== '' ? Crypt::encryptString($this->password) : null,
            'from_address' => $this->fromAddress,
            'from_name' => $this->fromName,
        ]);
    }

    public function isConfigured(): bool
    {
        return ($this->mode === self::PLATFORM && config('zanix.platform_email'))
            || ($this->mode === self::OWN && filled($this->host) && filled($this->fromAddress));
    }
}
