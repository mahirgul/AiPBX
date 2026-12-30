<?php

declare(strict_types=1);

namespace PBX\Destinations;

require_once __DIR__ . '/PBXDestinationInterface.php';

/**
 * Extended destination contract for first-class AiPBX plugins (`hooks.destination = true`).
 *
 * Strictly lower-triangular: depends only on PBXDestinationInterface.
 * Enables a plugin to register itself in DestinationRegistry (so inbound DIDs,
 * classic IVRs, time conditions, ring groups, etc. can route to it), emit its
 * own Asterisk dialplan jump lines, and optionally expose dialable internal
 * numbers with full core conflict detection (`src/internal_numbers.php`).
 */
interface PBXPluginDestinationInterface extends PBXDestinationInterface
{
    /**
     * Return Asterisk dialplan lines (e.g. ` same => n,Goto(aipbx-plg-...,s,1)`).
     * Returning an empty string causes the caller to fall back to `Hangup()`.
     */
    public function buildDialplanLines(string $destId, string $origDid = '', int $depth = 0): string;

    /**
     * CSS badge class used in destination pills across the admin portal.
     */
    public function getBadgeClass(): string;

    /**
     * Unique internal-number source key (e.g. 'visual_ivr'), or '' if this
     * plugin destination does not assign optional internal dial numbers.
     */
    public function getInternalNumberSourceKey(): string;

    /**
     * Localized human-readable label for internal-number conflict messages.
     */
    public function getInternalNumberUiLabel(): string;

    /**
     * Active/published records that should be compiled into [internal-numbers-pbx].
     *
     * @return list<array{id: int, number: string, label: string, dest_id: string}>
     */
    public function getInternalNumbers(): array;

    /**
     * All records carrying an internal number (including inactive/draft) so
     * central conflict checks prevent duplicate assignments.
     *
     * @return list<array{id: int, number: string, label: string}>
     */
    public function getAllInternalNumbers(): array;
}
