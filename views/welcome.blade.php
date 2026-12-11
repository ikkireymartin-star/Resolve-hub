<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="ResolveHub connects residents and barangay teams to report, track, and resolve community concerns.">
    <title>Welcome to ResolveHub</title>
    <style>
        :root {
            color-scheme: light;
            --navy: #0f2451;
            --navy-dark: #0a1936;
            --blue: #2563eb;
            --ink: #0f172a;
            --muted: #64748b;
            --line: #e2e8f0;
            --surface: #fff;
            --bg: #fff;
        }

        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            background: var(--bg);
            color: var(--ink);
            font: 14px/1.6 "DM Sans", "Segoe UI", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        a, button { font: inherit; }
        a:focus-visible {
            outline: 3px solid #60a5fa;
            outline-offset: 3px;
        }
        .skip-link {
            position: absolute;
            top: -3rem;
            left: 1rem;
            z-index: 1;
            padding: 0.75rem 1rem;
            border-radius: 0.5rem;
            background: #fff;
            color: var(--navy);
            font-weight: 700;
        }
        .skip-link:focus { top: 1rem; }
        .auth-layout {
            display: grid;
            grid-template-columns: minmax(0, 1.2fr) minmax(420px, 1fr);
            min-height: 100vh;
            background: var(--surface);
        }
        .auth-visual {
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
            padding: 48px 8%;
            background: linear-gradient(145deg, var(--navy), #1e3a8a 60%, var(--blue));
            color: #fff;
        }
        .auth-visual::after {
            position: absolute;
            right: -240px;
            bottom: -240px;
            width: 550px;
            height: 550px;
            border: 1px solid rgb(255 255 255 / 8%);
            border-radius: 50%;
            box-shadow: 0 0 0 60px rgb(255 255 255 / 3%);
            content: "";
            pointer-events: none;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 11px;
            width: fit-content;
            color: #fff;
            font-size: 21px;
            font-weight: 800;
            letter-spacing: -0.6px;
            text-decoration: none;
        }
        .brand-icon, .mini-logo {
            display: grid;
            width: 42px;
            height: 42px;
            place-items: center;
            border-radius: 12px;
            background: linear-gradient(135deg, #3b82f6, #1e3a8a);
            box-shadow: 0 5px 14px rgb(37 99 235 / 25%);
            color: #fff;
            font-size: 24px;
            font-weight: 800;
        }
        .brand-name span { color: #60a5fa; }
        .visual-copy { position: relative; z-index: 1; max-width: 650px; }
        .eyebrow {
            margin: 0 0 12px;
            color: #60a5fa;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.6px;
        }
        .visual-copy h1 {
            margin: 0 0 18px;
            font-size: clamp(36px, 3.5vw, 52px);
            line-height: 1.08;
            letter-spacing: -2px;
        }
        .visual-copy > p:not(.eyebrow) {
            max-width: 560px;
            color: #dbeafe;
            font-size: 16px;
            line-height: 1.7;
        }
        .visual-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 28px;
        }
        .visual-pills span {
            padding: 8px 14px;
            border: 1px solid rgb(255 255 255 / 20%);
            border-radius: 30px;
            background: rgb(255 255 255 / 8%);
            color: #fff;
            font-size: 12px;
            font-weight: 600;
        }
        .visual-footer {
            position: relative;
            z-index: 1;
            color: #bfdbfe;
            font-size: 12px;
        }
        .auth-main {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 38px 24px;
            background: var(--surface);
        }
        .auth-card { width: 100%; max-width: 374px; }
        .back-link {
            display: inline-block;
            margin-bottom: 1px;
            color: var(--blue);
            font-size: 12px;
            text-decoration: none;
        }
        .auth-card .eyebrow {
            margin-bottom: 5px;
            color: var(--blue);
            font-size: 10px;
            letter-spacing: 1px;
        }
        .auth-card h2 {
            margin: 0 0 10px;
            color: var(--ink);
            font-size: 24px;
            line-height: 1.25;
            letter-spacing: -0.5px;
        }
        .muted { margin: 0 0 14px; color: var(--muted); font-size: 13px; }
        .form-stack { display: grid; gap: 13px; }
        .form-stack label {
            display: grid;
            gap: 5px;
            color: var(--ink);
            font-size: 11px;
            font-weight: 700;
        }
        .form-stack input {
            width: 100%;
            height: 39px;
            padding: 0 14px;
            border: 1px solid var(--line);
            border-radius: 11px;
            background: #e8f0fe;
            color: var(--ink);
            font: inherit;
            font-size: 12px;
        }
        .form-stack input:focus {
            border-color: var(--blue);
            outline: 3px solid rgb(37 99 235 / 14%);
        }
        .password-control { position: relative; display: block; }
        .password-control input { padding-right: 60px; }
        .password-toggle {
            position: absolute;
            top: 50%;
            right: 12px;
            transform: translateY(-50%);
            border: 0;
            background: none;
            color: var(--blue);
            font: inherit;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }
        .auth-form-actions { display: flex; justify-content: flex-end; margin-top: -7px; font-size: 11px; }
        .form-error { margin: 0 0 12px; color: #b91c1c; font-size: 12px; }
        .login-button {
            display: flex;
            width: 100%;
            min-height: 42px;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-top: 1px;
            border: 0;
            border-radius: 10px;
            background: var(--blue);
            box-shadow: 0 5px 12px rgb(37 99 235 / 25%);
            color: #fff;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }
        .login-button:hover { background: #1d4ed8; }
        .auth-switch {
            margin: 10px 0 0;
            color: var(--ink);
            font-size: 12px;
        }
        .text-link {
            padding: 0;
            border: 0;
            background: none;
            color: var(--blue);
            font: inherit;
            cursor: pointer;
        }
        .text-link:hover, .back-link:hover { text-decoration: underline; }
        @media (min-width: 841px) {
            .auth-main { padding-right: 5%; padding-left: 5%; }
        }
        @media (max-width: 840px) {
            .auth-layout { grid-template-columns: 1fr; }
            .auth-visual { min-height: 440px; padding: 32px 8%; }
            .auth-main { padding: 48px 24px; }
        }
        @media (max-width: 480px) {
            .auth-visual { min-height: 400px; padding: 24px; }
            .visual-copy h1 { font-size: 42px; }
            .auth-main { padding: 40px 24px; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { scroll-behavior: auto !important; transition-duration: 0.01ms !important; }
        }
    </style>
</head>
<body>
    <a class="skip-link" href="#main-content">Skip to main content</a>

    <main id="main-content" class="auth-layout">
        <section class="auth-visual" aria-labelledby="system-title">
            <a class="brand" href="{{ route('home') }}" aria-label="ResolveHub home">
                <span class="brand-icon" aria-hidden="true">R</span>
                <span class="brand-name">Resolve<span>Hub</span></span>
            </a>

            <div class="visual-copy">
                <p class="eyebrow">BARANGAY ISSUE RESOLUTION PLATFORM</p>
                <h1 id="system-title">Report. Track. Resolve.</h1>
                <p>A safer, stronger, and more connected community.</p>
                <div class="visual-pills" aria-label="System capabilities">
                    <span>✓ Role-Based Login</span>
                    <span>✓ Map Pin Location</span>
                    <span>✓ Staff Verification</span>
                    <span>✓ Proof of Resolution</span>
                </div>
            </div>

            <p class="visual-footer">ResolveHub · A safer, stronger, and more connected community.</p>
        </section>

        <section class="auth-main" aria-labelledby="login-title">
            <div class="auth-card">
                <a class="back-link" href="{{ route('home') }}">← Back</a>
                <p class="eyebrow">SIGN IN</p>
                <h2 id="login-title">Sign in to ResolveHub</h2>
                <p class="muted">Sign in with your email or username and password.</p>

                @if ($errors->any())
                    <div class="form-error" role="alert">{{ $errors->first() }}</div>
                @endif

                <form method="POST" action="{{ route('login.store') }}" class="form-stack" aria-label="Sign in to ResolveHub">
                    @csrf
                    <label for="email">Email or Username *
                        <input id="email" name="email" type="text" maxlength="190" placeholder="Enter your email or username" autocomplete="username" required>
                    </label>
                    <label for="password">Password *
                        <span class="password-control">
                            <input id="password" name="password" type="password" placeholder="Enter your password" autocomplete="current-password" required>
                            <button class="password-toggle" type="button" aria-label="Show password">Show</button>
                        </span>
                    </label>
                    <div class="auth-form-actions"><a class="text-link" href="{{ rtrim(config('resolvehub.system_url'), '/') }}/?page=forgot_password">Forgot Password?</a></div>
                    <button class="login-button" type="submit">Login <span aria-hidden="true">→</span></button>
                </form>

                <p class="auth-switch">Don’t have an account? <a class="text-link" href="{{ route('register') }}">Sign up</a></p>
            </div>
        </section>
    </main>
    <script>
        const passwordToggle = document.querySelector('.password-toggle');
        if (passwordToggle) {
            passwordToggle.addEventListener('click', function () {
                const password = document.getElementById('password');
                const reveal = password.type === 'password';
                password.type = reveal ? 'text' : 'password';
                this.textContent = reveal ? 'Hide' : 'Show';
                this.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
            });
        }
    </script>
</body>
</html>
