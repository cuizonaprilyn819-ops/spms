<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>SLSU SPMS</title>
    <link rel="icon" type="image/png" href="{{ asset('images/logoslsu.png') }}">
    <x-workspace-font />
    @vite(['resources/css/app.css', 'resources/js/guest.js'])
</head>
<body class="spms-guest font-sans text-spms-ink antialiased">
    <main class="spms-access">
        <div class="spms-access-card">
            <div class="spms-access-brand">
                <img src="{{ asset('images/logoslsu.png') }}" alt="Southern Leyte State University seal" width="70" height="70">
                <div>
                    <p class="ao-kicker">Hinunangan Campus</p>
                    <p class="spms-access-name">SLSU SPMS</p>
                    <p>Southern Leyte State University</p>
                </div>
                @include('admin.campus')
            </div>
            <div class="spms-sign-in">
                {{ $slot }}

                <p class="mt-5 text-center text-xs text-slate-400">&copy; {{ date('Y') }} Southern Leyte State University</p>
            </div>
        </div>
    </main>
</body>
</html>
