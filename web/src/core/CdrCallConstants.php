<?php

declare(strict_types=1);

/**
 * Pure L0 CDR call direction and SQL predicate constants shared by
 * repositories (DashboardRepository, CdrReportRepository) and CdrCallAnalyzer.
 */
final class CdrCallConstants
{
    public const INBOUND = 'inbound';
    public const OUTBOUND = 'outbound';
    public const INTERNAL = 'internal';
    public const TRANSIT = 'transit';

    /** MariaDB REGEXP for a channel that belongs to an extension (kept in sync with CdrCallAnalyzer::endpoint()). */
    public const SQL_EXT_CHANNEL = '^PJSIP/[0-9]+(-[a-z]+)*-[0-9a-f]+$';

    /**
     * A CDR row (alias c) that a person answered. A call is answered when it
     * enters a queue (so the caller hears music and announcements), which makes
     * the queue row ANSWERED even when no agent took it: that row has no
     * destination channel and does not count.
     */
    public const SQL_ANSWERED_LEG = "(c.disposition = 'ANSWERED' AND NOT (c.lastapp = 'Queue' AND COALESCE(c.dstchannel, '') = ''))";
}
