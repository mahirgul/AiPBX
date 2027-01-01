<?php

declare(strict_types=1);

/**
 * OpenAPI 3.1 Specification builder for `/api/v1/openapi.json`.
 */
final class ApiV1OpenApi
{
    public static function serve(): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, private');
        $spec = [
            'openapi' => '3.1.0',
            'info'    => [
                'title'       => 'AiPBX REST API & Plugin Platform',
                'version'     => defined('AIPBX_VERSION') ? AIPBX_VERSION : '1.0.0',
                'description' => 'Full-coverage stateless REST API for managing AiPBX extensions, trunks, routing, queues, calls, CDRs, webhooks, and plugins.',
            ],
            'servers' => [
                ['url' => '/api/v1', 'description' => 'AiPBX REST API v1'],
            ],
            'components' => [
                'securitySchemes' => [
                    'BearerAuth' => [
                        'type'         => 'http',
                        'scheme'       => 'bearer',
                        'bearerFormat' => 'apbx_<token>',
                    ],
                ],
            ],
            'security' => [['BearerAuth' => []]],
            'paths'    => [
                '/system/info'             => ['get' => ['summary' => 'Get PBX version, time, and pending sync status', 'tags' => ['System']]],
                '/system/health'           => ['get' => ['summary' => 'Get system health check results', 'tags' => ['System']]],
                '/system/pending-sync'     => ['get' => ['summary' => 'List pending Asterisk configuration changes', 'tags' => ['System']]],
                '/system/apply-sync'       => ['post' => ['summary' => 'Apply all pending Asterisk changes with automatic rollback', 'tags' => ['System']]],
                '/system/audit-log'        => ['get' => ['summary' => 'List audit log records', 'tags' => ['System']]],
                '/system/settings'         => ['get' => ['summary' => 'Read public system settings including cc_sla_threshold_seconds', 'tags' => ['System']], 'patch' => ['summary' => 'Update runtime system settings (e.g. cc_sla_threshold_seconds)', 'tags' => ['System']]],
                '/users'                   => ['get' => ['summary' => 'List portal users', 'tags' => ['Users']], 'post' => ['summary' => 'Create user', 'tags' => ['Users']]],
                '/users/{id}'              => ['get' => ['summary' => 'Get user', 'tags' => ['Users']], 'patch' => ['summary' => 'Update user', 'tags' => ['Users']], 'delete' => ['summary' => 'Delete user', 'tags' => ['Users']]],
                '/roles'                   => ['get' => ['summary' => 'List roles and RBAC permissions', 'tags' => ['Users']]],
                '/extensions'              => ['get' => ['summary' => 'List SIP/Fax extensions', 'tags' => ['PBX']], 'post' => ['summary' => 'Create extension', 'tags' => ['PBX']]],
                '/extensions/{id}/pairing' => ['post' => ['summary' => 'One-time mobile sign-in link and QR for an extension (scope users:write; extension users and agents only)', 'tags' => ['PBX']]],
                '/clientfence/{order_id}'   => ['get' => ['summary' => 'Get the SIP account owned by a ClientFence order (clientfence:write)', 'tags' => ['PBX']], 'put' => ['summary' => 'Provision one SIP account per ClientFence order (clientfence:write)', 'tags' => ['PBX']], 'delete' => ['summary' => 'Disable and release the SIP extension owned by a ClientFence order (clientfence:write)', 'tags' => ['PBX']]],
                '/clientfence/{order_id}/suspend' => ['post' => ['summary' => 'Suspend the SIP account owned by this order', 'tags' => ['PBX']]],
                '/clientfence/{order_id}/resume' => ['post' => ['summary' => 'Resume the SIP account owned by this order', 'tags' => ['PBX']]],
                '/clientfence/{order_id}/cancel' => ['post' => ['summary' => 'Disable and retain the SIP account owned by this order', 'tags' => ['PBX']]],
                '/clientfence/{order_id}/pairing' => ['post' => ['summary' => 'Issue a one-time mobile link for an active ClientFence order', 'tags' => ['PBX']]],
                '/extensions/{id}'         => ['get' => ['summary' => 'Get extension', 'tags' => ['PBX']], 'patch' => ['summary' => 'Update extension', 'tags' => ['PBX']], 'delete' => ['summary' => 'Remove extension', 'tags' => ['PBX']]],
                '/trunks'                  => ['get' => ['summary' => 'List SIP trunks', 'tags' => ['PBX']], 'post' => ['summary' => 'Create SIP trunk', 'tags' => ['PBX']]],
                '/trunks/{id}'             => ['get' => ['summary' => 'Get SIP trunk', 'tags' => ['PBX']], 'patch' => ['summary' => 'Update SIP trunk', 'tags' => ['PBX']], 'delete' => ['summary' => 'Delete SIP trunk', 'tags' => ['PBX']]],
                '/did-routes'              => ['get' => ['summary' => 'List inbound DID routes', 'tags' => ['PBX']], 'post' => ['summary' => 'Create inbound DID route', 'tags' => ['PBX']]],
                '/did-routes/{id}'         => ['get' => ['summary' => 'Get inbound DID route', 'tags' => ['PBX']], 'patch' => ['summary' => 'Update inbound DID route', 'tags' => ['PBX']], 'delete' => ['summary' => 'Delete inbound DID route', 'tags' => ['PBX']]],
                '/outbound-routes'         => ['get' => ['summary' => 'List outbound routes', 'tags' => ['PBX']], 'post' => ['summary' => 'Create outbound route', 'tags' => ['PBX']]],
                '/outbound-routes/{id}'    => ['get' => ['summary' => 'Get outbound route', 'tags' => ['PBX']], 'patch' => ['summary' => 'Update outbound route', 'tags' => ['PBX']], 'delete' => ['summary' => 'Delete outbound route', 'tags' => ['PBX']]],
                '/ivrs'                    => ['get' => ['summary' => 'List IVR menus & digit entries', 'tags' => ['PBX']], 'post' => ['summary' => 'Create IVR menu', 'tags' => ['PBX']]],
                '/ivrs/{id}'               => ['get' => ['summary' => 'Get IVR menu', 'tags' => ['PBX']], 'patch' => ['summary' => 'Update IVR menu', 'tags' => ['PBX']], 'delete' => ['summary' => 'Delete IVR menu', 'tags' => ['PBX']]],
                '/time-conditions'         => ['get' => ['summary' => 'List time conditions', 'tags' => ['PBX']], 'post' => ['summary' => 'Create time condition', 'tags' => ['PBX']]],
                '/time-groups'             => ['get' => ['summary' => 'List time groups', 'tags' => ['PBX']], 'post' => ['summary' => 'Create time group', 'tags' => ['PBX']]],
                '/ring-groups'             => ['get' => ['summary' => 'List ring groups', 'tags' => ['PBX']], 'post' => ['summary' => 'Create ring group', 'tags' => ['PBX']]],
                '/conferences'             => ['get' => ['summary' => 'List conference rooms', 'tags' => ['PBX']], 'post' => ['summary' => 'Create conference room', 'tags' => ['PBX']]],
                '/conferences/{id}'        => ['get' => ['summary' => 'Get conference room', 'tags' => ['PBX']], 'patch' => ['summary' => 'Update conference room', 'tags' => ['PBX']], 'delete' => ['summary' => 'Delete conference room', 'tags' => ['PBX']]],
                '/conferences/{id}/members'=> ['get' => ['summary' => 'List live participants in conference room', 'tags' => ['PBX']]],
                '/meetings'                => ['get' => ['summary' => 'List scheduled video meetings', 'tags' => ['PBX']], 'post' => ['summary' => 'Schedule video meeting', 'tags' => ['PBX']]],
                '/meetings/{id}'           => ['get' => ['summary' => 'Get video meeting details and invites', 'tags' => ['PBX']], 'patch' => ['summary' => 'Update video meeting', 'tags' => ['PBX']], 'delete' => ['summary' => 'Cancel video meeting', 'tags' => ['PBX']]],
                '/meetings/{id}/invites'   => ['post' => ['summary' => 'Add and email external guest invite to video meeting', 'tags' => ['PBX']]],
                '/queues'                  => ['get' => ['summary' => 'List call center queues', 'tags' => ['Queues']], 'post' => ['summary' => 'Create queue', 'tags' => ['Queues']]],
                '/queues/live'             => ['get' => ['summary' => 'Live queue and agent telemetry', 'tags' => ['Queues']]],
                '/calls/active'            => ['get' => ['summary' => 'List active Asterisk channels', 'tags' => ['Calls']]],
                '/calls/originate'         => ['post' => ['summary' => 'Click-to-call originate', 'tags' => ['Calls']]],
                '/calls/hangup'            => ['post' => ['summary' => 'Hangup an active channel', 'tags' => ['Calls']]],
                '/cdr'                     => ['get' => ['summary' => 'Query Call Detail Records (CDR)', 'tags' => ['Calls']]],
                '/contacts'                => ['get' => ['summary' => 'Search the address book (q: name, company, e-mail or number)', 'tags' => ['Contacts']], 'post' => ['summary' => 'Add a contact (with external_id: add or update)', 'tags' => ['Contacts']]],
                '/contacts/lookup'         => ['get' => ['summary' => 'Find the contact of a caller number (any spelling)', 'tags' => ['Contacts']]],
                '/contacts/{id}'           => ['get' => ['summary' => 'Get a contact', 'tags' => ['Contacts']], 'patch' => ['summary' => 'Change a contact', 'tags' => ['Contacts']], 'delete' => ['summary' => 'Delete a contact', 'tags' => ['Contacts']]],
                '/recordings/{id}'         => ['get' => ['summary' => 'Audio of a call record (id from /cdr or the call events); ?download=1 as attachment', 'tags' => ['Calls']]],
                '/voicemails'              => ['get' => ['summary' => 'List voicemails for an extension', 'tags' => ['Calls']]],
                '/web-widgets'             => ['get' => ['summary' => 'List website call widgets', 'tags' => ['Plugins']], 'post' => ['summary' => 'Create or update website call widget', 'tags' => ['Plugins']]],
                '/webhooks'                => ['get' => ['summary' => 'List outbound webhooks', 'tags' => ['Webhooks']], 'post' => ['summary' => 'Create outbound webhook', 'tags' => ['Webhooks']]],
                '/plugins'                 => ['get' => ['summary' => 'List official catalog and custom plugins', 'tags' => ['Plugins']]],
                '/plugins/{slug}/enable'   => ['post' => ['summary' => 'Install and enable a plugin', 'tags' => ['Plugins']]],
                '/plugins/{slug}/disable'  => ['post' => ['summary' => 'Disable a plugin', 'tags' => ['Plugins']]],
                '/plugins/{slug}/settings' => ['get' => ['summary' => 'Read plugin settings', 'tags' => ['Plugins']], 'patch' => ['summary' => 'Update plugin settings', 'tags' => ['Plugins']]],
                '/plugins/{slug}/kv/{collection}/{key}' => ['get' => ['summary' => 'Get plugin KV item', 'tags' => ['Plugins']], 'put' => ['summary' => 'Store plugin KV item', 'tags' => ['Plugins']], 'delete' => ['summary' => 'Delete plugin KV item', 'tags' => ['Plugins']]],
            ],
        ];
        echo json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }
}
