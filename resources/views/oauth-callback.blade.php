<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} · Letter</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f8fafc; color: #0f172a; font: 16px/1.6 system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { max-width: 28rem; margin: 1.5rem; padding: 2rem; border: 1px solid #e2e8f0; border-radius: 1rem; background: #fff; }
        h1 { margin: 0 0 .5rem; font-size: 1.375rem; }
        p { margin: 0; color: #475569; }
        @media (prefers-color-scheme: dark) {
            body { background: #020617; color: #f1f5f9; }
            main { background: #0f172a; border-color: #1e293b; }
            p { color: #94a3b8; }
        }
    </style>
</head>
<body>
    <main>
        <h1>{{ $title }}</h1>
        <p>{{ $message }}</p>
    </main>
</body>
</html>
