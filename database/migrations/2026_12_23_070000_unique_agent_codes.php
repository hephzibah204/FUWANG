<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Unique agent codes (owner ruling 2026-12-23): backfill EVERY
 * registered agent without a code, preserve roster codes, then lock
 * uniqueness with an index. After this migration zero nulls remain.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('enrollment_agents') || !Schema::hasColumn('enrollment_agents', 'company_agent_code')) {
            return;
        }

        // Normalise blanks so they backfill like nulls.
        DB::table('enrollment_agents')
            ->whereNotNull('company_agent_code')
            ->whereRaw("TRIM(company_agent_code) = ''")
            ->update(['company_agent_code' => null]);

        // Duplicate codes (if any legacy rows share one): first row
        // keeps the roster code, later rows are reissued below so the
        // unique index can land without losing the original holder.
        $duplicates = DB::table('enrollment_agents')
            ->select('company_agent_code')
            ->whereNotNull('company_agent_code')
            ->groupBy('company_agent_code')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('company_agent_code');

        foreach ($duplicates as $code) {
            $ids = DB::table('enrollment_agents')
                ->where('company_agent_code', $code)
                ->orderBy('id')
                ->pluck('id');
            DB::table('enrollment_agents')
                ->whereIn('id', $ids->slice(1)->all())
                ->update(['company_agent_code' => null]);
        }

        // Backfill all nulls with AG-{id}, avoiding any roster code
        // that already happens to match that pattern.
        $taken = DB::table('enrollment_agents')
            ->whereNotNull('company_agent_code')
            ->pluck('company_agent_code')
            ->flip();

        DB::table('enrollment_agents')
            ->whereNull('company_agent_code')
            ->orderBy('id')
            ->select('id')
            ->chunkById(200, function ($rows) use ($taken) {
                foreach ($rows as $row) {
                    $base = 'AG-' . str_pad((string) $row->id, 5, '0', STR_PAD_LEFT);
                    $code = $base;
                    $suffix = 2;
                    while ($taken->has($code)) {
                        $code = $base . '-' . $suffix++;
                    }
                    $taken->put($code, true);
                    DB::table('enrollment_agents')->where('id', $row->id)
                        ->update(['company_agent_code' => $code]);
                }
            });

        if (!$this->indexExists('enrollment_agents_company_agent_code_unique')) {
            Schema::table('enrollment_agents', function (Blueprint $table) {
                $table->unique('company_agent_code');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('enrollment_agents') && $this->indexExists('enrollment_agents_company_agent_code_unique')) {
            Schema::table('enrollment_agents', function (Blueprint $table) {
                $table->dropUnique(['company_agent_code']);
            });
        }
    }

    private function indexExists(string $name): bool
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            return DB::selectOne(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND name = ?",
                [$name]
            ) !== null;
        }
        if ($driver === 'mysql') {
            return DB::selectOne(
                'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
                ['enrollment_agents', $name]
            ) !== null;
        }

        return false;
    }
};
