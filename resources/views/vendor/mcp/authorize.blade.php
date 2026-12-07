{{--
    OAuth consent screen for MCP clients (overrides laravel/mcp's mcp::authorize).
    Dynamic registration lets any client pick its own name, so the screen
    puts the redirect host first: that is where the authorisation code goes.
--}}
@php
    $redirectUri = (string) ($request->query('redirect_uri') ?: (($client->redirect_uris ?? [])[0] ?? ''));
    $parts = parse_url($redirectUri) ?: [];
    $scheme = $parts['scheme'] ?? '';
    $redirectHost = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $isLoopback = in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true);
    $isAppScheme = $scheme !== '' && ! in_array($scheme, ['http', 'https'], true);
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') == 'dark']) style="{{ \App\Core\Theme\Theme::style() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <script @if($nonce) nonce="{{ $nonce }}" @endif>
        (function () {
            const appearance = '{{ $appearance ?? "system" }}';

            if (appearance === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                document.documentElement.classList.add('dark');
            }
        })();
    </script>

    <style>
        html {
            background-color: var(--t-paper-light);
        }

        html.dark {
            background-color: var(--t-paper-dark);
        }
    </style>

    <title>Autorizar acceso · {{ config('app.name', 'AIMS') }}</title>

    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">

    @fonts

    @vite(['resources/css/app.css'])
</head>
<body class="font-sans antialiased bg-background text-foreground">
<div class="flex min-h-screen items-center justify-center p-4">
    <div class="w-full max-w-md">
        <div class="rounded-lg border bg-card text-card-foreground shadow-sm">
            <div class="space-y-2 p-6 text-center">
                <h1 class="text-xl font-semibold tracking-tight">
                    ¿Dar acceso a tu cuenta de {{ config('app.name', 'AIMS') }}?
                </h1>
                <p class="text-sm text-muted-foreground">
                    Una aplicación que se presenta como <strong class="text-foreground">{{ $client->name }}</strong>
                    pide permiso para usar {{ config('app.name', 'AIMS') }} en tu nombre.
                </p>
            </div>

            <div class="space-y-4 p-6 pt-0">
                <div class="rounded-lg border-2 border-primary/40 bg-muted/50 p-4">
                    <p class="text-xs font-medium uppercase tracking-wide text-muted-foreground">El acceso se enviará a</p>
                    <p class="mt-1 break-all font-mono text-2xl font-semibold" data-testid="redirect-host">
                        {{ $isAppScheme ? $scheme . '://' . $redirectHost : $redirectHost }}
                    </p>
                    @if($isLoopback)
                        <p class="mt-1 text-sm text-muted-foreground">Una aplicación de este ordenador (Claude Code, Claude Desktop…).</p>
                    @elseif($isAppScheme)
                        <p class="mt-1 text-sm text-muted-foreground">Una aplicación instalada en este dispositivo.</p>
                    @endif
                    <p class="mt-2 break-all text-xs text-muted-foreground">{{ $redirectUri }}</p>
                </div>

                <p class="text-sm text-muted-foreground">
                    Si no has empezado tú esta conexión o no reconoces el destino, cancela.
                </p>

                <div class="rounded-lg border p-4">
                    <p class="text-sm text-muted-foreground">Sesión iniciada como</p>
                    <p class="font-medium">{{ $user->email }}</p>
                </div>

                <p class="text-sm text-muted-foreground">
                    Podrá leer y modificar, a través de MCP, todo lo que tú puedes ver y editar en {{ config('app.name', 'AIMS') }}.
                    Puedes retirarlo cuando quieras en «Conectar asistentes (MCP)».
                </p>
            </div>

            <div class="flex items-center gap-3 p-6 pt-0">
                <form method="POST" action="{{ route('passport.authorizations.deny') }}" class="flex-1" id="denyForm">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="state" value="">
                    <input type="hidden" name="client_id" value="{{ $client->id }}">
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <button type="submit" class="inline-flex h-10 w-full items-center justify-center rounded-md border border-input bg-background px-4 py-2 text-sm font-medium transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50">
                        Cancelar
                    </button>
                </form>

                <form method="POST" action="{{ route('passport.authorizations.approve') }}" class="flex-1" id="authorizeForm">
                    @csrf
                    <input type="hidden" name="state" value="">
                    <input type="hidden" name="client_id" value="{{ $client->id }}">
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <button type="submit" id="authorizeButton" class="inline-flex h-10 w-full items-center justify-center rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground transition-colors hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50">
                        <span id="authorizeText">Autorizar</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script @if($nonce) nonce="{{ $nonce }}" @endif>
    document.addEventListener('DOMContentLoaded', function () {
        // Like the stock laravel/mcp screen: once the browser has been sent
        // back to the client, close the window.
        function closeAfterRedirect() {
            setTimeout(function () {
                const check = setInterval(function () {
                    if (!window.location.href.includes('/oauth/authorize') ||
                        window.location.search.includes('code=') ||
                        window.location.search.includes('error=')) {
                        clearInterval(check);
                        window.close();
                    }
                }, 100);

                setTimeout(function () {
                    clearInterval(check);
                    window.close();
                }, 5000);
            }, 200);
        }

        document.getElementById('authorizeForm').addEventListener('submit', function () {
            document.getElementById('authorizeButton').disabled = true;
            document.getElementById('authorizeText').textContent = 'Autorizando…';
            closeAfterRedirect();
        });

        document.getElementById('denyForm').addEventListener('submit', function () {
            setTimeout(function () {
                window.close();
            }, 200);
        });
    });
</script>
</body>
</html>
