<p>Код подтверждения контакта:</p>

<p><strong>{{ $code }}</strong></p>

<p>Код действует до {{ $verification->expires_at?->copy()->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }} ({{ config('app.timezone') === 'Europe/Moscow' ? 'МСК' : config('app.timezone') }}).</p>
