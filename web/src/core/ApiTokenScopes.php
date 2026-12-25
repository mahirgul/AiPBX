<?php

declare(strict_types=1);

/**
 * L0 scope-matching rules shared by ApiTokenService (L2) and ApiRequestContext (L1)
 * without introducing circular dependencies between core auth and token management.
 */
final class ApiTokenScopes
{
    /**
     * True when a token's scope list is strictly dedicated to `$requiredScope`
     * (plus optional explicitly permitted `$additionalScopes`) and carries no
     * wildcard or unrelated grants.
     *
     * @param array<mixed> $scopes
     * @param list<string> $additionalScopes
     */
    public static function matchesDedicatedScopes(array $scopes, string $requiredScope, array $additionalScopes = []): bool
    {
        return array_is_list($scopes)
            && in_array($requiredScope, $scopes, true)
            && array_all(
                $scopes,
                static fn(mixed $scope): bool => $scope === $requiredScope || in_array($scope, $additionalScopes, true)
            );
    }
}
