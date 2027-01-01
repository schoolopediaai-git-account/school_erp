{{--
 | The mobile app's player for an MP4 Gallery post (GalleryPlayerController::
 | file). The same page as gallery/player for the app: it takes no touches,
 | answers window.galleryPlayer and sends the same messages with YouTube's
 | state numbers. Error -4: the video could not be played.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="robots" content="noindex">
    <title>Video</title>
    <style>
        html, body { margin: 0; padding: 0; width: 100%; height: 100%; background: #000; overflow: hidden; }
        video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; pointer-events: none; }
    </style>
</head>
<body>
<video id="player" playsinline preload="auto"></video>
<script>
    (function () {
        var config = @json(['url' => $url, 'muted' => $muted, 'start' => $start]);
        var video = document.getElementById('player');
        var timer = null;

        function send(message) {
            if (window.GalleryPlayer && window.GalleryPlayer.postMessage) {
                window.GalleryPlayer.postMessage(JSON.stringify(message));
            }
        }

        function length() { return isFinite(video.duration) ? video.duration : 0; }

        function sendTime() {
            send({ event: 'time', position: video.currentTime || 0, duration: length() });
        }

        function state(number) {
            send({ event: 'state', state: number });
            clearInterval(timer);
            if (number === 1) timer = setInterval(sendTime, 250);
            sendTime();
        }

        function play() {
            var started = video.play();
            // A browser that lets nothing start by itself: back to the play button.
            if (started && started.catch) {
                started.catch(function (e) { if (e.name === 'NotAllowedError') state(-1); });
            }
        }

        window.galleryPlayer = {
            play: play,
            pause: function () { video.pause(); },
            mute: function () { video.muted = true; },
            unmute: function () { video.muted = false; },
            seek: function (seconds) { video.currentTime = seconds; sendTime(); }
        };

        video.addEventListener('loadedmetadata', function () {
            if (config.start > 0 && config.start < length()) video.currentTime = config.start;
            send({ event: 'ready', duration: length() });
        });
        video.addEventListener('playing', function () { state(1); });
        video.addEventListener('pause', function () { if (!video.ended) state(2); });
        video.addEventListener('waiting', function () { state(3); });
        video.addEventListener('ended', function () { state(0); });
        video.addEventListener('error', function () { send({ event: 'error', code: -4 }); });

        video.muted = config.muted;
        video.src = config.url;
        play();
    })();
</script>
</body>
</html>
