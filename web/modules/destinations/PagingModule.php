<?php
namespace PBX\Destinations;

/**
 * Destination type 'paging': paging / announcement speaker groups (pbx_paging_groups).
 */
class PagingModule implements PBXDestinationInterface
{
    public function getKey(): string
    {
        return 'paging';
    }

    public function getName(): string
    {
        return '📢 ' . \t('dest.paging');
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
                 FROM pbx_paging_groups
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
            'type' => 'paging',
            'id' => $destId,
        ];
    }
}

DestinationRegistry::register(new PagingModule());
