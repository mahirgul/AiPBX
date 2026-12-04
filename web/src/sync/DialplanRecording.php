<?php

declare(strict_types=1);

/** Build the recording path expression shared by the dialplan generators. */
function dialplanRecordingPath(string $kind, string $destination = '', string $format = 'wav'): string
{
    $target = $destination !== '' ? '_to_' . $destination : '';
    return "/var/spool/asterisk/monitor/{$kind}_\${STRFTIME(\${EPOCH},,%Y%m%d_%H%M%S)}"
        . "_\${FILTER(0-9+,\${CALLERID(num)})}{$target}_\${FILTER(0-9A-Za-z._,\${UNIQUEID})}.{$format}";
}
