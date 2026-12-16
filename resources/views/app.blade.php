<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600" rel="stylesheet" />

        @routes
        @vite(['resources/js/app.ts'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
        {{-- The build needs Chrome 87 or newer; an older browser would only show a blank page. Plain ES5 on purpose. --}}
        <script>
            (function () {
                var m = navigator.userAgent.match(/Chrome\/(\d+)/);
                var tooOld = (m && parseInt(m[1], 10) < 87) || typeof Promise === 'undefined' || !Promise.allSettled || !('noModule' in document.createElement('script'));
                if (!tooOld) return;
                document.body.innerHTML = '<div style="max-width:420px;margin:40px auto;padding:20px;font:16px/1.5 sans-serif;color:#1F1C1A">'
                    + '<p style="font-size:20px;font-weight:bold">Browser terlalu lama</p>'
                    + '<p>Browser di perangkat ini' + (m ? ' (Chrome ' + m[1] + ')' : '') + ' terlalu lama untuk aplikasi ini.</p>'
                    + '<p>Perbarui Chrome lewat Play Store, atau pakai HP atau tablet lain. Butuh Chrome versi 87 atau lebih baru.</p>'
                    + '</div>';
            })();
        </script>
    </body>
</html>
