<?php

use App\Modules\Listings\Benchmark\PlanSummary;

function samplePlan(): array
{
    return [
        'Plan' => [
            'Node Type' => 'Limit', 'Actual Rows' => 21, 'Actual Loops' => 1,
            'Shared Hit Blocks' => 30, 'Shared Read Blocks' => 2,
            'Plans' => [[
                'Node Type' => 'Index Scan', 'Index Name' => 'listings_created_at_id_index', 'Actual Rows' => 21, 'Actual Loops' => 1,
                'Rows Removed by Filter' => 4,
            ]],
        ],
        'Execution Time' => 1.25,
    ];
}

it('summarises the nodes, the rows read and returned, the buffers and the time of an EXPLAIN plan', function () {
    $summary = PlanSummary::fromExplain(samplePlan());

    expect($summary->nodes)->toBe('Limit > Index Scan (listings_created_at_id_index)')
        ->and($summary->rowsReturned)->toBe(21)
        ->and($summary->rowsRead)->toBe(25)
        ->and($summary->bufferHits)->toBe(30)
        ->and($summary->bufferReads)->toBe(2)
        ->and($summary->milliseconds)->toBe(1.25);
});

it('counts the rows of a scan over all its loops and the rows a bitmap recheck discarded', function () {
    $plan = ['Plan' => [
        'Node Type' => 'Bitmap Heap Scan', 'Actual Rows' => 10, 'Actual Loops' => 2, 'Rows Removed by Filter' => 5, 'Rows Removed by Index Recheck' => 3,
        'Shared Hit Blocks' => 1, 'Shared Read Blocks' => 0,
        'Plans' => [['Node Type' => 'Bitmap Index Scan', 'Index Name' => 'i', 'Actual Rows' => 99, 'Actual Loops' => 1]],
    ], 'Execution Time' => 2.0];

    $summary = PlanSummary::fromExplain($plan);

    expect($summary->rowsRead)->toBe(10 * 2 + 5 * 2 + 3 * 2)
        ->and($summary->nodes)->toBe('Bitmap Heap Scan > Bitmap Index Scan (i)');
});
