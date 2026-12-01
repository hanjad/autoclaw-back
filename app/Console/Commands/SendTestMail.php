<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

// php artisan mail:test you@example.com
// Sends one email with whatever mailer is configured, to check your email setup.
class SendTestMail extends Command
{
    protected $signature = 'mail:test {to : The address to send the test email to}';

    protected $description = 'Send a test email to check the mail configuration';

    public function handle(): int
    {
        $to = (string) $this->argument('to');

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error('Give a valid email address.');
            return self::FAILURE;
        }

        try {
            Mail::raw(
                'This is a test email from Autoclaw, sent at ' . now()->toDateTimeString() . '.',
                fn ($message) => $message->to($to)->subject('Autoclaw email test')
            );
        } catch (\Throwable $e) {
            $this->error('Sending failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info('Sent with the "' . config('mail.default') . '" mailer from ' . config('mail.from.address') . ' to ' . $to . '.');

        if (config('mail.default') === 'log') {
            $this->warn('The mailer is "log": nothing was delivered, the message was only written to the log.');
        }

        return self::SUCCESS;
    }
}
