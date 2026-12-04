<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Support\Auth\RevokeUserAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;

/**
 * AIMS is self-hosted and has no "forgot password" e-mail: whoever runs the
 * server sets a new password here. Interactive so the password never lands
 * in shell history. Every session and token of the user is revoked, the same
 * as when they change it themselves.
 */
class SetUserPasswordCommand extends Command
{
    use PasswordValidationRules;

    protected $signature = 'user:password {email : Email de la cuenta}';

    protected $description = 'Set a new password for a user and sign them out everywhere';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->components->error('user:password is interactive by design; run it from a terminal.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', (string) $this->argument('email'))->first();
        if ($user === null) {
            $this->components->error('No hay ninguna cuenta con ese email.');

            return self::FAILURE;
        }

        $rules = array_values(array_filter($this->passwordRules(), fn (mixed $r): bool => $r !== 'confirmed'));

        $plain = (string) password(
            label: 'Nueva contraseña',
            required: true,
            validate: function (string $value) use ($rules): ?string {
                $v = Validator::make(['password' => $value], ['password' => $rules]);

                return $v->fails() ? $v->errors()->first('password') : null;
            },
        );
        password(
            label: 'Confirma la contraseña',
            required: true,
            validate: fn (string $value): ?string => $value === $plain ? null : 'Las contraseñas no coinciden.',
        );

        if (! confirm("¿Cambiar la contraseña de {$user->name} y cerrar todas sus sesiones y tokens?", default: false)) {
            $this->components->warn('No se ha cambiado nada.');

            return self::FAILURE;
        }

        // Raw on purpose: User casts 'password' => 'hashed'.
        $user->forceFill(['password' => $plain])->save();
        RevokeUserAccess::for($user);

        $this->components->info("Contraseña cambiada. {$user->name} tendrá que volver a entrar y generar tokens nuevos para sus asistentes.");

        return self::SUCCESS;
    }
}
