<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Secure access to ResolveHub community reports.">
    <title>@yield('title') | ResolveHub</title>
    <style>
        :root {
            color-scheme: light;
            --ink: #172033;
            --muted: #64748b;
            --line: #dce5f1;
            --blue: #12558a;
            --blue-dark: #0c3f6b;
            --wash: #eff5fb;
            --danger: #a61b1b;
        }
        * { box-sizing: border-box; }
        body {
            display: grid;
            min-height: 100vh;
            margin: 0;
            place-items: center;
            padding: 1.5rem;
            background: radial-gradient(ellipse at 15% 10%, #d8effa, transparent 38%), var(--wash);
            color: var(--ink);
            font: 16px/1.55 system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        a, button, input { font: inherit; }
        a { color: var(--blue); }
        :focus-visible { outline: 3px solid #1976c9; outline-offset: 3px; }
        .card {
            width: min(100%, 470px);
            padding: clamp(1.5rem, 5vw, 2.5rem);
            border: 1px solid var(--line);
            border-radius: 1.35rem;
            background: #fff;
            box-shadow: 0 24px 70px rgb(25 53 84 / 12%);
        }
        .brand { display: inline-flex; gap: .65rem; align-items: center; color: var(--ink); text-decoration: none; font-weight: 800; font-size: 1.2rem; }
        .brand-mark { display: grid; width: 2.4rem; height: 2.4rem; place-items: center; border-radius: .8rem; background: #e1f4fb; color: var(--blue); }
        h1 { margin: 1.7rem 0 .35rem; font-size: clamp(1.8rem, 6vw, 2.25rem); letter-spacing: -.045em; line-height: 1.15; }
        .intro { margin: 0 0 1.5rem; color: var(--muted); }
        .form-grid { display: grid; gap: 1rem; }
        label { display: grid; gap: .4rem; font-size: .92rem; font-weight: 700; }
        input:not([type=checkbox]) { width: 100%; min-height: 3rem; padding: .7rem .85rem; border: 1px solid var(--line); border-radius: .75rem; background: #fff; color: var(--ink); }
        input::placeholder { color: #8a97a8; }
        .remember { display: flex; align-items: center; gap: .55rem; color: var(--muted); font-size: .9rem; }
        .remember input { width: 1rem; height: 1rem; accent-color: var(--blue); }
        .button { width: 100%; min-height: 3rem; border: 0; border-radius: .75rem; background: var(--blue); color: #fff; font-weight: 750; cursor: pointer; }
        .button:hover { background: var(--blue-dark); }
        .errors { margin: 1rem 0; padding: .8rem 1rem; border: 1px solid #fecaca; border-radius: .75rem; background: #fff1f1; color: var(--danger); }
        .field-error { color: var(--danger); font-size: .85rem; font-weight: 500; }
        .switch { margin: 1.2rem 0 0; text-align: center; color: var(--muted); font-size: .92rem; }
        .fine-print { margin: 1rem 0 0; text-align: center; color: var(--muted); font-size: .8rem; }
    </style>
</head>
<body>
    <main class="card">
        <a class="brand" href="{{ route('home') }}">
            <span class="brand-mark" aria-hidden="true">R</span>
            <span>ResolveHub</span>
        </a>
        @yield('content')
    </main>
</body>
</html>
