<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/PbxMcpAdmin.php';

return static function (string $slug, array $settings): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['mcp_action'])) {
        return [];
    }
    return PbxMcpAdmin::handle($slug, $_POST);
};
