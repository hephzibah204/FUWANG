<?php

namespace Tests\Feature;

use Tests\TestCase;

class ConfigLoadSafetyTest extends TestCase
{
    public function test_backup_config_does_not_require_zip_extension_at_load(): void
    {
        $source = file_get_contents(config_path('backup.php'));

        // The constant must stay behind a class_exists guard: cron PHP
        // without ext-zip fatals on every config load otherwise.
        $this->assertStringContainsString("class_exists('ZipArchive') ? ZipArchive::CM_DEFAULT : -1", $source);
        $this->assertSame(-1, config('backup.backup.destination.compression_method'));
    }

    public function test_backup_disks_default_to_local_and_are_env_driven(): void
    {
        // Production S3 credentials are unverified, so the scheduled
        // backup must land on the local disk unless BACKUP_DISKS says
        // otherwise. Monitor follows the same disks by default.
        $this->assertSame(['local'], config('backup.backup.destination.disks'));
        $this->assertSame(['local'], config('backup.monitor_backups.0.disks'));
    }

    public function test_empty_log_env_values_do_not_resolve_to_empty_channel(): void
    {
        $previous = [$_ENV['LOG_CHANNEL'] ?? null, $_ENV['LOG_STACK'] ?? null, $_ENV['LOG_DEPRECATIONS_CHANNEL'] ?? null];
        $_ENV['LOG_CHANNEL'] = '';
        $_ENV['LOG_STACK'] = '';
        $_ENV['LOG_DEPRECATIONS_CHANNEL'] = '';

        try {
            $logging = require config_path('logging.php');
        } finally {
            [$_ENV['LOG_CHANNEL'], $_ENV['LOG_STACK'], $_ENV['LOG_DEPRECATIONS_CHANNEL']] = $previous;
        }

        $this->assertSame('stack', $logging['default']);
        $this->assertSame('null', $logging['deprecations']['channel']);
        $this->assertSame(['daily'], $logging['channels']['stack']['channels']);
    }
}
