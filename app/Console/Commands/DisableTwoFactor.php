<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/** The way back in for someone who has lost both their phone and recovery codes. */
class DisableTwoFactor extends Command
{
    protected $signature = 'user:disable-2fa {email}';

    protected $description = 'Turn off two-factor authentication for one account';

    public function handle(DisableTwoFactorAuthentication $disable): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('No account has that email address.');

            return self::FAILURE;
        }

        $disable($user);
        activity('security')->performedOn($user)->event('two-factor.disabled')
            ->log('Two-factor authentication turned off from the command line');
        $this->info("Two-factor authentication is off for {$user->email}.");

        return self::SUCCESS;
    }
}
