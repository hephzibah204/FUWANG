<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\CustomApi;

class UpdateVuvaaCredentials extends Command
{
    protected $signature = 'update:vuvaa-credentials'
        . ' {--username= : New provider username}'
        . ' {--password= : New provider password}';

    protected $description = 'Update the provider credentials (username and password) in the custom_apis table. Both options are required; there are no defaults.';

    public function handle(): int
    {
        $username = trim((string) $this->option('username'));
        $password = (string) $this->option('password');

        if ($username === '' || $password === '') {
            $this->error('Both --username and --password are required. No defaults are baked in.');
            return 1;
        }

        $providers = CustomApi::where('provider_identifier', 'vuvaa')->get();
        if ($providers->isEmpty()) {
            $this->error('No provider row found in custom_apis.');
            return 1;
        }

        foreach ($providers as $provider) {
            $config = $provider->config ?? [];
            $config['username'] = $username;
            $config['password'] = $password;
            $provider->config = $config;
            $provider->save();
        }

        $this->info('Provider credentials updated.');
        return 0;
    }
}
