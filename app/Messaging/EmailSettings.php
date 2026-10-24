<?php

namespace App\Messaging;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;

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
