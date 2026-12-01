<?php

namespace App\Filament\Pages\Auth;

use App\Models\AccountLoginState;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Jeffgreco13\FilamentBreezy\Pages\TwoFactorPage;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Breezy's two-factor step. A wrong code never touches the password counter (Breezy limits codes itself, five a
 * minute); the counter is cleared only once the code is right, because the dashboard signs in before this step.
 */
class TwoFactorChallenge extends TwoFactorPage
{
    public function authenticate(): RedirectResponse|Redirector|null
    {
        $response = parent::authenticate();

        if ($response !== null && ($id = Filament::auth()->id())) {
            AccountLoginState::query()->where('user_id', $id)->delete();
        }

        return $response;
    }
}
