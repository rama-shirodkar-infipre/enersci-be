<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

class CreateFirstAdminCommand extends Command
{
    protected $signature = 'enersci:create-first-admin';

    protected $description = 'Create the first ENERSCI Admin account';

    public function handle(): int
    {
        if (! DB::table('roles')->where('id', 2)->where('is_active', true)->exists()) {
            $this->error('Admin role ID 2 is missing or inactive. Check the roles table first.');

            return self::FAILURE;
        }

        if (DB::table('role_assignments')->where('role_id', 2)->exists()) {
            $this->error('An Admin role assignment already exists. This command only creates the first Admin.');

            return self::FAILURE;
        }

        if (! $this->confirm('Create the first Admin account with full application administration access?', false)) {
            $this->comment('No account was created.');

            return self::SUCCESS;
        }

        $name = trim((string) $this->ask('Admin full name'));
        $email = Str::lower(trim((string) $this->ask('Admin email')));
        $password = (string) $this->secret('Admin password (at least 12 characters)');
        $passwordConfirmation = (string) $this->secret('Confirm admin password');

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password],
            [
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', 'string', 'min:12'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        if ($password !== $passwordConfirmation) {
            $this->error('The passwords do not match. No account was created.');

            return self::FAILURE;
        }

        try {
            $user = DB::transaction(function () use ($name, $email, $password): User {
                // Lock the role row so two command runs cannot create the first Admin at once.
                DB::table('roles')->where('id', 2)->lockForUpdate()->first();

                if (DB::table('role_assignments')->where('role_id', 2)->exists()) {
                    throw new RuntimeException('An Admin role assignment already exists.');
                }

                $user = User::create([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                    'status' => 'active',
                ]);

                DB::table('role_assignments')->insert([
                    'user_id' => $user->id,
                    'role_id' => 2,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('audit_events')->insert([
                    'actor_id' => null,
                    'action' => 'admin.first_account_created',
                    'resource_type' => 'user',
                    'resource_id' => (string) $user->id,
                    'purpose' => 'Interactive one-time Artisan bootstrap',
                    'created_at' => now(),
                ]);

                return $user;
            });
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("First Admin account created: {$user->email} (user ID {$user->id}).");
        $this->line('Sign in through POST /api/v1/login to receive an API token.');

        return self::SUCCESS;
    }
}
