@extends('layouts.auth')

@section('title', 'Create account')

@section('content')
    <h1>Create your account</h1>
    <p class="intro">Join ResolveHub to submit community reports and follow their progress.</p>

    @if ($errors->any())
        <div class="errors" role="alert">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('register.store') }}" class="form-grid">
        @csrf
        <label for="name">Full name
            <input id="name" name="name" type="text" value="{{ old('name') }}" autocomplete="name" maxlength="120" required autofocus>
        </label>
        <label for="email">Email address
            <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" maxlength="190" required>
        </label>
        <label for="password">Password
            <input id="password" name="password" type="password" autocomplete="new-password" required>
        </label>
        <label for="password_confirmation">Confirm password
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
        </label>
        <button class="button" type="submit">Create account</button>
    </form>

    <p class="fine-print">Use at least 12 characters with uppercase and lowercase letters and a number.</p>
    <p class="switch">Already registered? <a href="{{ route('login') }}">Sign in</a></p>
@endsection
