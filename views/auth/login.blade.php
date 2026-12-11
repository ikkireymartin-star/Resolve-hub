@extends('layouts.auth')

@section('title', 'Sign in')

@section('content')
    <h1>Welcome back</h1>
    <p class="intro">Sign in to submit and manage community reports.</p>

    @if ($errors->any())
        <div class="errors" role="alert">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('login.store') }}" class="form-grid">
        @csrf
        <label for="email">Email address
            <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" maxlength="190" required autofocus>
        </label>
        <label for="password">Password
            <input id="password" name="password" type="password" autocomplete="current-password" required>
        </label>
        <label class="remember" for="remember">
            <input id="remember" name="remember" type="checkbox" value="1" @checked(old('remember'))>
            Keep me signed in
        </label>
        <button class="button" type="submit">Sign in securely</button>
    </form>

    <p class="switch">New to ResolveHub? <a href="{{ route('register') }}">Create an account</a></p>
    <p class="fine-print">Your session is protected and can be ended at any time by signing out.</p>
@endsection
