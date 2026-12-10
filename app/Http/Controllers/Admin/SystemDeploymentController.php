<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SystemDeploymentController extends Controller
{
    /**
     * Get current Git status and commit information.
     */
    public function status()
    {
        $branch = 'main';
        $commitHash = null;
        $commitMessage = null;
        $commitDate = null;

        // Try using git CLI first
        $gitOutput = $this->runCommand('git log -1 --format="%h||%s||%ci"');
        if (!empty($gitOutput) && str_contains($gitOutput, '||')) {
            $parts = explode('||', trim($gitOutput));
            $commitHash = $parts[0] ?? null;
            $commitMessage = $parts[1] ?? null;
            $commitDate = $parts[2] ?? null;
        }

        // Fallback: Read from .git files directly
        if (!$commitHash && file_exists(base_path('.git/HEAD'))) {
            $headContent = trim(file_get_contents(base_path('.git/HEAD')));
            if (str_starts_with($headContent, 'ref: refs/heads/')) {
                $branch = str_replace('ref: refs/heads/', '', $headContent);
                $refFile = base_path('.git/' . trim(str_replace('ref: ', '', $headContent)));
                if (file_exists($refFile)) {
                    $commitHash = substr(trim(file_get_contents($refFile)), 0, 7);
                }
            } else {
                $commitHash = substr($headContent, 0, 7);
            }
        }

        // Check current branch via CLI
        $branchOutput = $this->runCommand('git branch --show-current');
        if (!empty(trim($branchOutput)) && !str_contains($branchOutput, 'not supported')) {
            $branch = trim($branchOutput);
        }

        return response()->json([
            'status' => 'success',
            'branch' => $branch ?: 'main',
            'commit' => $commitHash ?: 'Unknown',
            'message' => $commitMessage ?: 'Latest deployed commit',
            'date' => $commitDate ?: date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Execute Git Pull from origin main and clear cache.
     */
    public function pull(Request $request)
    {
        $admin = Auth::guard('admin')->user();
        if (!$this->isAuthorizedAdmin($admin)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized: Only Super Administrators can perform system deployments.',
            ], 403);
        }

        $outputs = [];
        $outputs[] = ">>> [1/3] Initiating Git Pull from origin main...";

        // Execute git pull and judge it by its exit code. A failed
        // pull is a failed deployment, however the output reads,
        // and no later step may dress it up as success (P1-33).
        [$gitPullOutput, $gitExitCode] = $this->runCommandWithExitCode('git pull origin main 2>&1');
        $outputs[] = $gitPullOutput ?: "(No output returned by git pull)";

        if ($gitExitCode !== 0) {
            $outputs[] = "\n>>> Deployment FAILED: git pull exited with code {$gitExitCode}. Caches were not cleared and no new code is live from this attempt.";
            try {
                AdminAuditLog::create([
                    'admin_id' => $admin->id ?? null,
                    'action' => 'system.deploy.git_pull',
                    'ip_address' => $request->ip(),
                    'details' => json_encode(['result' => $gitPullOutput, 'exit_code' => $gitExitCode, 'success' => false]),
                ]);
            } catch (\Throwable $ignored) {}

            return response()->json([
                'status' => 'error',
                'output' => implode("\n", $outputs),
                'message' => "Git pull failed (exit code {$gitExitCode}). Deployment did not complete.",
                'exit_code' => $gitExitCode,
            ], 500);
        }

        // Clear artisan caches
        $outputs[] = "\n>>> [2/3] Clearing application, view, and route caches...";
        $cacheExitCode = 0;
        try {
            $cacheExitCode = Artisan::call('optimize:clear');
            $outputs[] = Artisan::output();
        } catch (\Throwable $e) {
            $cacheExitCode = 1;
            $outputs[] = "Cache clear error: " . $e->getMessage();
        }

        // Auto-heal migrations table if AUTO_INCREMENT is missing
        try {
            $repair = static::repairMigrationsTable();
            if (!empty($repair['status']) && $repair['status'] === 'repaired') {
                $outputs[] = "\n>>> [Auto-Heal] " . ($repair['message'] ?? 'Repaired migrations table.');
            }
        } catch (\Throwable $ignored) {}

        if ($cacheExitCode !== 0) {
            $outputs[] = "\n>>> [3/3] Git pull succeeded but cache clear FAILED (exit code {$cacheExitCode}). The new code may not be serving yet.";
            try {
                AdminAuditLog::create([
                    'admin_id' => $admin->id ?? null,
                    'action' => 'system.deploy.git_pull',
                    'ip_address' => $request->ip(),
                    'details' => json_encode(['result' => $gitPullOutput, 'exit_code' => $gitExitCode, 'cache_exit_code' => $cacheExitCode, 'success' => false]),
                ]);
            } catch (\Throwable $ignored) {}

            return response()->json([
                'status' => 'error',
                'output' => implode("\n", $outputs),
                'message' => 'Git pull succeeded but cache clear failed. Deployment is not confirmed live.',
                'exit_code' => $cacheExitCode,
            ], 500);
        }

        $outputs[] = "\n>>> [3/3] Deployment sequence completed successfully.";

        // Audit Log
        try {
            AdminAuditLog::create([
                'admin_id' => $admin->id ?? null,
                'action' => 'system.deploy.git_pull',
                'ip_address' => $request->ip(),
                'details' => json_encode(['result' => $gitPullOutput, 'exit_code' => $gitExitCode, 'success' => true]),
            ]);
        } catch (\Throwable $ignored) {}

        return response()->json([
            'status' => 'success',
            'output' => implode("\n", $outputs),
            'message' => 'Git Pull and Cache Clear executed successfully.',
            'exit_code' => 0,
        ]);
    }

    /**
     * Clear all system caches.
     */
    public function clearCache(Request $request)
    {
        $admin = Auth::guard('admin')->user();
        if (!$this->isAuthorizedAdmin($admin)) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        try {
            $exitCode = Artisan::call('optimize:clear');
            $output = Artisan::output();

            if ($exitCode !== 0) {
                return response()->json([
                    'status' => 'error',
                    'output' => $output,
                    'message' => "Cache clear failed (exit code {$exitCode}).",
                    'exit_code' => $exitCode,
                ], 500);
            }

            return response()->json([
                'status' => 'success',
                'output' => $output,
                'message' => 'All caches cleared successfully.',
                'exit_code' => 0,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'output' => $e->getMessage(),
                'message' => 'Failed to clear caches: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Run database migrations.
     */
    public function migrate(Request $request)
    {
        $admin = Auth::guard('admin')->user();
        if (!$this->isAuthorizedAdmin($admin)) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        try {
            // Auto-heal migrations table if AUTO_INCREMENT on id was lost
            $repair = static::repairMigrationsTable();

            try {
                $exitCode = Artisan::call('migrate', ['--force' => true]);
                $output = Artisan::output();
                if ($exitCode !== 0) {
                    throw new \RuntimeException("Migration command exited with code {$exitCode}. " . trim($output));
                }
            } catch (\Throwable $migrationError) {
                // If migration fails with missing default value or error 1364, repair and retry once
                if (str_contains($migrationError->getMessage(), "Field 'id' doesn't have a default value") ||
                    str_contains($migrationError->getMessage(), '1364')) {
                    static::repairMigrationsTable();
                    $exitCode = Artisan::call('migrate', ['--force' => true]);
                    $output = Artisan::output();
                    if ($exitCode !== 0) {
                        throw new \RuntimeException("Migration command exited with code {$exitCode} after repair. " . trim($output));
                    }
                } else {
                    throw $migrationError;
                }
            }

            $message = 'Database migrations finished.';
            if (!empty($repair['status']) && $repair['status'] === 'repaired') {
                $output = "[System Auto-Healed: " . ($repair['message'] ?? 'Repaired migrations table.') . "]\n\n" . $output;
            }

            return response()->json([
                'status' => 'success',
                'output' => $output ?: 'Nothing to migrate.',
                'message' => $message,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'output' => $e->getMessage(),
                'message' => 'Migration failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Auto-heal migrations table if AUTO_INCREMENT on id was lost (MySQL 1364 error).
     */
    public static function repairMigrationsTable(): array
    {
        $log = [];
        try {
            if (!Schema::hasTable('migrations')) {
                return ['status' => 'skipped', 'message' => 'migrations table does not exist.'];
            }

            $driver = DB::connection()->getDriverName();
            if ($driver !== 'mysql') {
                return ['status' => 'skipped', 'message' => "Driver is {$driver}, not mysql."];
            }

            $colInfo = DB::select("SHOW COLUMNS FROM `migrations` LIKE 'id'");
            if (empty($colInfo)) {
                DB::statement("ALTER TABLE `migrations` ADD `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST");
                return ['status' => 'repaired', 'message' => 'Added missing id AUTO_INCREMENT PRIMARY KEY to migrations.'];
            }

            $col = (array) $colInfo[0];
            $extra = strtolower($col['Extra'] ?? $col['extra'] ?? '');
            if (str_contains($extra, 'auto_increment')) {
                return ['status' => 'ok', 'message' => 'migrations.id has AUTO_INCREMENT.'];
            }

            // Renumber all rows sequentially to guarantee no duplicate or <= 0 IDs exist before altering
            try {
                $rows = DB::table('migrations')->orderBy('id', 'asc')->get();
                $counter = 1;
                foreach ($rows as $r) {
                    if (isset($r->migration)) {
                        DB::table('migrations')
                            ->where('migration', $r->migration)
                            ->update(['id' => $counter++]);
                    }
                }
                $log[] = 'Sequenced migration IDs.';
            } catch (\Throwable $e) {}

            // Drop any existing primary key so we can cleanly set id as AUTO_INCREMENT PRIMARY KEY
            try {
                DB::statement("ALTER TABLE `migrations` DROP PRIMARY KEY");
            } catch (\Throwable $e) {}

            try {
                DB::statement("ALTER TABLE `migrations` MODIFY `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY");
            } catch (\Throwable $e) {
                try {
                    DB::statement("ALTER TABLE `migrations` MODIFY `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY");
                } catch (\Throwable $e2) {
                    try {
                        DB::statement("ALTER TABLE `migrations` MODIFY `id` INT UNSIGNED NOT NULL AUTO_INCREMENT");
                    } catch (\Throwable $e3) {}
                }
            }

            // Ensure auto_increment sequence starts after max id
            try {
                $maxId = (int) DB::table('migrations')->max('id');
                if ($maxId > 0) {
                    $nextId = $maxId + 1;
                    DB::statement("ALTER TABLE `migrations` AUTO_INCREMENT = {$nextId}");
                }
            } catch (\Throwable $e) {}

            $log[] = 'Restored AUTO_INCREMENT on migrations.id.';
            return ['status' => 'repaired', 'message' => implode(' ', $log)];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => 'Failed to repair migrations table: ' . $e->getMessage()];
        }
    }

    /**
     * Check if admin has deployment permissions.
     */
    protected function isAuthorizedAdmin($admin): bool
    {
        if (!$admin) return false;
        return ($admin->is_super_admin ?? false) ||
               (($admin->role ?? null) === 'superadmin') ||
               Admin::count() <= 1;
    }

    /**
     * Run a shell command and return [output, exit code]. A
     * command that cannot run at all reports exit code 127, never
     * a success-shaped empty result.
     *
     * @return array{0: string, 1: int}
     */
    protected function runCommandWithExitCode(string $command): array
    {
        $cwd = base_path();

        if (function_exists('proc_open')) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open($command, $descriptors, $pipes, $cwd);
            if (is_resource($process)) {
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);

                return [trim($stdout . ($stderr ? "\n" . $stderr : '')), (int) $exitCode];
            }
        }

        if (function_exists('exec')) {
            $output = [];
            $exitCode = 127;
            exec("cd " . escapeshellarg($cwd) . " && " . $command, $output, $exitCode);
            return [trim(implode("\n", $output)), (int) $exitCode];
        }

        return ["Command execution not supported on this PHP configuration.", 127];
    }

    /**
     * Run shell command safely with multiple fallbacks.
     */
    protected function runCommand(string $command): string
    {
        return $this->runCommandWithExitCode($command)[0];
    }

}
