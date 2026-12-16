<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

use InvalidArgumentException;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $name,
        public string $user,
        public string $password,
    ) {
        if ($this->host === '' || $this->name === '' || $this->user === '') {
            throw new InvalidArgumentException('Database host, name, and user must not be empty.');
        }

        if ($this->port <= 0 || $this->port > 65535) {
            throw new InvalidArgumentException('Database port must be between 1 and 65535.');
        }
    }

    /**
     * @param array<string, string|false> $env
     */
    public static function fromEnv(array $env = []): self
    {
        $read = static function (string $key, string $default) use ($env): string {
            if (array_key_exists($key, $env) && $env[$key] !== false) {
                return $env[$key];
            }

            $val = getenv($key);
            return $val !== false ? $val : $default;
        };

        $portRaw = $read('DB_PORT', '5432');
        if (!ctype_digit($portRaw)) {
            throw new InvalidArgumentException(sprintf('Invalid DB_PORT value: "%s".', $portRaw));
        }

        return new self(
            host: $read('DB_HOST', '127.0.0.1'),
            port: (int) $portRaw,
            name: $read('DB_NAME', 'sync'),
            user: $read('DB_USER', 'sync'),
            password: $read('DB_PASSWORD', 'sync'),
        );
    }

    public function dsn(): string
    {
        return sprintf('pgsql:host=%s;port=%d;dbname=%s', $this->host, $this->port, $this->name);
    }
}
