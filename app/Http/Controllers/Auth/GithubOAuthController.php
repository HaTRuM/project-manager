<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * GitHub OAuth — sign in OR connect a GitHub account to an existing user.
 *
 * Flow
 * - GET /gh/redirect?intent=login    — kick off auth for sign-in
 * - GET /gh/redirect?intent=connect  — kick off auth for linking (auth required)
 * - GET /gh/callback                 — single callback that branches on session intent
 * - DELETE /gh/disconnect            — unlink GitHub from current user
 */
final class GithubOAuthController
{
    public function redirect(Request $request): Response
    {
        if (config('services.github.client_id') === null
            || config('services.github.client_id') === '') {
            return redirect('/login')->withErrors([
                'github' => 'El inicio de sesión con GitHub no está configurado. Define GITHUB_CLIENT_ID y GITHUB_CLIENT_SECRET en .env.',
            ]);
        }

        $intent = $request->query('intent') === 'connect' ? 'connect' : 'login';
        if ($intent === 'connect' && Auth::guest()) {
            return redirect('/login');
        }
        $request->session()->put('gh_intent', $intent);

        return Socialite::driver('github')
            ->scopes(['read:user', 'user:email', 'read:org'])
            ->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $intent = $request->session()->pull('gh_intent', 'login');

        // GitHub returns errors as query params before we hit Socialite.
        if ($request->query('error')) {
            $msg = (string) ($request->query('error_description')
                ?: $request->query('error'));

            return $this->redirectAfterFailure($intent, $msg);
        }

        try {
            $ghUser = Socialite::driver('github')->user();
        } catch (Throwable $e) {
            Log::warning('GitHub OAuth callback failed', [
                'intent' => $intent,
                'error' => $e->getMessage(),
            ]);

            return $this->redirectAfterFailure(
                $intent,
                'No se ha podido iniciar sesión con GitHub. Comprueba GITHUB_CLIENT_ID, GITHUB_CLIENT_SECRET y que la URL de retorno registrada coincida con tu APP_URL.',
            );
        }

        $githubId = (string) $ghUser->getId();
        $name = $ghUser->getName() ?? $ghUser->getNickname() ?? 'GitHub user';
        $avatar = $ghUser->getAvatar();
        $login = $ghUser->getNickname();

        if ($intent === 'connect') {
            $user = $request->user();
            if ($user === null) {
                return redirect('/login');
            }

            $existing = User::query()
                ->where('github_id', $githubId)
                ->where('id', '!=', $user->getKey())
                ->first();
            if ($existing !== null) {
                return redirect('/settings/profile')->withErrors([
                    'github' => 'Esta cuenta de GitHub ya está vinculada a otro usuario.',
                ]);
            }

            $user->forceFill([
                'github_id' => $githubId,
                'github_login' => $login,
                'github_avatar_url' => $avatar,
            ])->save();

            return redirect('/settings/profile')->with('status', 'github-linked');
        }

        // Sign-in only — never auto-create accounts, and never adopt an
        // account by matching emails: the user links GitHub explicitly from
        // their profile while signed in (intent=connect above).
        $user = User::query()->where('github_id', $githubId)->first();

        if ($user === null) {
            return redirect('/login')->withErrors([
                'github' => "No hay ninguna cuenta vinculada al usuario de GitHub @{$login}. Entra con tu email y contraseña y vincula GitHub desde tu perfil.",
            ]);
        }

        // Revoked accounts (client contacts, disabled_at) cannot sign in,
        // same as the password login. Checked before the 2FA hand-off: the
        // challenge logs in from login.id without asking again.
        if ($user->disabled_at !== null || $user->isAgent()) {
            return redirect('/login')->withErrors([
                'github' => 'Esta cuenta está desactivada.',
            ]);
        }

        // Honour two-factor authentication exactly like the password login:
        // hand over to Fortify's challenge instead of logging in directly.
        if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            $request->session()->put([
                'login.id' => $user->getKey(),
                'login.remember' => false,
            ]);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended('/issues');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user === null) {
            return redirect('/login');
        }

        $user->forceFill([
            'github_id' => null,
            'github_login' => null,
            'github_avatar_url' => null,
        ])->save();

        return redirect('/settings/profile')->with('status', 'github-unlinked');
    }

    private function redirectAfterFailure(string $intent, string $message): RedirectResponse
    {
        $target = $intent === 'connect' ? '/settings/profile' : '/login';

        return redirect($target)->withErrors(['github' => $message]);
    }
}
