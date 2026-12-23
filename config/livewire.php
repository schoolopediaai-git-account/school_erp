<?php

// Only what differs from Livewire's defaults; the rest merges in from the
// package's own config.
return [

    // The thin bar across the top while wire:navigate loads is hidden in CSS
    // (#nprogress in resources/css/app.css), not here: with Livewire 3.8.8,
    // `show_progress_bar => false` calls Alpine before livewire.js has set
    // window.Alpine, and "Alpine is not defined" stops every page's scripts.
    'navigate' => [
        'show_progress_bar' => true,
        'progress_bar_color' => '#2299dd',
    ],

    // Livewire's own limit on a file it holds before a screen saves it was
    // 12 MB. E-library PDFs may be up to 100 MB (E-library settings, capped
    // by the server's PHP limit), so the holding limit is that; every screen
    // still checks its own, smaller size when it saves. Kept on the default
    // disk (`local`, private), never public/. The whole block is given
    // because the package's config merges only at the top level.
    'temporary_file_upload' => [
        'disk' => null,
        'rules' => ['required', 'file', 'max:102400'],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 10,
        'cleanup' => true,
    ],

];
