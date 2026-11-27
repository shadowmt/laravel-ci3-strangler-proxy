{{-- PoC dashboard: plain HTML, shows the identity the front session holds. --}}
{{--
    This is the front's own screen (Laravel renders it, no proxying involved). The point it has to
    make for the PoC is that these three session values are the *only* thing the legacy side is
    ever told about the visitor: LegacyProxyController turns them into the signed X-Proxy-* headers.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>PoC dashboard - Strangler Fig</title>
</head>
<body>
    <h1>Logged in</h1>

    <table>
        <tr><th>user_id</th><td>{{ $userId }}</td></tr>
        <tr><th>username</th><td>{{ $username }}</td></tr>
        <tr><th>role</th><td>{{ $role }}</td></tr>
    </table>

    <p><a href="/legacy/">Legacy front page (public, unguarded controller)</a></p>
    <p><a href="/legacy/orders">Legacy orders screen (protected, session rebuilt per request)</a></p>

    <form method="post" action="/logout">
        <button type="submit">Log out</button>
    </form>
</body>
</html>
