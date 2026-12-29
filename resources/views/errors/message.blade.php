<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $heading }} · Brooks Agro</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/farmhub.css') }}?v={{ filemtime(public_path('css/farmhub.css')) }}">
</head>
<body>
    <main class="auth">
        <div class="auth-card">
            <div class="auth-mark">
                <img class="auth-logo" src="{{ asset('images/logo.png') }}" alt="Brooks Agro Farm logo">
                <h1>{{ $heading }}</h1>
            </div>
            <div class="notice notice--alarm" role="alert">{{ $message }}</div>
            <button type="button" class="btn" onclick="history.back()">Go back</button>
            <p class="muted" style="margin:18px 0 0;text-align:center;"><a href="{{ url('/') }}">Go to the home page</a></p>
        </div>
    </main>
</body>
</html>
