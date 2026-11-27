{{-- PoC login screen: plain HTML form, no CSS framework and no Tailwind changes. --}}
{{--
    The form posts with no CSRF field on purpose: /login is exempt from Laravel's token check and
    guarded by CrossOriginGuard instead, which accepts a same-origin POST from its Origin header
    (browsers send Origin on every POST, so no JavaScript is required).
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>PoC login - Strangler Fig</title>
</head>
<body>
    <h1>Strangler-Fig PoC login</h1>

    @if ($errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif

    <form method="post" action="/login">
        <p><label for="user">User</label>
            <input type="text" id="user" name="user" value="{{ old('user') }}" required></p>
        <p><label for="password">Password</label>
            <input type="password" id="password" name="password" required></p>
        <p><button type="submit">Log in</button></p>
    </form>

    <p>PoC accounts: <code>alice / poc-alice</code> (admin), <code>bob / poc-bob</code> (staff).</p>
</body>
</html>
