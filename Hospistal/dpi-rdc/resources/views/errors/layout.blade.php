<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('titre') — DPI-RDC</title>
    <style>
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #f1f5f9; color: #0f172a; }
        .carte { max-width: 34rem; margin: 12vh auto; background: #fff; border-radius: 1rem; padding: 2.5rem 2rem; box-shadow: 0 10px 30px rgba(15, 23, 42, .08); text-align: center; }
        .code { font-size: 3.5rem; font-weight: 800; color: #1e3a8a; margin: 0; }
        h1 { font-size: 1.35rem; margin: .5rem 0 1rem; }
        p { color: #475569; line-height: 1.5; }
        a { display: inline-block; margin-top: 1.25rem; background: #1e3a8a; color: #fff; text-decoration: none; padding: .8rem 1.4rem; border-radius: .6rem; font-weight: 600; }
    </style>
</head>
<body>
    <main class="carte">
        <p class="code">@yield('code')</p>
        <h1>@yield('titre')</h1>
        <p>@yield('message')</p>
        <a href="{{ url('/') }}">Revenir à l'accueil</a>
    </main>
</body>
</html>
