<?php

declare(strict_types=1);

/**
 * Loopback endpoint for [sub-phonebook-name]: Asterisk asks for the address book name of an
 * inbound caller before the call rings anyone. "NAME:<name>" when found, "NONE" otherwise.
 * A dialplan requesting VIP information receives "VIP:<name>" for a matched VIP contact.
 */
if (!defined('AIPBX_NO_SESSION')) {
    define('AIPBX_NO_SESSION', true);
}
require_once dirname(__DIR__) . '/src/core/LoopbackAuth.php';
if (!LoopbackAuth::isStrictLoopback()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'NONE';
    exit(0);
}

require_once dirname(__DIR__) . '/config.php';
if (!LoopbackAuth::verifyDialplan('phonebook_name')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'NONE';
    exit(0);
}
require_once dirname(__DIR__) . '/src/services/PhonebookService.php';
require_once dirname(__DIR__) . '/src/services/ConnectionService.php';

header('Content-Type: text/plain; charset=utf-8');
try {
    $num = (string) ($_GET['num'] ?? '');
    $contact = PhonebookService::findByNumber($num);
    $name = $contact ? PhonebookService::callerIdName($contact) : '';
    if ($name === '') {
        $ext = ConnectionService::lookupCaller($num);
        if ($ext && $ext['display_name'] !== '') {
            $name = PhonebookService::callerIdName([
                'display_name' => $ext['display_name'],
                'company' => $ext['company'],
            ]);
        }
    }
    $name = str_replace(["\r", "\n"], '', $name);
    $vip = ($_GET['include_vip'] ?? '') === '1' && !empty($contact['is_vip']);
    echo $name !== '' ? ($vip ? 'VIP:' : 'NAME:') . $name : 'NONE';
} catch (\Throwable $e) {
    error_log('[phonebook_name] ' . $e->getMessage());
    echo 'NONE';
}
