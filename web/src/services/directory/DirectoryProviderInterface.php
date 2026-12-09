<?php

declare(strict_types=1);

interface DirectoryProviderInterface
{
    /**
     * Fetch normalized upstream directory users.
     *
     * @param array<string, mixed> $config
     * @return list<array{
     *     external_id: string,
     *     username: string,
     *     email: string,
     *     full_name: string,
     *     enabled: bool,
     *     extension: string,
     *     groups: list<string>
     * }>
     */
    public function fetchUsers(array $config, string $secret): array;

    /**
     * Verify connectivity and credentials against the directory.
     *
     * @param array<string, mixed> $config
     * @return array{ok: bool, message: string, sample_count?: int}
     */
    public function testConnection(array $config, string $secret): array;
}
