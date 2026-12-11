<?php

namespace App\Console\Commands;

use App\Models\LearningAlert;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class ProvisionAdminCommand extends Command
{
    protected $signature = 'trading:provision-admin
        {email : Email address of the authorized owner account}
        {--name= : Full name if creating a new account via --create}
        {--create : Create user interactively if email does not yet exist}
        {--revoke : Revoke admin permission instead of granting}';

    protected $description = 'Securely grant or revoke administrator privileges for an explicitly authorized owner account without hardcoded credentials.';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email address format.');

            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            if ($revoke || ! $this->option('create')) {
                $this->error(sprintf('User "%s" not found. Pass --create to provision a new owner admin interactively.', $email));

                return self::FAILURE;
            }

            $name = trim((string) ($this->option('name') ?: 'Platform Owner'));
            $password = (string) $this->secret('Enter strong owner password (min 12 chars)');
            $confirm = (string) $this->secret('Confirm owner password');

            if (strlen($password) < 12 || $password !== $confirm) {
                $this->error('Password must be at least 12 characters and match confirmation.');

                return self::FAILURE;
            }

            $user = new User([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
            ]);
            $user->forceFill(['is_admin' => true])->save();

            Log::info('Owner admin account provisioned explicitly via CLI.', ['email' => $email, 'user_id' => $user->id]);
            $this->info(sprintf('Created and granted admin privileges to %s (User #%d).', $email, $user->id));

            return self::SUCCESS;
        }

        $targetState = ! $revoke;
        $user->forceFill(['is_admin' => $targetState])->save();

        LearningAlert::query()->create([
            'user_id' => $user->id,
            'alert_type' => 'ADMIN_SECURITY_AUDIT',
            'severity' => 'INFO',
            'title' => $targetState ? 'Administrator Role Granted' : 'Administrator Role Revoked',
            'message' => sprintf('Account %s admin status set to %s via explicit CLI command.', $email, $targetState ? 'ENABLED' : 'DISABLED'),
        ]);

        Log::info('Admin permission updated via CLI.', ['email' => $email, 'is_admin' => $targetState]);
        $this->info(sprintf('Updated %s (#%d): is_admin=%s.', $email, $user->id, $targetState ? 'true' : 'false'));

        return self::SUCCESS;
    }
}
