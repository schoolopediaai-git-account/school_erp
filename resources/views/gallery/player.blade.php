{{--
 | The mobile app's Gallery video player (GalleryPlayerController).
 |
 | Only YouTube's own player, full size, with every part of its interface
 | that can be switched off switched off. It takes no touches: the app draws
 | its own play, pause, seek and sound buttons over it and calls
 | window.galleryPlayer. Everything the player does goes back to the app on
 | the GalleryPlayer channel as JSON:
 |   {"event":"ready","duration":12.3}
 |   {"event":"state","state":1}          (YouTube's numbers: -1 unstarted,
 |                                          0 ended, 1 playing, 2 paused,
 |                                          3 buffering, 5 cued)
 |   {"event":"time","position":4.2,"duration":12.3}
 |   {"event":"error","code":153}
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
        #player, iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; pointer-events: none; }
    </style>
</head>
<body>
<div id="player"></div>
<script>
    (function () {
        var config = @json(['video' => $video, 'muted' => $muted, 'start' => $start]);
        var player = null;
        var timer = null;

        function send(message) {
            if (window.GalleryPlayer && window.GalleryPlayer.postMessage) {
                window.GalleryPlayer.postMessage(JSON.stringify(message));
            }
        }

        function sendTime() {
            if (!player || !player.getCurrentTime) return;
            send({ event: 'time', position: player.getCurrentTime() || 0, duration: player.getDuration() || 0 });
        }

        // What the app calls. Each is safe before the player is ready.
        window.galleryPlayer = {
            play: function () { player && player.playVideo && player.playVideo(); },
            pause: function () { player && player.pauseVideo && player.pauseVideo(); },
            mute: function () { player && player.mute && player.mute(); },
            unmute: function () { player && player.unMute && player.unMute(); },
            seek: function (seconds) { player && player.seekTo && player.seekTo(seconds, true); sendTime(); }
        };

        window.onYouTubeIframeAPIReady = function () {
            player = new YT.Player('player', {
                videoId: config.video,
                playerVars: {
                    autoplay: 1,
                    controls: 0,
                    disablekb: 1,
                    fs: 0,
                    cc_load_policy: 0,
                    iv_load_policy: 3,
                    rel: 0,
                    playsinline: 1,
                    enablejsapi: 1,
                    mute: config.muted ? 1 : 0,
                    start: config.start,
                    origin: window.location.origin,
                    widget_referrer: window.location.origin
                },
                events: {
                    onReady: function () {
                        send({ event: 'ready', duration: player.getDuration() || 0 });
                        if (config.muted) player.mute(); else player.unMute();
                        player.playVideo();
                    },
                    onStateChange: function (e) {
                        send({ event: 'state', state: e.data });
                        clearInterval(timer);
                        if (e.data === 1) timer = setInterval(sendTime, 250);
                        sendTime();
                    },
                    onError: function (e) {
                        send({ event: 'error', code: e.data });
                    }
                }
            });
        };

        var tag = document.createElement('script');
        tag.src = 'https://www.youtube.com/iframe_api';
        tag.onerror = function () { send({ event: 'error', code: -2 }); };
        document.head.appendChild(tag);
    })();
</script>
</body>
</html>
