<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>3D-модель зала</title>
    <style>
        html{color-scheme:light dark}body{margin:0;padding:8px;font:14px/1.5 system-ui,sans-serif;background:transparent;color:light-dark(#111827,#f4f4f5)}
        *,*::before,*::after{box-sizing:border-box}
        body :is(input,select,button){font:inherit}
        body fieldset{min-width:0;border:0;margin:0;padding:0}
        body [hidden]{display:none!important}
        @media(prefers-color-scheme:dark){.backoffice-court-visual{--surface:#18181b!important;--surface-raised:#27272a!important;--bg:#18181b!important;--text:#f4f4f5!important;--muted:#a1a1aa!important;--line:#52525b!important;--accent:#fbbf24!important;--on-accent:#18181b!important;--control-line:#52525b!important}}
    </style>
</head>
<body>
    @include('filament.backoffice.resources.venues.court-visual-editor', ['embedded' => true])
</body>
</html>
