<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class TrackCloudAiFeatureUsage extends AbstractMigration
{
    public function change(): void
    {
        $this->table('ai_cloud_feature_usage', ['id' => false, 'primary_key' => ['provider', 'month', 'feature', 'unit']])
            ->addColumn('provider', 'string', ['limit' => 80])
            ->addColumn('month', 'char', ['limit' => 7])
            ->addColumn('feature', 'string', ['limit' => 40])
            ->addColumn('unit', 'string', ['limit' => 20])
            ->addColumn('amount', 'decimal', ['precision' => 18, 'scale' => 3, 'default' => 0])
            ->addIndex(['month'])
            ->create();
    }
}
