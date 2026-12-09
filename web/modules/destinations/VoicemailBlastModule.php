<?php
namespace PBX\Destinations;

/**
 * Destination type 'voicemail_blast': multi-mailbox voicemail blast group (pbx_voicemail_blast_groups).
 */
class VoicemailBlastModule implements PBXDestinationInterface
{
    public function getKey(): string
    {
        return 'voicemail_blast';
    }

    public function getName(): string
    {
        return '📥 ' . \t('dest.voicemail_blast');
    }

    public function getOptions(): array
    {
        try {
            $db = \getDB();
            $stmt = $db->query(
                "SELECT id,
                        CASE
                            WHEN internal_number IS NOT NULL AND internal_number <> ''
                            THEN CONCAT(name, ' (', internal_number, ')')
                            ELSE name
                        END AS name
                 FROM pbx_voicemail_blast_groups
                 WHERE is_active = 1
                 ORDER BY name ASC"
            );
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function resolve($agi, string $destId): array
    {
        return [
            'type' => 'voicemail_blast',
            'id' => $destId,
        ];
    }
}

DestinationRegistry::register(new VoicemailBlastModule());
