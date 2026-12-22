<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\EstimatedPlan;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EstimatedPlanTest extends TestCase
{
    #[Test]
    public function from_metrics_parses_server_shape(): void
    {
        $plan = EstimatedPlan::fromMetrics([
            'plan_kind' => 'filter',
            'rows_scanned' => '100',
            'rows_returned' => '12',
            'bytes_read' => '4096',
            'duration_ms' => '4',
            'cloud_cost_usd' => '0.000123',
            'confidence' => 'high',
            'future_metric' => 'kept',
        ]);

        self::assertSame('filter', $plan->planKind);
        self::assertSame(100, $plan->rowsScanned);
        self::assertSame(12, $plan->rowsReturned);
        self::assertSame(4096, $plan->bytesRead);
        self::assertSame(4, $plan->durationMs);
        self::assertSame(4, $plan->estimatedDuration);
        self::assertSame(4, $plan->estimatedDurationMs);
        self::assertSame(0.000123, $plan->cloudCostUsd);
        self::assertSame('high', $plan->confidence);
        self::assertSame('kept', $plan->raw['future_metric']);
    }

    #[Test]
    public function unknown_rows_returned_becomes_null(): void
    {
        $plan = EstimatedPlan::fromExplainRows([
            ['metric' => 'plan_kind', 'value' => 'aggregate'],
            ['metric' => 'rows_scanned', 'value' => '9'],
            ['metric' => 'rows_returned', 'value' => 'unknown'],
            ['metric' => 'bytes_read', 'value' => '512'],
            ['metric' => 'duration_ms', 'value' => '1'],
            ['metric' => 'cloud_cost_usd', 'value' => '0.000000'],
            ['metric' => 'confidence', 'value' => 'low'],
        ]);

        self::assertSame('aggregate', $plan->planKind);
        self::assertNull($plan->rowsReturned);
        self::assertSame('unknown', $plan->raw['rows_returned']);
    }

    #[Test]
    public function repeated_access_paths_are_all_kept_in_order(): void
    {
        $rows = [
            ['metric' => 'plan_kind', 'value' => 'join'],
            ['metric' => 'access_path', 'value' => 'index customers.country'],
            ['metric' => 'index_state', 'value' => 'ready'],
            ['metric' => 'access_path', 'value' => 'full scan orders'],
            ['metric' => 'access_path', 'value' => 'index orders.customer_id'],
            ['metric' => 'index_state', 'value' => 'building'],
            ['metric' => 'rows_scanned', 'value' => '12'],
            ['metric' => 'rows_returned', 'value' => 'unknown'],
            ['metric' => 'future_metric', 'value' => 'x'],
            ['metric' => 'future_metric', 'value' => 'y'],
        ];

        $plan = EstimatedPlan::fromExplainRows($rows);

        self::assertSame('join', $plan->planKind);
        self::assertCount(3, $plan->accessPaths);
        self::assertSame('index customers.country', $plan->accessPaths[0]->accessPath);
        self::assertSame('ready', $plan->accessPaths[0]->indexState);
        self::assertSame('full scan orders', $plan->accessPaths[1]->accessPath);
        self::assertNull($plan->accessPaths[1]->indexState);
        self::assertSame('index orders.customer_id', $plan->accessPaths[2]->accessPath);
        self::assertSame('building', $plan->accessPaths[2]->indexState);
        self::assertSame($rows, $plan->rawRows);
        self::assertNull($plan->rowsReturned);
        // Compat map: last value per metric.
        self::assertSame('index orders.customer_id', $plan->raw['access_path']);
        self::assertSame('y', $plan->toArray()['future_metric']);
    }

    #[Test]
    public function missing_and_malformed_metrics_never_fail(): void
    {
        $plan = EstimatedPlan::fromExplainRows([
            ['metric' => 'index_state', 'value' => 'orphan'],
            ['metric' => 'rows_scanned', 'value' => 'lots'],
            ['metric' => 'cloud_cost_usd', 'value' => 'n/a'],
            ['value' => 'no metric'],
            ['metric' => 'no value'],
            ['metric' => 'bytes_read', 'value' => null],
            ['metric' => 'duration_ms', 'value' => 7],
        ]);

        self::assertSame('', $plan->planKind);
        self::assertSame(0, $plan->rowsScanned);
        self::assertNull($plan->rowsReturned);
        self::assertSame(0, $plan->bytesRead);
        self::assertSame(7, $plan->durationMs);
        self::assertSame(0.0, $plan->cloudCostUsd);
        self::assertSame('unknown', $plan->confidence);
        self::assertSame([], $plan->accessPaths);
        self::assertCount(5, $plan->rawRows);

        $empty = EstimatedPlan::fromExplainRows([]);
        self::assertSame([], $empty->rawRows);
        self::assertSame('unknown', $empty->confidence);
    }

    #[Test]
    public function from_metrics_and_constructor_derive_rows_and_access_paths(): void
    {
        $plan = EstimatedPlan::fromMetrics(['access_path' => 'full scan customers', 'rows_scanned' => '5']);

        self::assertSame([
            ['metric' => 'access_path', 'value' => 'full scan customers'],
            ['metric' => 'rows_scanned', 'value' => '5'],
        ], $plan->rawRows);
        self::assertCount(1, $plan->accessPaths);
        self::assertSame('full scan customers', $plan->accessPaths[0]->accessPath);

        $legacy = new EstimatedPlan('project', 1, 1, 2, 3, 0.5, 'high', ['plan_kind' => 'project']);
        self::assertSame([['metric' => 'plan_kind', 'value' => 'project']], $legacy->rawRows);
        self::assertSame([], $legacy->accessPaths);
    }
}
