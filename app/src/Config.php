<?php

declare(strict_types=1);

namespace Santa;

/**
 * Runtime settings. The data folder (SQLite file and config.local.php) lives outside the web root:
 * SANTA_DATA_DIR, or ../../data/santa relative to this app.
 * config.local.php is written on the server by the owner and is never deployed or committed.
 */
final class Config
{
    /** @param array<string, mixed> $values */
    private function __construct(public readonly string $dataDir, private array $values)
    {
    }

    public static function load(string $appDir): self
    {
        $dataDir = getenv('SANTA_DATA_DIR') ?: dirname($appDir, 2) . '/data/santa';
        $values = [
            'base_url' => getenv('SANTA_BASE_URL') ?: 'https://santa.example.org',
            'mail_from' => getenv('SANTA_MAIL_FROM') ?: 'noreply@example.org',
            'contact' => 'info@example.org',
            // Secret path for registration without a group invite. Empty disables this entry point.
            'organizer_token' => getenv('SANTA_ORGANIZER_TOKEN') ?: '',
            'smtp' => [
                'host' => getenv('SANTA_SMTP_HOST') ?: 'localhost',
                'port' => (int) (getenv('SANTA_SMTP_PORT') ?: 1025),
                'user' => getenv('SANTA_SMTP_USER') ?: '',
                'password' => getenv('SANTA_SMTP_PASSWORD') ?: '',
            ],
        ];
        $local = $dataDir . '/config.local.php';
        if (is_file($local)) {
            $override = require $local;
            if (is_array($override)) {
                $values = array_replace_recursive($values, $override);
            }
        }

        return new self($dataDir, $values);
    }

    public function baseUrl(): string
    {
        return rtrim((string) $this->values['base_url'], '/');
    }

    public function mailFrom(): string
    {
        return (string) $this->values['mail_from'];
    }

    public function organizerToken(): string
    {
        return (string) ($this->values['organizer_token'] ?? '');
    }

    public function contact(): string
    {
        return (string) $this->values['contact'];
    }

    /** @return array{host: string, port: int, user: string, password: string} */
    public function smtp(): array
    {
        $s = (array) $this->values['smtp'];

        return [
            'host' => (string) ($s['host'] ?? ''),
            'port' => (int) ($s['port'] ?? 465),
            'user' => (string) ($s['user'] ?? ''),
            'password' => (string) ($s['password'] ?? ''),
        ];
    }
}
