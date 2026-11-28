<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Services\CaptchaService;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Facades\Filament;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Pages\Auth\Login as BaseLogin;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class Login extends BaseLogin
{
    public ?string $captchaId = null;
    public ?string $captchaImage = null;

    public function mount(): void
    {
        parent::mount();

        if ($this->captchaEnabled()) {
            $this->refreshCaptcha();
        }
    }

    public function refreshCaptcha(): void
    {
        $challenge = app(CaptchaService::class)->generate();
        $this->captchaId = $challenge['id'];
        $this->captchaImage = $challenge['image'];
    }

    protected function captchaEnabled(): bool
    {
        return app(CaptchaService::class)->appliesTo('login');
    }

    protected function getForms(): array
    {
        $schema = [
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getRememberFormComponent(),
        ];

        if ($this->captchaEnabled()) {
            $schema[] = Placeholder::make('captcha_image')
                ->label('Security check')
                ->content(fn () => new HtmlString(
                    '<img src="' . e($this->captchaImage) . '" alt="Captcha" style="border-radius:0.5rem;border:1px solid #e5e7eb;">'
                ));
            $schema[] = TextInput::make('captcha_answer')
                ->label('Enter the code above')
                ->autocomplete('off')
                ->required();
            $schema[] = Actions::make([
                FormAction::make('refresh_captcha')
                    ->label('Get a new code')
                    ->link()
                    ->action('refreshCaptcha'),
            ]);
        }

        return [
            'form' => $this->form(
                $this->makeForm()
                    ->schema($schema)
                    ->statePath('data'),
            ),
        ];
    }

    public function authenticate(): ?LoginResponse
    {
        if ($this->captchaEnabled()) {
            $data = $this->form->getState();

            if (! app(CaptchaService::class)->verify($this->captchaId, $data['captcha_answer'] ?? null)) {
                $this->refreshCaptcha();

                throw ValidationException::withMessages([
                    'data.captcha_answer' => 'The captcha answer is incorrect. Please try again.',
                ]);
            }
        }

        if ($user = $this->twoFactorUser()) {
            return $this->handToTwoFactorChallenge($user);
        }

        return parent::authenticate();
    }

    /** The account being signed in to, if it is protected by a second factor. */
    protected function twoFactorUser(): ?User
    {
        $user = User::where('email', $this->form->getState()['email'] ?? null)->first();

        return $user?->hasEnabledTwoFactorAuthentication() ? $user : null;
    }

    /**
     * Filament 3 has no second factor of its own. Check the password here
     * without signing in, then let Fortify's challenge finish the job.
     */
    protected function handToTwoFactorChallenge(User $user): ?LoginResponse
    {
        // Limited before the password is looked at, as the parent does, so a
        // blocked caller learns nothing about whether a guess was right.
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $data = $this->form->getState();
        $provider = Filament::auth()->getProvider();

        if (! $provider->validateCredentials($user, ['password' => $data['password']])
            || ! $user->canAccessPanel(Filament::getCurrentPanel())) {
            $this->throwFailureValidationException();
        }

        session()->put([
            'login.id' => $user->getKey(),
            'login.remember' => (bool) ($data['remember'] ?? false),
            // By name: Filament::getUrl() gives the login page to a guest.
            'url.intended' => route('filament.' . Filament::getCurrentPanel()->getId() . '.pages.dashboard'),
        ]);

        $this->redirect(route('two-factor.login'));

        return null;
    }
}
