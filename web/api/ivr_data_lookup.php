<?php

declare(strict_types=1);

/**
 * Loopback endpoint of Dynamic Routing (database and URL sources).
 * Called by Asterisk CURL() during a call.
 * Returns: <status>|<value>|NAME=value|... (status: found, not_found, timeout)
 */
if (!defined('AIPBX_NO_SESSION')) {
    define('AIPBX_NO_SESSION', true);
}
require_once dirname(__DIR__) . '/src/core/LoopbackAuth.php';
if (!LoopbackAuth::isStrictLoopback()) {
    http_response_code(403);
    echo "timeout|forbidden\n";
    exit(1);
}

require_once dirname(__DIR__) . '/config.php';
if (!LoopbackAuth::verifyDialplan('ivr_data_lookup')) {
    http_response_code(403);
    echo "timeout|forbidden\n";
    exit(1);
}
require_once dirname(__DIR__) . '/src/services/IvrDataStepService.php';

$stepId = (int) ($_GET['step_id'] ?? 0);
if ($stepId <= 0) {
    echo "not_found|\n";
    exit(0);
}

$hit = (string) ($_GET['hit'] ?? '');
if ($hit !== '') {
    IvrDataStepService::recordBranchHit($stepId, $hit);
    echo "OK\n";
    exit(0);
}

// The variables the step's query or URL uses (SyncIvrDataSteps sends only those).
$values = [];
foreach ($_GET as $k => $v) {
    if (is_string($k) && is_string($v) && $k !== 'step_id') {
        $values[$k] = mb_substr(trim($v), 0, 256);
    }
}
echo DataSourceService::encodeAnswer(IvrDataStepService::performLookup($stepId, $values));
exit(0);
