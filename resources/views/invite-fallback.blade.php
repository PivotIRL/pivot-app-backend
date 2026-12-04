<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Join Pivot</title>
    <script>
        window.onload = function() {
            var userAgent = navigator.userAgent || navigator.vendor || window.opera;

            // iOS Detection (iPhone, iPad, iPod)
            @if (config('organization.mail.app_store_url'))
            if (/iPad|iPhone|iPod/.test(userAgent) && !window.MSStream) {
                // App Store link: PIVOT_APP_STORE_URL (config organization.mail.app_store_url)
                window.location.replace({!! json_encode(config('organization.mail.app_store_url'), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!});
                return;
            }
            @endif

            // Android Detection
            @if (config('organization.mail.play_store_url'))
            if (/android/i.test(userAgent)) {
                // Google Play link: PIVOT_PLAY_STORE_URL (config organization.mail.play_store_url)
                window.location.replace({!! json_encode(config('organization.mail.play_store_url'), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!});
                return;
            }
            @endif

            // Fallback for Desktop Users (Optional: redirect to your homepage)
            window.location.replace("https://api.pivotirl.com.au/");
        };
    </script>
    <style>
        /* Optional: A simple loading screen while the redirect happens */
        body {
            font-family: sans-serif;
            display: flex;
            justify-content: center;
            align-items: center;
            height: 100vh;
            background-color: #f4f4f4;
            margin: 0;
        }
        .message {
            text-align: center;
            color: #333;
        }
    </style>
</head>
<body>
    <div class="message">
        <h2>Redirecting to the app store...</h2>
        <p>If you are not redirected automatically, <a href="https://api.pivotirl.com.au">click here</a>.</p>
    </div>
</body>
</html>