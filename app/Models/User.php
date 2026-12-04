<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Modules\Agents\Models\AgentProfile;
use App\Modules\Clients\Models\Client;
use App\ValueObjects\TelegramUsername;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\HasApiTokens;

#[Fillable(['name', 'email', 'telegram_username', 'password', 'github_id', 'github_login', 'github_avatar_url'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'disabled_at' => 'datetime',
            'is_agent' => 'boolean',
            'last_seen_at' => 'datetime',
            'telegram_username' => TelegramUsername::class,
        ];
    }

    /**
     * Client contact accounts are confined to the portal. `client_id` is
     * deliberately not mass-assignable: only the client-invitation flow
     * (or user:create) sets it.
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function isClient(): bool
    {
        return $this->client_id !== null;
    }

    /**
     * AI agents (Claude Code, Grok…) are workspace members that work only
     * through their own MCP token and never sign in to the web. Like
     * client_id, is_agent is not mass-assignable: only AgentProvisioner sets it.
     */
    public function isAgent(): bool
    {
        return (bool) $this->is_agent;
    }

    public function agentProfile(): HasOne
    {
        return $this->hasOne(AgentProfile::class);
    }
}
