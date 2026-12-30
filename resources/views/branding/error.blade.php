@php
    $portalName = trim((string) ($portalName ?? 'Feeder')) ?: 'Feeder';
    $code = (string) ($code ?? 'Error');
    $heading = trim((string) ($heading ?? 'Something went wrong'));
    $message = trim((string) ($message ?? 'The request could not be completed.'));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('feeder::branding.head', [
        'portalName' => $portalName,
        'pageTitle' => $heading,
    ])
    <style>
        :root { color-scheme: light dark; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: Inter, Segoe UI, sans-serif;
            background: #f8fafc;
            color: #0f172a;
        }
        .feeder-error {
            width: min(32rem, calc(100% - 2rem));
            padding: 2rem;
            border-radius: 1rem;
            background: #ffffff;
            box-shadow: 0 12px 40px rgba(15, 23, 42, 0.08);
            text-align: center;
        }
        .feeder-error__code {
            margin: 0 0 0.5rem;
            color: #ef4923;
            font-size: 0.85rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }
        h1 { margin: 0 0 0.75rem; font-size: 1.5rem; }
        p { margin: 0; color: #475569; line-height: 1.5; }
        @media (prefers-color-scheme: dark) {
            body { background: #0f172a; color: #e2e8f0; }
            .feeder-error { background: #1b232d; }
            p { color: #cbd5e1; }
        }
    </style>
</head>
<body>
    <main class="feeder-error">
        <p class="feeder-error__code">{{ $code }} · {{ $portalName }}</p>
        <h1>{{ $heading }}</h1>
        <p>{{ $message }}</p>
    </main>
</body>
</html>
