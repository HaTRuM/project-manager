<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Portal;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\ClientInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PortalInvitationController
{
    use PasswordValidationRules;

    public function show(string $token): Response
    {
        $inv = $this->pending($token);

        return Inertia::render('portal/AcceptInvitation', [
            'token' => $token,
            'email' => $inv->email,
            'client_name' => $this->client($inv)->displayName(),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $inv = $this->pending($token);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => $this->passwordRules(),
        ], [], ['name' => 'nombre']);

        if (User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($inv->email)])->exists()) {
            throw ValidationException::withMessages([
                'email' => 'Ya existe una cuenta con este email. Pide una invitación con otra dirección.',
            ]);
        }

        $user = DB::transaction(function () use ($inv, $data): User {
            // Re-check under lock so the same token cannot be used twice.
            $locked = ClientInvitation::query()->lockForUpdate()->find($inv->id);
            if ($locked === null || $locked->accepted_at !== null) {
                throw new NotFoundHttpException;
            }

            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $inv->email,
                'password' => $data['password'],
            ]);
            $user->forceFill(['client_id' => $inv->client_id, 'email_verified_at' => now()])->save();
            $locked->update(['accepted_at' => now()]);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/portal');
    }

    private function pending(string $token): ClientInvitation
    {
        $inv = ClientInvitation::findPendingByToken($token);
        if ($inv === null || $this->client($inv)->archived_at !== null) {
            throw new NotFoundHttpException;
        }

        return $inv;
    }

    private function client(ClientInvitation $inv): Client
    {
        return Client::query()->withoutGlobalScopes()->findOrFail($inv->client_id);
    }
}
