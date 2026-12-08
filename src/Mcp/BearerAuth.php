<?php

namespace GeneroWP\Assistant\Mcp;

use GeneroWP\Assistant\Plugin;

class BearerAuth implements AuthStrategyInterface
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
    ) {}

    public function headers(): array
    {
        $token = $this->resolveToken();
        if (! $token) {
            return [];
        }

        return ['Authorization' => 'Bearer '.$token];
    }

    public function isAuthenticated(): bool
    {
        return (bool) $this->resolveToken();
    }

    public function handleUnauthorized(): bool
    {
        return false;
    }

    private function resolveToken(): ?string
    {
        if (! empty($this->config['token'])) {
            $raw = (string) $this->config['token'];
            $decrypted = Encrypt::decrypt($raw);

            return $decrypted ?? $raw;
        }

        if (! empty($this->config['env'])) {
            $value = Plugin::env($this->config['env']);

            return $value ? (string) $value : null;
        }

        return null;
    }
}
