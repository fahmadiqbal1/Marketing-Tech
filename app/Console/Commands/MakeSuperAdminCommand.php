<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class MakeSuperAdminCommand extends Command
{
    protected $signature = 'user:make-admin {email : The email of the user to promote}';
    protected $description = 'Promote a user to platform superadmin (operator access to /admin)';

    public function handle(): int
    {
        $email = $this->argument('email');
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user found with email {$email}");
            return self::FAILURE;
        }

        $user->forceFill(['role' => 'superadmin'])->save();
        $this->info("{$email} is now a superadmin. They can access /admin.");

        return self::SUCCESS;
    }
}
