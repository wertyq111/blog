<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 为获客雷达企业表增加首次正式入库日期字段，并仅为存量正式获客（sales）企业回填日期。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function up(): void
    {
        Schema::table('lead_radar_companies', function (Blueprint $table) {
            $table->date('first_formal_date')
                ->nullable()
                ->after('primary_batch_key')
                ->comment('首次正式入库日期（北京时间 YYYY-MM-DD，历史/盲测/旧库导入为 NULL）');

            $table->index(['source', 'first_formal_date'], 'idx_source_first_formal_date');
        });

        $this->backfillExistingSalesCompanies();
    }

    /**
     * 回滚首次正式入库日期字段及索引。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    public function down(): void
    {
        Schema::table('lead_radar_companies', function (Blueprint $table) {
            $table->dropIndex('idx_source_first_formal_date');
            $table->dropColumn('first_formal_date');
        });
    }

    /**
     * 仅为已归属有效正式获客批次（mode=sales 且未撤回）的存量企业回填首次正式入库日期；
     * 历史快照复核、盲测归档与旧库导入保持 NULL，不进入按日新增统计。
     *
     * @return void
     * @author zhouxufeng <zxf@netsun.com>
     * @date 2026/12/31
     */
    private function backfillExistingSalesCompanies(): void
    {
        $salesBatches = DB::table('lead_radar_batches')
            ->where('mode', 'sales')
            ->where('is_withdrawn', false)
            ->get(['source', 'batch_key', 'created_at', 'batch_created_at']);

        if ($salesBatches->isEmpty()) {
            return;
        }

        $salesDateBySourceAndKey = [];
        foreach ($salesBatches as $batch) {
            $timestamp = $batch->created_at ?? $batch->batch_created_at;
            if ($timestamp === null) {
                continue;
            }

            $salesDateBySourceAndKey[$batch->source][$batch->batch_key] = Carbon::parse(
                (string) $timestamp,
                'Asia/Shanghai'
            )->setTimezone('Asia/Shanghai')->toDateString();
        }

        if ($salesDateBySourceAndKey === []) {
            return;
        }

        DB::table('lead_radar_companies')
            ->whereNull('first_formal_date')
            ->orderBy('id')
            ->chunkById(200, function ($companies) use ($salesDateBySourceAndKey): void {
                foreach ($companies as $company) {
                    $sourceMap = $salesDateBySourceAndKey[$company->source] ?? [];
                    if ($sourceMap === []) {
                        continue;
                    }

                    $candidateKeys = [];
                    if (is_string($company->primary_batch_key) && $company->primary_batch_key !== '') {
                        $candidateKeys[] = $company->primary_batch_key;
                    }

                    $batchKeys = json_decode((string) ($company->batch_keys_json ?? '[]'), true);
                    if (is_array($batchKeys)) {
                        foreach ($batchKeys as $batchKey) {
                            if (is_string($batchKey) && $batchKey !== '') {
                                $candidateKeys[] = $batchKey;
                            }
                        }
                    }

                    $matchedDates = [];
                    foreach (array_unique($candidateKeys) as $batchKey) {
                        if (isset($sourceMap[$batchKey])) {
                            $matchedDates[] = $sourceMap[$batchKey];
                        }
                    }

                    if ($matchedDates === []) {
                        continue;
                    }

                    sort($matchedDates);
                    DB::table('lead_radar_companies')
                        ->where('id', $company->id)
                        ->update(['first_formal_date' => $matchedDates[0]]);
                }
            });
    }
};
