<?php

namespace App\Providers;

use App\Models\Conversation;
use App\Policies\ConversationPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        Conversation::class => ConversationPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();

        // The reset email links to the frontend page (BE-1.8), which posts to /api/reset-password.
        ResetPassword::createUrlUsing(fn (object $notifiable, string $token) => self::resetUrl($notifiable, $token));

        // The reset email's subject and wording (look: resources/views/vendor/mail).
        ResetPassword::toMailUsing(function (object $notifiable, string $token) {
            $minutes = config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return (new MailMessage)
                ->subject('Reset your AgriConnect password')
                ->greeting('Hello '.$notifiable->name.',')
                ->line('We received a request to reset the password for your AgriConnect account.')
                ->action('Set a new password', self::resetUrl($notifiable, $token))
                ->line("This link expires in {$minutes} minutes and can be used once.")
                ->line("If you didn't ask for this, you can ignore this email. Your password won't change.")
                ->salutation('— The AgriConnect team');
        });
    }

    /** `${FRONTEND_URL}/reset-password?token=…&email=…` */
    private static function resetUrl(object $notifiable, string $token): string
    {
        return rtrim(config('app.frontend_url'), '/').'/reset-password?'.http_build_query([
            'token' => $token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);
    }
}
