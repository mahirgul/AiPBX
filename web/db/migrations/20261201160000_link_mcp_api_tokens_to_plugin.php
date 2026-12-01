<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class LinkMcpApiTokensToPlugin extends AbstractMigration
{
    public function up(): void
    {
        $tokens = $this->fetchAll("SELECT id, scopes_json FROM sys_api_tokens WHERE plugin_slug IS NULL AND scopes_json LIKE '%mcp:read%'");
        foreach ($tokens as $token) {
            $scopes = json_decode((string) $token['scopes_json'], true);
            if (!is_array($scopes) || !in_array('mcp:read', $scopes, true)) {
                continue;
            }
            foreach ($scopes as $scope) {
                if (!is_string($scope) || (!in_array($scope, ['mcp:read', 'mcp:restricted'], true) && !preg_match('/^mcp-tool:[a-z0-9_]+$/D', $scope))) {
                    continue 2;
                }
            }
            $this->execute("UPDATE sys_api_tokens SET plugin_slug = 'pbx-mcp' WHERE plugin_slug IS NULL AND id = " . (int) $token['id']);
        }
    }

    public function down(): void
    {
        // Token ownership is valid in earlier releases as well.
    }
}
